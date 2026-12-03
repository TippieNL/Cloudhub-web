<?php
declare(strict_types=1);

/**
 * The media catalogue (Media\MediaLibrary): one row per photo and video,
 * describing each file where it is, and kept pointed at it.
 *
 * Runs the library against a real in-memory SQLite database, a real store
 * and a real thumbnail mirror in the system temp directory: what an upload,
 * a rename, a move, a copy, the trash and a restore do to a row; how files
 * that were there before the catalogue get theirs (with the upload ledger's
 * name and date where it has them); what the background scan's catalogue
 * pass does; and that a missing table costs nothing but the catalogue. The
 * front controller's wiring is pinned against the source; tests/http/
 * media_run.php runs it for real against MariaDB.
 */
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CloudHub\\')) return;
    $file = dirname(__DIR__).'/src/'.str_replace('\\', '/', substr($class, 9)).'.php';
    if (is_file($file)) require $file;
});

use CloudHub\Repositories\MediaRepository;
use CloudHub\Services\FileService;
use CloudHub\Services\Media\MediaLibrary;
use CloudHub\Services\ThumbnailScan;
use CloudHub\Services\ThumbnailService;

$root = dirname(__DIR__);
$work = sys_get_temp_dir().'/cloudhub-p60-'.bin2hex(random_bytes(4));
$store = $work.'/storage/files';
mkdir($store, 0775, true);
$checks = [];

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE media (id INTEGER PRIMARY KEY AUTOINCREMENT, file_path TEXT NOT NULL, path_hash TEXT NOT NULL UNIQUE,
    filename TEXT NOT NULL, original_filename TEXT NOT NULL, mime_type TEXT NOT NULL, media_type TEXT NOT NULL,
    file_size INTEGER NOT NULL DEFAULT 0, thumbnail_path TEXT NULL, width INTEGER NULL, height INTEGER NULL,
    duration_ms INTEGER NULL, uploaded_at TEXT NOT NULL, file_mtime INTEGER NOT NULL DEFAULT 0)');
$db->exec('CREATE TABLE file_metadata (id INTEGER PRIMARY KEY AUTOINCREMENT, server_id INTEGER, file_path TEXT NOT NULL,
    original_name TEXT NOT NULL, size INTEGER, mime_type TEXT, uploaded_by INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');

$fs = new FileService(['root_dir' => $store, 'read_only' => false]);
$media = null;
$thumbs = new ThumbnailService($fs, $work.'/storage/.thumbnails', static function (string $file) use (&$media): void { $media->thumbnailKept($file); });
$media = new MediaLibrary($db, $fs, $thumbs, $work);
$repo = $media->repository();

$jpeg = static function (int $w, int $h): string {
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, random_int(0, 255), 90, 160));
    ob_start(); imagejpeg($im, null, 80); return (string)ob_get_clean();
};
$put = static function (string $rel, string $bytes) use ($store): string {
    @mkdir(dirname($store.$rel), 0775, true);
    file_put_contents($store.$rel, $bytes);
    return $store.$rel;
};
$row = static fn(string $rel): ?array => $repo->byPath($rel);
$paths = static fn(): array => array_column($db->query('SELECT file_path FROM media ORDER BY file_path')->fetchAll(), 'file_path');
$video = (string)file_get_contents(__DIR__.'/fixtures/media/rot90.mp4');

// --- an upload -------------------------------------------------------------------
$put('/Photos/beach (1).jpg', $jpeg(640, 480));
$media->added('/Photos/beach (1).jpg', 'beach.jpg');
$r = $row('/Photos/beach (1).jpg');
$checks['an upload gets a row'] = $r !== null && $media->ready();
$checks['with its name now and the name it was sent with'] = ($r['filename'] ?? '') === 'beach (1).jpg' && ($r['original_filename'] ?? '') === 'beach.jpg';
$checks['what it is, and how large'] = ($r['mime_type'] ?? '') === 'image/jpeg' && ($r['media_type'] ?? '') === 'image'
    && (int)$r['width'] === 640 && (int)$r['height'] === 480 && $r['duration_ms'] === null
    && (int)$r['file_size'] === filesize($store.'/Photos/beach (1).jpg') && (int)$r['file_mtime'] === filemtime($store.'/Photos/beach (1).jpg');
$checks['uploaded now, in UTC'] = abs(strtotime($r['uploaded_at'].' UTC') - time()) < 5;
$checks['no thumbnail until one is kept'] = $r['thumbnail_path'] === null;
$thumbs->ensure($store.'/Photos/beach (1).jpg');
$checks['and the thumbnail kept is on the row at once, relative to the project'] =
    ($row('/Photos/beach (1).jpg')['thumbnail_path'] ?? '') === 'storage/.thumbnails/files/Photos/beach (1).jpg.webp';
$put('/clip.mp4', $video);
$media->added('/clip.mp4');
$v = $row('/clip.mp4');
$checks['a video: its length, and its size as shown'] = ($v['media_type'] ?? '') === 'video' && (int)$v['duration_ms'] === 2520
    && (int)$v['width'] === 240 && (int)$v['height'] === 320 && ($v['original_filename'] ?? '') === 'clip.mp4';
file_put_contents($store.'/notes.txt', 'x');
$media->added('/notes.txt');
$checks['anything else is not catalogued'] = $row('/notes.txt') === null;
$id = (int)$r['id'];
$put('/Photos/beach (1).jpg', $jpeg(100, 50));
$media->added('/Photos/beach (1).jpg');
$checks['an overwrite is a new upload on the same row'] = (int)$row('/Photos/beach (1).jpg')['id'] === $id
    && (int)$row('/Photos/beach (1).jpg')['width'] === 100 && $row('/Photos/beach (1).jpg')['original_filename'] === 'beach (1).jpg';
$checks['one row per path, however often it is described'] = count($repo->matching('/Photos/beach (1).jpg')) === 1;

// --- renames and moves --------------------------------------------------------------
$db->exec("UPDATE media SET original_filename = 'IMG_0001.jpg', uploaded_at = '2025-03-01 10:00:00' WHERE id = $id");
rename($store.'/Photos/beach (1).jpg', $store.'/Photos/sea.jpg');
$media->moved('/Photos/beach (1).jpg', '/Photos/sea.jpg');
$s = $row('/Photos/sea.jpg');
$checks['a rename keeps the row, its original name and its upload date'] = (int)($s['id'] ?? 0) === $id && $s['filename'] === 'sea.jpg'
    && $s['original_filename'] === 'IMG_0001.jpg' && $s['uploaded_at'] === '2025-03-01 10:00:00' && $row('/Photos/beach (1).jpg') === null;
$put('/Photos/2026/a.jpg', $jpeg(10, 10));
$put('/Photos2/b.jpg', $jpeg(11, 11));
$media->added('/Photos/2026/a.jpg');
$media->added('/Photos2/b.jpg');
rename($store.'/Photos', $store.'/Album');
$media->moved('/Photos', '/Album');
$checks['a folder move carries everything beneath it, and only that'] = $paths() === ['/Album/2026/a.jpg', '/Album/sea.jpg', '/Photos2/b.jpg', '/clip.mp4'];
$put('/x.jpg', $jpeg(12, 12));
$media->added('/x.jpg');
rename($store.'/x.jpg', $store.'/x.txt');
$media->moved('/x.jpg', '/x.txt');
$checks['renamed to something that is not a photo: no longer catalogued'] = $row('/x.txt') === null && $row('/x.jpg') === null;
rename($store.'/x.txt', $store.'/y.jpg');
$media->moved('/x.txt', '/y.jpg');
$checks['renamed into one: catalogued'] = (int)($row('/y.jpg')['width'] ?? 0) === 12;
$put('/z.jpg', $jpeg(13, 13));
$media->added('/z.jpg');
rename($store.'/z.jpg', $store.'/y.jpg');
$media->moved('/z.jpg', '/y.jpg');
$checks['a move over another file replaces that file\'s row'] = (int)($row('/y.jpg')['width'] ?? 0) === 13 && count($repo->matching('/y.jpg')) === 1;

// --- copies ------------------------------------------------------------------------------
$fs->copyTree($store.'/Album', $store.'/Copy');
$media->addedTree('/Copy');
$checks['a copy is catalogued file by file, as new rows'] = (int)($row('/Copy/sea.jpg')['width'] ?? 0) === 100
    && (int)$row('/Copy/sea.jpg')['id'] !== $id && $row('/Copy/2026/a.jpg') !== null;

// --- the trash ----------------------------------------------------------------------------
$before = $row('/Album/sea.jpg');
$kept = $media->rowsUnder('/Album');
$meta = $fs->trash($store.'/Album', 'tester', [], [], $kept);
$media->removed('/Album');
$checks['trashing a folder removes its rows'] = $repo->matching('/Album') === [];
$checks['and keeps them beside the trash entry'] = is_file($store.'/.trash/'.$meta['id'].'/media.json') && count($kept) === 2;
mkdir($store.'/Album');   // the name is taken by the time it comes back
$restored = $fs->restore($meta['id']);
$media->reinstate($restored['media'], $restored['originalPath'], $restored['path']);
$back = $row($restored['path'].'/sea.jpg');
$checks['a restore under another name gives them back there'] = $restored['path'] !== '/Album' && $back !== null
    && $back['original_filename'] === 'IMG_0001.jpg' && $back['uploaded_at'] === $before['uploaded_at'] && $row($restored['path'].'/2026/a.jpg') !== null;
$media->removed('/Copy');
$checks['a delete removes the rows beneath it'] = $repo->matching('/Copy') === [];

// --- files that were there first --------------------------------------------------------
$put('/old/IMG_9.jpg', $jpeg(30, 20));
$put('/old/found.jpg', $jpeg(31, 21));
touch($store.'/old/found.jpg', 1_600_000_000);
$db->exec("INSERT INTO file_metadata (server_id, file_path, original_name, size, created_at) VALUES (1, '/old/IMG_9.jpg', 'Holiday.jpg', 1, '2024-05-06 07:08:09')");
$db->exec("INSERT INTO file_metadata (server_id, file_path, original_name, size, created_at) VALUES (1, '/old/img_9.jpg', 'Wrong.jpg', 1, '2020-01-01 00:00:00')");
$checks['a file uploaded through CloudHub before the catalogue: its ledger name and date'] = $media->refresh($store.'/old/IMG_9.jpg') === 'added'
    && $row('/old/IMG_9.jpg')['original_filename'] === 'Holiday.jpg' && $row('/old/IMG_9.jpg')['uploaded_at'] === '2024-05-06 07:08:09';
$checks['one the ledger never saw: its own name and modification time'] = $media->refresh($store.'/old/found.jpg') === 'added'
    && $row('/old/found.jpg')['original_filename'] === 'found.jpg' && $row('/old/found.jpg')['uploaded_at'] === gmdate('Y-m-d H:i:s', 1_600_000_000);
$checks['checked again unchanged, it is current'] = $media->refresh($store.'/old/IMG_9.jpg') === 'current';
file_put_contents($store.'/old/IMG_9.jpg', $jpeg(60, 40));
touch($store.'/old/IMG_9.jpg', time() + 5);
$checks['changed in place, it is described again -- how it arrived is not'] = $media->refresh($store.'/old/IMG_9.jpg') === 'updated'
    && (int)$row('/old/IMG_9.jpg')['width'] === 60 && $row('/old/IMG_9.jpg')['original_filename'] === 'Holiday.jpg';
unlink($store.'/old/found.jpg');
$checks['and gone, its row goes'] = $media->refresh($store.'/old/found.jpg') === 'removed' && $row('/old/found.jpg') === null;
$checks['a file that is not a photo is skipped'] = $media->refresh($store.'/notes.txt') === 'skipped';

// --- the whole store at once -------------------------------------------------------------
$db->exec('DELETE FROM media');
$db->exec("INSERT INTO media (file_path, path_hash, filename, original_filename, mime_type, media_type, file_size, uploaded_at, file_mtime)
    VALUES ('/vanished.jpg', '".MediaRepository::hash('/vanished.jpg')."', 'vanished.jpg', 'vanished.jpg', 'image/jpeg', 'image', 1, '2020-01-01 00:00:00', 1)");
$counts = $media->catalogueAll();
$checks['catalogueAll() describes every photo and video and drops what has gone'] = $counts['added'] === count($paths())
    && $counts['removed'] === 1 && !in_array('/vanished.jpg', $paths(), true) && in_array('/old/IMG_9.jpg', $paths(), true);
$checks['and nothing from the trash is catalogued'] = !array_filter($paths(), static fn(string $p): bool => str_starts_with($p, '/.trash'));
$again = $media->catalogueAll();
$checks['run again, everything is current'] = $again['added'] === 0 && $again['updated'] === 0 && $again['current'] === count($paths());

// --- reading it ---------------------------------------------------------------------------
$total = $repo->count();
$page1 = $repo->page([], 2, 0);
$page2 = $repo->page([], 2, 2);
$checks['pages are slices of the whole, newest upload first'] = count($page1) === 2
    && array_merge(array_column($page1, 'id'), array_column($page2, 'id')) === array_column(array_slice($repo->page([], 500, 0), 0, 4), 'id')
    && strcmp($page1[0]['uploaded_at'], $page1[1]['uploaded_at']) >= 0;
$checks['filtered by type and by folder'] = array_unique(array_column($repo->page(['type' => 'video'], 50, 0), 'media_type')) === ['video']
    && $repo->count(['folder' => '/old']) === 1 && $repo->count(['folder' => '/']) === $total;
$totals = $repo->totals();
$checks['and totalled by type'] = $totals['video']['files'] === 1 && $totals['image']['files'] === $total - 1;
$p = MediaLibrary::present($row('/clip.mp4'));
$checks['the API\'s shape'] = array_keys($p) === ['id', 'filename', 'originalFilename', 'mimeType', 'mediaType', 'fileSize', 'filePath',
    'thumbnailPath', 'width', 'height', 'durationMs', 'uploadedAt'] && is_int($p['width']) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $p['uploadedAt']) === 1;

// --- the scan's catalogue pass --------------------------------------------------------------
$db->exec('DELETE FROM media');
$put('/scan/new.jpg', $jpeg(40, 30));
$scan = new ThumbnailScan($fs, $thumbs, $work.'/storage/.cache', $media);
$report = $scan->run(30, true);
$checks['the background scan catalogues the store, then makes thumbnails'] = $report['done'] && $report['media']['added'] === count($paths())
    && (int)($row('/scan/new.jpg')['width'] ?? 0) === 40 && ($row('/scan/new.jpg')['thumbnail_path'] ?? null) !== null;
file_put_contents($work.'/storage/.cache/thumbnail-scan.json', json_encode(['version' => 1, 'phase' => 'done', 'finishedTs' => time()]));
$checks['a scan recorded before the catalogue existed is begun again'] = $scan->progress()['started'] === false;
$plain = (new ThumbnailScan($fs, $thumbs, $work.'/storage/.cache2'))->run(30, true);
$checks['without a catalogue the scan is what it was'] = $plain['done'] && $plain['media']['added'] === 0;

// --- a rebuild ---------------------------------------------------------------------------------
$put('/scan/clip.mp4', $video);
$media->added('/scan/clip.mp4');
$frame = (static function (): string {
    $im = imagecreatetruecolor(8, 8);
    ob_start();
    imagewebp($im);
    return (string)ob_get_clean();
})();
$checks['a video frame a client sends is on the row'] = $thumbs->storeFrame($store.'/scan/clip.mp4', $frame)
    && ($row('/scan/clip.mp4')['thumbnail_path'] ?? null) === 'storage/.thumbnails/files/scan/clip.mp4.webp';
$rebuilt = $scan->run(30, false, true, true);
$clipRow = $row('/scan/clip.mp4');
$checks['a rebuild that drops video frames takes them off the rows'] = $rebuilt['done'] && $rebuilt['rebuild'] && $rebuilt['videos']
    && $clipRow !== null && $clipRow['thumbnail_path'] === null && $thumbs->current($store.'/scan/clip.mp4') === null;
$checks['and the photos it remakes stay on theirs, after its catalogue pass'] = $rebuilt['generated'] >= 1
    && ($row('/scan/new.jpg')['thumbnail_path'] ?? null) === 'storage/.thumbnails/files/scan/new.jpg.webp'
    && $rebuilt['media']['current'] + $rebuilt['media']['updated'] >= 2;

// --- no table, no trouble ----------------------------------------------------------------
$bare = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$none = new MediaLibrary($bare, $fs, $thumbs, $work);
$none->added('/scan/new.jpg');
$none->moved('/scan/new.jpg', '/scan/other.jpg');
$none->removed('/scan');
$checks['an installation that has not migrated: no catalogue, and no errors'] = !$none->ready() && $none->rowsUnder('/scan') === []
    && $none->refresh($store.'/scan/new.jpg') === 'skipped' && $none->catalogueAll()['added'] === 0;

// --- the wiring ------------------------------------------------------------------------------
$index = (string)file_get_contents($root.'/public/index.php');
$dav = (string)file_get_contents($root.'/src/Services/WebDav.php');
$jobs = (string)file_get_contents($root.'/src/Services/Jobs/BaseJobType.php');
$checks['every route that changes a file tells the catalogue'] =
    substr_count($index, 'media()->removed($rel);') === 3                        // delete, queued delete, WebDAV
    && str_contains($index, "media()->removed(\$meta['originalPath']);")           // trash
    && substr_count($index, 'media()->moved(') === 3                              // move, rename, WebDAV
    && substr_count($index, 'media()->addedTree($fs->relative($target))') === 2   // copy, and a copy that failed part way
    && str_contains($index, "media()->reinstate(\$restored['media'], \$restored['originalPath'], \$restored['path']);")
    && str_contains($index, "media()->added((string)\$done['path'], isset(\$done['originalName']) ? (string)\$done['originalName'] : null);")
    && str_contains($index, 'media()->added($fs->relative($dest), $safe);')
    && str_contains($index, 'media()->added($rel);')
    && str_contains($jobs, '$media->added($fs->relative($file));');
$checks['and the trash keeps its rows, WebDAV\'s too'] = str_contains($index, 'media()->rowsUnder($trashed)')
    && str_contains($index, "'media' => fn(string \$rel): array => media()->rowsUnder(\$rel),")
    && substr_count($dav, '$media?$media(') === 2;
$checks['the scan the app drives keeps the catalogue'] = str_contains($index, "new ThumbnailScan(\$fs, thumbs(), dirname(__DIR__).'/storage/.cache', media())");
$checks['so does the rebuild task\'s, which shows the catalogue pass, as the Storage page does'] =
    str_contains((string)file_get_contents($root.'/src/Services/Jobs/JobEnvironment.php'),
        "new ThumbnailScan(\$this->files, \$this->thumbnails(), \$this->projectDir.'/storage/.cache', \$this->media())")
    && str_contains((string)file_get_contents($root.'/src/Services/Jobs/RebuildThumbnailsJob.php'), "'Cataloguing photos and videos'")
    && str_contains((string)file_get_contents($root.'/public/assets/js/app.js'), "p.phase === 'catalogue' ? `cataloguing photos and videos");
$checks['GET /api/media is a read'] = str_contains($index, "\$path === '/api/media' && \$method === 'GET'");

// --- tidy up --------------------------------------------------------------------------------
$wipe = static function (string $dir) use (&$wipe): void {
    foreach (scandir($dir) ?: [] as $name) {
        if ($name === '.' || $name === '..') continue;
        is_dir($dir.'/'.$name) && !is_link($dir.'/'.$name) ? $wipe($dir.'/'.$name) : @unlink($dir.'/'.$name);
    }
    @rmdir($dir);
};
$wipe($work);

$bad = false;
foreach ($checks as $name => $ok) { echo ($ok ? '[PASS] ' : '[FAIL] ').$name.PHP_EOL; $bad = $bad || !$ok; }
exit($bad ? 1 : 0);
