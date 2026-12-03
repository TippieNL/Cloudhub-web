<?php
declare(strict_types=1);

/**
 * The media catalogue over real HTTP, against a real database: every route
 * that writes, moves or removes a file keeps its row in step, the background
 * scan catalogues what arrived any other way, and GET /api/media reads it.
 *
 *   php tests/http/media_run.php
 *
 * Needs the MySQL/MariaDB database .env points at, migrated with
 * php database/migrate.php, and PHP's GD with JPEG, PNG and WebP. Like
 * tests/http/thumbnails_run.php it creates its own accounts and deletes them
 * when it is done, works in a folder of its own in the store, and starts its
 * own CloudHub on PHP's built-in server from this checkout. It runs the
 * background scan over the whole store, which makes thumbnails and catalogue
 * rows and never changes a file.
 *
 * tests/phase59_media_probe_test.php and phase60_media_library_test.php cover
 * the probe and the catalogue in one process; this covers the wiring.
 */
require dirname(__DIR__, 2).'/config/bootstrap.php';
require __DIR__.'/Client.php';

use CloudHub\Helpers\Db;
use CloudHub\Repositories\UserRepository;
use CloudHub\Tests\Http\Client;

$root = dirname(__DIR__, 2);
if (!extension_loaded('gd') || empty(gd_info()['WebP Support']) || empty(gd_info()['JPEG Support'])) {
    fwrite(STDERR, "These scenarios need PHP's GD with JPEG and WebP support.\n");
    exit(1);
}
$work = sys_get_temp_dir().'/cloudhub-media-http-'.bin2hex(random_bytes(4));
mkdir($work.'/sessions', 0775, true);

$db = Db::connection();
try { $db->query('SELECT 1 FROM media LIMIT 1'); }
catch (Throwable) { fwrite(STDERR, "No media table: run php database/migrate.php first.\n"); exit(1); }

/* ---- accounts and a server of our own ---------------------------------------- */

$tag = 'md'.bin2hex(random_bytes(3));
$repo = new UserRepository($db);
$accounts = ['editor' => [$tag.'_ed', 'editor-pass-12345', 'editor'], 'viewer' => [$tag.'_vi', 'viewer-pass-12345', 'viewer']];
$ids = [];
foreach ($accounts as $key => [$name, $password, $role]) $ids[$key] = $repo->create($name, $password, $role)['id'];

$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
$env = ['APP_ENV' => 'production', 'TRASH_ENABLED' => 'true', 'QUEUE_RUNNER' => 'worker', 'LOGIN_RATE_IP_ATTEMPTS' => '1000'];
$server = proc_open([PHP_BINARY, '-d', 'session.save_path='.$work.'/sessions', '-S', '127.0.0.1:'.$port, 'router.php'],
    [1 => ['file', $work.'/server.log', 'w'], 2 => ['file', $work.'/server.log', 'a']], $pipes, $root,
    array_merge(getenv(), $env, ['PHP_CLI_SERVER_WORKERS' => '4']));
if (!is_resource($server)) { fwrite(STDERR, "Could not start the test server\n"); exit(1); }

$scratch = '/_mediatest_'.bin2hex(random_bytes(4));
register_shutdown_function(static function () use ($server, $db, $ids, $work): void {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    foreach ($ids as $id) {
        foreach (['DELETE FROM jobs WHERE user_id = ?', 'DELETE FROM users WHERE id = ?'] as $sql) {
            try { $db->prepare($sql)->execute([$id]); } catch (Throwable) {}
        }
    }
    foreach (array_merge(glob($work.'/*/*') ?: [], glob($work.'/*') ?: []) as $path) is_dir($path) ? @rmdir($path) : @unlink($path);
    @rmdir($work);
});

$base = 'http://127.0.0.1:'.$port;
$up = false;
for ($i = 0; $i < 80 && !$up; $i++) {
    $up = @file_get_contents($base.'/?route='.rawurlencode('/api/auth/status')) !== false;
    if (!$up) usleep(100_000);
}
if (!$up) { fwrite(STDERR, "The test server never answered. Log:\n".@file_get_contents($work.'/server.log')."\n"); exit(1); }

/* ---- the harness -------------------------------------------------------------- */

$passed = 0;
$failures = [];
$currentCase = '';

function check(string $what, bool $ok, string $detail = ''): void
{
    global $passed, $failures, $currentCase;
    if ($ok) { $passed++; return; }
    $failures[] = $currentCase.': '.$what.($detail !== '' ? ' -- '.$detail : '');
}

function scenario(string $name, callable $body): void
{
    global $currentCase, $failures;
    $currentCase = $name;
    try { $body(); } catch (Throwable $e) { $failures[] = $name.': threw '.get_class($e).' -- '.$e->getMessage(); }
    echo '  '.$name.PHP_EOL;
}

$client = new Client($base);
$signedIn = $client->signIn($accounts['editor'][0], $accounts['editor'][1]);
if (!$signedIn->ok()) { fwrite(STDERR, 'The editor could not sign in: '.$signedIn->describe()."\n"); exit(1); }
$viewer = new Client($base);
$viewer->signIn($accounts['viewer'][0], $accounts['viewer'][1]);
$client->post('/api/files/mkdir', ['path' => $scratch]);
$client->post('/api/files/mkdir', ['path' => $scratch.'/pics']);

echo "The media catalogue over HTTP on port $port".PHP_EOL;

/* ---- helpers ---------------------------------------------------------------------- */

$store = $root.'/storage/files';
/** A JPEG $w x $h, stored on its side with EXIF orientation 6 when $sideways. */
$photo = function (int $w, int $h, bool $sideways = false): string {
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, random_int(0, 255), 120, 200));
    ob_start(); imagejpeg($im, null, 85); $jpeg = (string)ob_get_clean();
    if (!$sideways) return $jpeg;
    // An APP1 block holding a little-endian TIFF directory with one entry: Orientation = 6.
    $tiff = "II\x2A\x00\x08\x00\x00\x00"."\x01\x00"."\x12\x01\x03\x00\x01\x00\x00\x00\x06\x00\x00\x00"."\x00\x00\x00\x00";
    $app1 = "Exif\0\0".$tiff;
    return "\xFF\xD8\xFF\xE1".pack('n', strlen($app1) + 2).$app1.substr($jpeg, 2);
};
$png = function (int $w, int $h): string {
    $im = imagecreatetruecolor($w, $h);
    ob_start(); imagepng($im); return (string)ob_get_clean();
};
/** A real MP4, 320x240 stored, turned a quarter: 2.52 s. Built by ffmpeg in the probe test's fixtures. */
$mp4 = (string)@file_get_contents(__DIR__.'/../fixtures/media/rot90.mp4');
$upload = function (string $dir, string $name, string $bytes, string $conflict = 'overwrite') use ($client): ?array {
    $init = $client->post('/api/uploads/init', ['targetPath' => $dir, 'name' => $name,
        'size' => strlen($bytes), 'uploadId' => 'md'.bin2hex(random_bytes(6)), 'conflict' => $conflict]);
    $id = (string)($init->json['id'] ?? '');
    if ($id === '') return null;
    $client->putChunk($id, 0, $bytes);
    $done = $client->post('/api/uploads/complete', ['id' => $id]);
    return $done->ok() ? $done->json : null;
};
$row = function (string $path) use ($client): ?array {
    $r = $client->get('/api/media', ['path' => $path]);
    return $r->status === 200 ? ($r->json['media'] ?? null) : null;
};
$soon = function (callable $ready, float $seconds = 5.0): bool {
    $until = microtime(true) + $seconds;
    do {
        clearstatcache();
        if ($ready()) return true;
        usleep(50_000);
    } while (microtime(true) < $until);
    return false;
};
$worker = function () use ($root, $env): string {
    $process = proc_open([PHP_BINARY, $root.'/tools/worker.php', '--once', '--quiet'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, array_merge(getenv(), $env));
    $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    proc_close($process);
    return $out;
};
$runScan = function (bool $restart) use ($client): array {
    $scan = [];
    for ($i = 0; $i < 120; $i++) {
        $scan = $client->post('/api/thumbnails/scan', ['restart' => $restart])->json ?? [];
        if ($scan['busy'] ?? false) { usleep(500_000); continue; }
        $restart = false;
        if ($scan['done'] ?? false) break;
    }
    return $scan;
};
$trashed = function (string $path) use ($client): ?string {
    foreach ($client->get('/api/trash')->json['entries'] ?? [] as $item) if (($item['originalPath'] ?? '') === $path) return (string)$item['id'];
    return null;
};

/* ---- uploads -------------------------------------------------------------------------- */

scenario('an uploaded photo is catalogued, upright, with its thumbnail', function () use ($scratch, $photo, $upload, $row, $soon, $root) {
    $done = $upload($scratch.'/pics', 'IMG_0001.jpg', $photo(800, 600, true));
    check('it uploads', ($done['path'] ?? '') === $scratch.'/pics/IMG_0001.jpg', json_encode($done));
    $m = $row($scratch.'/pics/IMG_0001.jpg');
    check('it has a row at once', is_array($m), json_encode($m));
    check('named as stored and as uploaded', ($m['filename'] ?? '') === 'IMG_0001.jpg' && ($m['originalFilename'] ?? '') === 'IMG_0001.jpg');
    check('a JPEG image', ($m['mimeType'] ?? '') === 'image/jpeg' && ($m['mediaType'] ?? '') === 'image');
    check('measured as shown: stored 800x600 on its side, so 600x800', ($m['width'] ?? 0) === 600 && ($m['height'] ?? 0) === 800, json_encode($m));
    check('with its size on disk and no duration', ($m['fileSize'] ?? 0) === filesize($root.'/storage/files'.$scratch.'/pics/IMG_0001.jpg') && $m['durationMs'] === null);
    check('uploaded just now, in UTC', abs(strtotime((string)($m['uploadedAt'] ?? '')) - time()) < 120 && str_ends_with((string)$m['uploadedAt'], 'Z'), (string)($m['uploadedAt'] ?? ''));
    $thumbnailed = $soon(fn() => ($row($scratch.'/pics/IMG_0001.jpg')['thumbnailPath'] ?? null) !== null);
    $thumb = $row($scratch.'/pics/IMG_0001.jpg')['thumbnailPath'] ?? '';
    check('the thumbnail made after the reply is recorded on the row', $thumbnailed
        && $thumb === 'storage/.thumbnails/files'.$scratch.'/pics/IMG_0001.jpg.webp' && is_file($root.'/'.$thumb), (string)$thumb);
});

scenario('a name already taken: stored under another, uploaded under its own', function () use ($scratch, $photo, $upload, $row) {
    $done = $upload($scratch.'/pics', 'IMG_0001.jpg', $photo(320, 200), 'rename');
    $stored = (string)($done['path'] ?? '');
    check('the store picks a free name', $stored !== '' && $stored !== $scratch.'/pics/IMG_0001.jpg', $stored);
    $m = $row($stored);
    check('the row has both names', ($m['filename'] ?? '') === basename($stored) && ($m['originalFilename'] ?? '') === 'IMG_0001.jpg', json_encode($m));
    check('and its own size', ($m['width'] ?? 0) === 320 && ($m['height'] ?? 0) === 200);
});

scenario('an uploaded video has its duration and upright size', function () use ($scratch, $mp4, $upload, $row) {
    check('the fixture is there', strlen($mp4) > 1000);
    $upload($scratch.'/pics', 'clip.mp4', $mp4);
    $m = $row($scratch.'/pics/clip.mp4');
    check('a video', ($m['mediaType'] ?? '') === 'video' && ($m['mimeType'] ?? '') === 'video/mp4', json_encode($m));
    check('2.52 s long', ($m['durationMs'] ?? 0) === 2520, json_encode($m));
    check('portrait, as its rotation shows it', ($m['width'] ?? 0) === 240 && ($m['height'] ?? 0) === 320, json_encode($m));
    check('no thumbnail until a client sends a frame', is_array($m) && array_key_exists('thumbnailPath', $m) && $m['thumbnailPath'] === null, json_encode($m));
});

scenario('a frame sent for a video lands on its row', function () use ($viewer, $scratch, $row) {
    $im = imagecreatetruecolor(320, 240);
    ob_start(); imagewebp($im, null, 80); $frame = (string)ob_get_clean();
    $sent = $viewer->post('/api/thumbnail/video', ['path' => $scratch.'/pics/clip.mp4', 'image' => 'data:image/webp;base64,'.base64_encode($frame)]);
    check('the frame is taken', $sent->ok(), $sent->describe());
    check('and the row says where it is kept', ($row($scratch.'/pics/clip.mp4')['thumbnailPath'] ?? null) === 'storage/.thumbnails/files'.$scratch.'/pics/clip.mp4.webp');
});

/* ---- renames, moves, copies ---------------------------------------------------------- */

scenario('a rename keeps the row, its original name and upload date', function () use ($client, $scratch, $row, $root) {
    $before = $row($scratch.'/pics/IMG_0001.jpg');
    $r = $client->post('/api/files/rename', ['oldPath' => $scratch.'/pics/IMG_0001.jpg', 'newPath' => $scratch.'/pics/beach.jpg']);
    check('renamed', $r->ok(), $r->describe());
    $after = $row($scratch.'/pics/beach.jpg');
    check('the same row', ($after['id'] ?? -1) === ($before['id'] ?? -2), json_encode([$before, $after]));
    check('its name now, and the name it came with', ($after['filename'] ?? '') === 'beach.jpg' && ($after['originalFilename'] ?? '') === 'IMG_0001.jpg');
    check('uploaded when it was', ($after['uploadedAt'] ?? '') === ($before['uploadedAt'] ?? 'x'));
    check('its thumbnail followed it', ($after['thumbnailPath'] ?? '') === 'storage/.thumbnails/files'.$scratch.'/pics/beach.jpg.webp'
        && is_file($root.'/'.($after['thumbnailPath'] ?? 'none')));
    check('the old path has no row', $row($scratch.'/pics/IMG_0001.jpg') === null);
});

scenario('a rename that changes what the file is', function () use ($client, $scratch, $row, $store, $photo) {
    file_put_contents($store.$scratch.'/pics/notes.txt', $photo(64, 48));
    $client->post('/api/files/rename', ['oldPath' => $scratch.'/pics/notes.txt', 'newPath' => $scratch.'/pics/notes.jpg']);
    check('to a photo\'s name: catalogued', ($row($scratch.'/pics/notes.jpg')['width'] ?? 0) === 64);
    $client->post('/api/files/rename', ['oldPath' => $scratch.'/pics/notes.jpg', 'newPath' => $scratch.'/pics/notes.bin']);
    $gone = $client->get('/api/media', ['folder' => $scratch.'/pics'])->json['media'] ?? [];
    check('to another: no longer', !in_array($scratch.'/pics/notes.bin', array_column($gone, 'filePath'), true)
        && !in_array($scratch.'/pics/notes.jpg', array_column($gone, 'filePath'), true));
});

scenario('moving a folder carries its rows', function () use ($client, $scratch, $row) {
    $client->post('/api/files/mkdir', ['path' => $scratch.'/album']);
    $before = $row($scratch.'/pics/beach.jpg');
    $r = $client->post('/api/files/move', ['paths' => [$scratch.'/pics'], 'destination' => $scratch.'/album']);
    check('moved', $r->ok() && ($r->json['completed'] ?? 0) === 1, $r->describe());
    $after = $row($scratch.'/album/pics/beach.jpg');
    check('the same row, at the new path', ($after['id'] ?? -1) === ($before['id'] ?? -2) && ($after['filePath'] ?? '') === $scratch.'/album/pics/beach.jpg');
    check('and the video with it', ($row($scratch.'/album/pics/clip.mp4')['durationMs'] ?? 0) === 2520);
});

scenario('a copy is a new row, with its own thumbnail', function () use ($client, $scratch, $row, $root) {
    $client->post('/api/files/mkdir', ['path' => $scratch.'/copies']);
    $r = $client->post('/api/files/copy', ['paths' => [$scratch.'/album/pics/beach.jpg'], 'destination' => $scratch.'/copies']);
    check('copied', $r->ok(), $r->describe());
    $original = $row($scratch.'/album/pics/beach.jpg');
    $copy = $row($scratch.'/copies/beach.jpg');
    check('another row', is_array($copy) && ($copy['id'] ?? 0) !== ($original['id'] ?? 0), json_encode($copy));
    check('the same picture', ($copy['width'] ?? 0) === ($original['width'] ?? -1) && ($copy['fileSize'] ?? 0) === ($original['fileSize'] ?? -1));
    check('with the thumbnail copied for it', ($copy['thumbnailPath'] ?? '') === 'storage/.thumbnails/files'.$scratch.'/copies/beach.jpg.webp'
        && is_file($root.'/'.($copy['thumbnailPath'] ?? 'none')), json_encode($copy));
});

scenario('a background copy catalogues what it copies', function () use ($client, $scratch, $row, $worker) {
    $client->post('/api/files/mkdir', ['path' => $scratch.'/backup']);
    $queued = $client->post('/api/files/copy', ['paths' => [$scratch.'/album'], 'destination' => $scratch.'/backup', 'background' => true]);
    check('queued', $queued->status === 202, $queued->describe());
    $out = $worker();
    check('the photo has a row in the copy', ($row($scratch.'/backup/album/pics/beach.jpg')['width'] ?? 0) === 600, $out);
    check('and the video', ($row($scratch.'/backup/album/pics/clip.mp4')['durationMs'] ?? 0) === 2520);
});

/* ---- trash -------------------------------------------------------------------------------- */

scenario('trash and restore give the row back as it was', function () use ($client, $scratch, $row, $trashed) {
    $before = $row($scratch.'/album/pics/beach.jpg');
    $client->delete('/api/files/delete', ['path' => $scratch.'/album/pics/beach.jpg']);
    check('trashed: no row', $row($scratch.'/album/pics/beach.jpg') === null);
    $id = $trashed($scratch.'/album/pics/beach.jpg');
    $back = $client->post('/api/trash/restore', ['id' => (string)$id]);
    check('restored', $back->ok(), $back->describe());
    $after = $row($scratch.'/album/pics/beach.jpg');
    check('with the name it was uploaded under and when', ($after['originalFilename'] ?? '') === 'IMG_0001.jpg'
        && ($after['uploadedAt'] ?? '') === ($before['uploadedAt'] ?? 'x'), json_encode([$before, $after]));
    check('and measured as before', ($after['width'] ?? 0) === 600 && ($after['height'] ?? 0) === 800);
});

/* ---- WebDAV -------------------------------------------------------------------------------- */

scenario('WebDAV keeps it in step too', function () use ($client, $scratch, $row, $png, $trashed) {
    $put = $client->dav('PUT', '/webdav'.$scratch.'/dav.png', ['Content-Type: image/png'], $png(90, 40));
    check('a PUT stores it', $put->status === 201, $put->describe());
    check('and catalogues it', ($row($scratch.'/dav.png')['width'] ?? 0) === 90);
    $move = $client->dav('MOVE', '/webdav'.$scratch.'/dav.png', ['Destination: /webdav'.$scratch.'/moved.png']);
    check('a MOVE moves the row', $move->status === 201 && ($row($scratch.'/moved.png')['width'] ?? 0) === 90 && $row($scratch.'/dav.png') === null, $move->describe());
    $id = $row($scratch.'/moved.png')['id'] ?? null;
    $delete = $client->dav('DELETE', '/webdav'.$scratch.'/moved.png');
    check('a DELETE removes it', $delete->status === 204 && $row($scratch.'/moved.png') === null, $delete->describe());
    $client->post('/api/trash/restore', ['id' => (string)$trashed($scratch.'/moved.png')]);
    check('and the trash gives it back', ($row($scratch.'/moved.png')['width'] ?? 0) === 90 && $id !== null);
});

/* ---- files that arrived some other way ---------------------------------------------------- */

scenario('the background scan catalogues what CloudHub never saw, and forgets what went', function () use ($client, $scratch, $row, $store, $png, $runScan) {
    @mkdir($store.$scratch.'/by-hand', 0775, true);
    file_put_contents($store.$scratch.'/by-hand/dropped.png', $png(30, 20));
    touch($store.$scratch.'/by-hand/dropped.png', 1_600_000_000);
    check('nothing knows of it yet', $row($scratch.'/by-hand/dropped.png') === null);
    @unlink($store.$scratch.'/copies/beach.jpg');   // gone behind CloudHub's back
    $scan = $runScan(true);
    check('the scan finishes', ($scan['done'] ?? false) === true, json_encode($scan));
    check('and reports the catalogue pass', isset($scan['media']['added'], $scan['media']['removed']) && $scan['media']['added'] >= 1, json_encode($scan['media'] ?? null));
    $m = $row($scratch.'/by-hand/dropped.png');
    check('the dropped file has a row', ($m['width'] ?? 0) === 30 && ($m['originalFilename'] ?? '') === 'dropped.png', json_encode($m));
    check('dated by its modification time, as nothing recorded its upload', ($m['uploadedAt'] ?? '') === gmdate('Y-m-d\TH:i:s\Z', 1_600_000_000));
    $rows = $client->get('/api/media', ['folder' => $scratch.'/copies'])->json['media'] ?? [];
    check('the vanished copy\'s row is gone', $rows === [], json_encode($rows));
});

/* ---- reading it -------------------------------------------------------------------------- */

scenario('GET /api/media pages, filters and stays inside a folder', function () use ($client, $viewer, $scratch, $store, $png) {
    // A folder whose name differs only in case: its files are not in the other's listing.
    @mkdir($store.$scratch.'/Case', 0775, true);
    @mkdir($store.$scratch.'/case', 0775, true);
    file_put_contents($store.$scratch.'/Case/a.png', $png(10, 10));
    file_put_contents($store.$scratch.'/case/b.png', $png(11, 11));
    $client->post('/api/thumbnails/scan', ['restart' => true]);
    $upper = $client->get('/api/media', ['folder' => $scratch.'/Case'])->json['media'] ?? [];
    check('a folder\'s listing is its own, byte for byte', array_column($upper, 'filePath') === [$scratch.'/Case/a.png'], json_encode(array_column($upper, 'filePath')));

    $videos = $client->get('/api/media', ['folder' => $scratch, 'type' => 'video'])->json ?? [];
    check('type=video gives only videos', ($videos['total'] ?? 0) >= 2 && array_unique(array_column($videos['media'] ?? [], 'mediaType')) === ['video'], json_encode($videos));
    $all = $client->get('/api/media', ['folder' => $scratch])->json ?? [];
    $first = $client->get('/api/media', ['folder' => $scratch, 'limit' => 2, 'offset' => 0])->json ?? [];
    $second = $client->get('/api/media', ['folder' => $scratch, 'limit' => 2, 'offset' => 2])->json ?? [];
    check('pages are slices of the whole, newest upload first',
        array_merge(array_column($first['media'] ?? [], 'id'), array_column($second['media'] ?? [], 'id')) === array_slice(array_column($all['media'] ?? [], 'id'), 0, 4)
        && ($first['total'] ?? 0) === ($all['total'] ?? -1), json_encode([$first, $second]));
    $one = $client->get('/api/media', ['id' => (string)($all['media'][0]['id'] ?? 0)]);
    check('one row by id', ($one->json['media']['id'] ?? null) === ($all['media'][0]['id'] ?? -1), $one->describe());
    check('a viewer may read it', $viewer->get('/api/media', ['folder' => $scratch])->ok());
    $anonymous = (new Client('http://127.0.0.1:'.$GLOBALS['port']))->get('/api/media');
    check('nobody signed out may', $anonymous->status === 401, $anonymous->describe());
    check('a wrong type is refused', $client->get('/api/media', ['type' => 'audio'])->status === 400);
    check('an unknown id is not found', $client->get('/api/media', ['id' => '999999999'])->status === 404);
});

/* ---- tidy up ------------------------------------------------------------------------------- */

scenario('tidying the scratch folder', function () use ($client, $scratch, $runScan) {
    $runScan(false);
    $client->delete('/api/files/delete', ['path' => $scratch]);
    $left = $client->get('/api/media', ['folder' => '/'])->json['media'] ?? [];
    check('deleting the folder took its rows', array_filter($left, static fn(array $m): bool => str_starts_with($m['filePath'], $scratch.'/')) === []);
    foreach ($client->get('/api/trash')->json['entries'] ?? [] as $item) {
        if (str_starts_with((string)($item['originalPath'] ?? ''), $scratch)) $client->post('/api/trash/purge', ['id' => $item['id']]);
    }
});

echo PHP_EOL.$passed.' checks passed, '.count($failures).' failed.'.PHP_EOL;
foreach ($failures as $failure) echo '  FAIL '.$failure.PHP_EOL;
exit($failures ? 1 : 0);
