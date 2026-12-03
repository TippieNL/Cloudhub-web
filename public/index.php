<?php
declare(strict_types = 1);
require dirname(__DIR__).'/config/bootstrap.php';
use CloudHub\Helpers\Http;
use CloudHub\Helpers\Cache;
use CloudHub\Services\FileService;
use CloudHub\Services\FileCache;
use CloudHub\Repositories\ServerRepository;
use CloudHub\Repositories\UserRepository;
use CloudHub\Repositories\StorageLedger;
use CloudHub\Repositories\FavoriteRepository;
use CloudHub\Repositories\ShareLinkRepository;
use CloudHub\Services\Auth;
use CloudHub\Services\UploadService;
use CloudHub\Services\Security;
use CloudHub\Services\LoginRateLimiter;
use CloudHub\Services\Authorization;
use CloudHub\Services\DuplicateFinder;
use CloudHub\Services\StorageDiagnostics;
use CloudHub\Services\StorageQuota;
use CloudHub\Services\ThumbnailService;
use CloudHub\Services\ThumbnailScan;
use CloudHub\Services\MediaProbe;
use CloudHub\Services\Media\MediaLibrary;
use CloudHub\Services\AuditLog;
use CloudHub\Services\TwoFactor\Accounts as TwoFactorAccounts;
use CloudHub\Services\TwoFactor\TwoFactor;
use CloudHub\Services\TwoFactor\TwoFactorError;
use CloudHub\Services\Mail\Mail;
use CloudHub\Repositories\JobRepository;
use CloudHub\Services\Jobs\JobEnvironment;
use CloudHub\Services\Jobs\JobType;
use CloudHub\Services\Jobs\JobTypes;
use CloudHub\Services\Jobs\PurgeJob;
use CloudHub\Services\Jobs\Tree;
use CloudHub\Services\Jobs\Worker;
use CloudHub\Services\Jobs\WorkerRegistry;

$fs = new FileService($config); $basePath = Http::basePath(); $assetBase = Http::assetBase(); $path = Http::requestPath($basePath); $method = $_SERVER['REQUEST_METHOD']??'GET';
$frontController = ($basePath === '' ? '/' : $basePath.'/');

/**
 * Public share links are viewed by people who have no account here, and are
 * routinely fetched by link-preview bots. Starting a session for them would
 * hand every anonymous viewer a cookie and leave a session file behind on the
 * server for each visit, so these routes run session-less. They authenticate
 * on the token alone and never read $_SESSION.
 */
// The optional suffixes are the file extension a share URL now carries. They
// are bounded deliberately: this decides which URLs run with no session and no
// authentication at all, so it must widen by exactly that and nothing else.
$isPublicShare = (bool)preg_match('#^/share/[A-Za-z0-9_-]{20,128}(?:\.[A-Za-z0-9]{1,10})?(?:/(?:raw|download)(?:\.[A-Za-z0-9]{1,10})?)?$#', $path);
if (!$isPublicShare) Auth::startSession($config);
Security::applyHeaders($config);
Security::assertProductionConfig($config);
header('X-Request-ID: '.Http::requestId());
function mime_type(string $f): string {
    return function_exists('mime_content_type')?(mime_content_type($f)?:'application/octet-stream'):'application/octet-stream';
}

/**
 * Resolve a browser media MIME type reliably on Android/KSWEB.
 *
 * mime_content_type() is not guaranteed to recognise every extension on
 * Android builds, so media streaming and share links must not depend on
 * libmagic alone -- a misdetected image would be offered as a download
 * instead of being shown.
 */
function media_mime_type(string $f): string {
    $extensionMime = match (strtolower((string)pathinfo($f, PATHINFO_EXTENSION))) {
        'mp4', 'm4v' => 'video/mp4',
        'webm' => 'video/webm',
        'ogv', 'ogg' => 'video/ogg',
        'mov' => 'video/quicktime',
        'avi' => 'video/x-msvideo',
        'mkv' => 'video/x-matroska',
        'mpeg', 'mpg' => 'video/mpeg',
        '3gp' => 'video/3gpp',
        '3g2' => 'video/3gpp2',
        'ts', 'm2ts', 'mts' => 'video/mp2t',
        'jpg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'bmp' => 'image/bmp',
        'avif' => 'image/avif',
        'svg' => 'image/svg+xml',
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'm4a' => 'audio/mp4',
        'aac' => 'audio/aac',
        'flac' => 'audio/flac',
        default => '',
    };

    if ($extensionMime !== '') return $extensionMime;

    $mime = mime_type($f);
    return $mime !== '' ? $mime : 'application/octet-stream';
}

/**
 * The most one range request will serve.
 *
 * A player asks for "bytes=0-" and, given the chance, holds one request open
 * for the length of the film. That is fine on a server with a worker per
 * request and fatal on one without: PHP's built-in server -- what `php -S`
 * gives you, and what many small installations run -- serves one request at a
 * time, so a single large video blocks *everything else*, the player's own
 * next request included. Answering a shorter range than was asked for is
 * exactly what HTTP allows and what every media client already handles, so the
 * player simply asks for the next piece and between pieces the server is free.
 */
const MEDIA_RANGE_CHUNK_BYTES = 8 * 1024 * 1024;

/**
 * A Content-Disposition value that names the file in any script.
 *
 * filename= alone is a quoted string of bytes, so a name like "Überweisung.pdf"
 * or "写真.jpg" arrived as whatever the browser guessed those bytes meant.
 * filename* (RFC 6266/8187) carries the real name and is what browsers use;
 * the plain form stays for clients that ignore it, such as curl -J.
 */
function content_disposition(string $type, string $name): string {
    return $type.'; filename="'.str_replace(['"', '\\', "\r", "\n"], '_', $name).'"; filename*=UTF-8\'\''.rawurlencode($name);
}

/**
 * Stream a file to the browser, honouring a single HTTP byte range.
 *
 * Media players request ranges to read metadata, start playback quickly and
 * seek without pulling the whole file, so this is what makes video seeking
 * work. Only one range is served per request; malformed, multiple or
 * unsatisfiable ranges get 416. Bytes are copied in bounded buffers, so memory
 * stays flat no matter how large the file is.
 *
 * $disposition is the full Content-Disposition type ("inline" or "attachment");
 * $extraHeaders are emitted verbatim, which is how callers layer on their own
 * cache and content-security policy.
 */
function serve_file_range(string $file, string $mime, string $disposition, string $method, array $extraHeaders = []): never {
    $size = filesize($file);
    if ($size === false)throw new RuntimeException('Unable to determine file size', 500);

    $unsatisfiable = static function() use ($size): never {
        http_response_code(416);
        header('Content-Range: bytes */'.$size);
        header('Accept-Ranges: bytes');
        exit;
    };

    $start = 0;
    $end = max(0, $size-1);
    $status = 200;

    $range = trim((string)($_SERVER['HTTP_RANGE']??''));
    if ($range !== '') {
        if (!preg_match('/^bytes=(\d*)-(\d*)$/', $range, $m))$unsatisfiable();
        $first = $m[1];
        $last = $m[2];
        if ($first === '' && $last === '')$unsatisfiable();

        if ($first === '') {
            // Suffix range: bytes=-500 requests the final 500 bytes.
            $suffix = (int)$last;
            if ($suffix <= 0)$unsatisfiable();
            $start = $size-min($suffix, $size);
            $end = $size-1;
        } else {
            $start = (int)$first;
            $end = $last === ''?$size-1:min((int)$last, $size-1);
        }
        // Checked for both range forms rather than only the explicit one. A
        // zero-length file has no satisfiable byte range at all, but the
        // suffix branch fell through to $start=0, $end=-1 and answered 206
        // with "Content-Range: bytes 0--1/0", which is not a range.
        if ($start >= $size || $start > $end)$unsatisfiable();
        $status = 206;

        /*
         * Serve at most one chunk per request. A download that asked for no
         * range is untouched -- a 200 promises the whole file and must keep
         * that promise -- so this only shortens an answer to a client that
         * already knows how to ask for the rest, which is what stops one large
         * video holding the single-worker built-in server against every other
         * request.
         *
         * Inline only. A media player asks for the rest; a download manager
         * resuming an attachment with "bytes=N-" -- curl -C, a browser picking
         * up an interrupted download -- takes the answer as the remainder of
         * the file and saves it truncated.
         */
        if ($disposition === 'inline' && $end - $start + 1 > MEDIA_RANGE_CHUNK_BYTES) {
            $end = $start + MEDIA_RANGE_CHUNK_BYTES - 1;
        }
    }

    $length = $size === 0?0:($end-$start+1);

    /*
     * The handle is opened and positioned before a single header goes out.
     *
     * Opening it afterwards meant a failure here threw with Content-Length
     * already committed, and the handler in config/bootstrap.php -- which
     * guards only the status code behind headers_sent() -- then wrote a JSON
     * error object into the bytes the client was reading as the file.
     */
    $handle = null;
    if ($method !== 'HEAD' && $length > 0) {
        $handle = @fopen($file, 'rb');
        if ($handle === false)throw new RuntimeException('Unable to open file for streaming', 500);
        if ($start > 0 && fseek($handle, $start) !== 0) {
            fclose($handle);
            throw new RuntimeException('Unable to seek file for streaming', 500);
        }
    }

    http_response_code($status);
    header('Content-Type: '.$mime);
    header('Content-Disposition: '.content_disposition($disposition, basename($file)));
    header('Accept-Ranges: bytes');
    header('Content-Length: '.$length);
    header('X-Content-Type-Options: nosniff');
    foreach ($extraHeaders as $header)header($header);
    if ($status === 206)header('Content-Range: bytes '.$start.'-'.$end.'/'.$size);

    if ($handle === null)exit;

    @set_time_limit(0);
    while (ob_get_level() > 0)@ob_end_clean();

    $remaining = $length;
    $bufferSize = 1024*1024; // 1 MiB server-side streaming buffer.
    while ($remaining > 0&&!feof($handle)) {
        if (connection_aborted())break;
        $data = fread($handle, (int)min($bufferSize, $remaining));
        if ($data === false || $data === '')break;
        echo $data;
        $remaining -= strlen($data);
        flush();
    }
    fclose($handle);
    exit;
}
/** Minimum password length, matching tools/create-admin.php. */
const USER_PASSWORD_MIN_LENGTH = 12;

/**
 * Release the session lock once authorization has been decided.
 *
 * PHP's files session handler holds an exclusive lock on the session file for
 * the whole request, so a page that asks for forty thumbnails at once has those
 * requests served strictly one after another no matter how many workers are
 * free. Measured on a cold cache: eight concurrent thumbnails took 533ms with
 * the lock held and 201ms without it.
 *
 * Only safe once nothing further writes to $_SESSION. $_SESSION stays readable
 * afterwards; later writes simply are not persisted, which is why this is
 * called from read-only routes only.
 */
function release_session_lock(): void {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
}

/**
 * Expire old trash entries at most once a minute, rather than on every delete.
 *
 * trashPurgeExpired() reads one meta.json per trash entry, and the file
 * manager deletes a selection one request at a time -- so deleting fifty
 * files with two hundred entries in the trash was ten thousand file reads to
 * answer a question whose answer changes once a day. The stamp file lives
 * beside the usage cache, outside the storage root, so it is neither listed,
 * searched, nor counted.
 */
function purge_expired_trash_occasionally(FileService $fs, int $retentionDays): void {
    if ($retentionDays <= 0) return;
    $stamp = dirname(__DIR__).'/storage/.cache/trash-purge';
    if (is_file($stamp) && time()-(int)@filemtime($stamp) < 60) return;
    if (!is_dir(dirname($stamp)) && !@mkdir(dirname($stamp), 0775, true) && !is_dir(dirname($stamp))) return;
    @touch($stamp);
    $fs->trashPurgeExpired($retentionDays);
}

/**
 * The request's thumbnails, kept in storage/.thumbnails/files -- a mirror of
 * the store, one `<name>.webp` beside where each file is. See ThumbnailService;
 * the background jobs reach the same one through JobEnvironment::thumbnails().
 */
function thumbs(): ThumbnailService {
    static $thumbs; global $fs;
    // Each thumbnail kept is recorded in the media catalogue as it happens.
    return $thumbs ??= new ThumbnailService($fs, dirname(__DIR__).'/storage/.thumbnails',
        static function (string $file): void { media()->thumbnailKept($file); });
}

/**
* The media catalogue (CloudHub\Services\Media\MediaLibrary), sharing the
* request's database connection. Every route below that writes, moves or
* removes a file tells it, beside the ledger, share links and favorites.
*/
function media(): MediaLibrary {
    static $media = null; global $fs;
    return $media ??= new MediaLibrary(db(), $fs, thumbs(), dirname(__DIR__));
}

/**
 * Flag a video row that already has a cached frame.
 *
 * Without this the browser had to ask for every video thumbnail and treat the
 * failure as "not cached yet", which logged a failed request and a console
 * error for each one, and wasted a round trip. A stat or two per video here
 * replaces all of that. Shared by every route that hands out listing rows, so
 * a video opened from Favorites is not decoded again when the folder already
 * had its frame.
 */
function flag_video_thumbnail(array $entry, string $root): array {
    if (!empty($entry['isDirectory'])) return $entry;
    if (!ThumbnailService::isVideo((string)$entry['name'])) return $entry;
    // The row already says when the file changed. Asking the disk again cost a
    // stat per video, which on FUSE storage is what a cached listing saves.
    // (A file stamped exactly 0 reads as "now" in a row, so its frame goes
    // unflagged and is fetched once more -- a round trip, not a wrong answer.)
    $modified = strtotime((string)($entry['modified'] ?? ''));
    $entry['hasThumbnail'] = thumbs()->hasFrame($root.$entry['path'], $modified === false ? null : $modified);
    return $entry;
}

/** Already-compressed formats, which a ZIP stores rather than deflates again. */
const ZIP_STORED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'heif',
    'mp4', 'm4v', 'mov', 'mkv', 'webm', 'avi', '3gp', '3g2', 'mpeg', 'mpg', 'ogv',
    'mp3', 'm4a', 'aac', 'ogg', 'oga', 'opus', 'flac',
    'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'epub'];

/**
 * Send a cached thumbnail, answering conditional requests with 304.
 *
 * The URL carries the file's modification time and size and the thumbnail
 * format, so a cached entry is immutable for its URL and can be held for a
 * year. The ETag still matters for a reload, where the browser revalidates
 * regardless.
 */
function send_thumbnail(string $cache): never {
    clearstatcache(true, $cache);
    send_thumbnail_headers('"'.md5($cache.':'.(int)@filemtime($cache).':'.(int)@filesize($cache).':'.ThumbnailService::FORMAT).'"');
    // filesize() returns false on failure, which interpolates to an empty
    // Content-Length header rather than a number.
    $cachedSize = @filesize($cache);
    if ($cachedSize !== false)header('Content-Length: '.$cachedSize);
    readfile($cache);
    exit;
}

/** The same for a thumbnail made fresh and not kept -- see ThumbnailService::canKeep(). */
function send_thumbnail_bytes(string $bytes): never {
    send_thumbnail_headers('"'.md5($bytes).'"');
    header('Content-Length: '.strlen($bytes));
    echo $bytes;
    exit;
}

function send_thumbnail_headers(string $etag): void {
    header('Content-Type: image/webp');
    header('Cache-Control: private,max-age=31536000,immutable');
    header('X-Content-Type-Options: nosniff');
    header('ETag: '.$etag);
    $seen = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    if ($seen !== '' && (str_contains($seen, $etag) || $seen === '*')) {
        http_response_code(304);
        exit;
    }
}

function api_try(callable $fn): never {
    try {
        $r = $fn(); if ($r !== null)Http::json($r);
    }catch(RuntimeException $e) {
        $status = (int)$e->getCode(); if ($status < 400 || $status > 599)$status = 500; $codes = [400 => 'BAD_REQUEST',
            401 => 'UNAUTHORIZED',
            403 => 'FORBIDDEN',
            404 => 'NOT_FOUND',
            409 => 'CONFLICT',
            410 => 'GONE',
            413 => 'REQUEST_TOO_LARGE',
            415 => 'UNSUPPORTED_MEDIA_TYPE',
            419 => 'CSRF_FAILED',
            422 => 'VALIDATION_FAILED',
            429 => 'RATE_LIMITED',
            503 => 'NOT_AVAILABLE',
            507 => 'INSUFFICIENT_STORAGE'];
        /*
         * 5xx messages are hidden because they can carry internal detail, but a
         * status that appears in this map was chosen deliberately and its
         * message is written for the user. 507 ("you are over quota") is
         * useless as "an internal server error occurred" -- the caller cannot
         * act on what they are not told. So is 503, which this code raises
         * only to say what the server is missing (PHP's GD or zip extension,
         * a database update) and how to add it. A database error carries no
         * such message, whatever its code turns into here.
         */
        if ($e instanceof PDOException && $status === 503) $status = 500;
        $known = isset($codes[$status]);
        $msg = ($status >= 500 && !$known)?'An internal server error occurred':$e->getMessage();
        if ($status >= 500)error_log('['.Http::requestId().'] '.$e->getMessage());
        Http::error($status, $codes[$status]??'INTERNAL_ERROR', $msg);
    }catch(Throwable $e) {
        error_log('['.Http::requestId().'] '.get_class($e).': '.$e->getMessage()); Http::error(500, 'INTERNAL_ERROR', 'An internal server error occurred');
    }exit;
}
/**
 * Upload staging, built on first use.
 *
 * The constructor probes the staging directory with a real create/write/delete,
 * so building it eagerly made every request -- including anonymous share views
 * -- perform filesystem writes.
 */
function uploads(): UploadService {
    static $uploads; global $config, $fs;
    return $uploads ??= new UploadService($config, $fs);
}
/**
* The duplicate finder, built on first use like the upload service.
*/
function duplicates(): DuplicateFinder {
    static $finder; global $config, $fs;
    return $finder ??= new DuplicateFinder($config, $fs);
}
/**
* The upload ledger, sharing the request's database connection.
*/
/**
* Every account's favorites, sharing the request's database connection.
*/
function favorites(): FavoriteRepository {
    static $favorites = null;
    return $favorites ??= new FavoriteRepository(db());
}
function ledger(): StorageLedger {
    static $ledger = null;
    return $ledger ??= new StorageLedger(db());
}
/**
* The cache, configured on first use.
*
* Deferred like the services above, so a request that never lists anything --
* a thumbnail, a stream -- does not load it.
*/
function cache_ready(): void {
    static $ready = false; global $config;
    if (!$ready) { Cache::configure($config); $ready = true; }
}
/**
* Listings, search and favorites by way of the cache. See FileCache.
*/
function file_cache(): FileCache {
    static $cache = null; global $fs;
    cache_ready();
    return $cache ??= new FileCache($fs);
}
/**
* The store limit and per-account quota, sharing the request's ledger.
*
* The measuring and enforcing live in StorageQuota, so the background worker
* refuses exactly what these routes refuse. The functions below keep the names
* every route already calls.
*/
function quota(): StorageQuota {
    static $quota = null; global $fs, $config;
    return $quota ??= new StorageQuota($fs, $config, ledger(), dirname(__DIR__));
}
/** StorageQuota::sweepOccasionally(), after the cache it consults is configured. */
function sweep_ledger_occasionally(FileService $fs): void {
    cache_ready();
    quota()->sweepOccasionally();
}
/** Measured storage use, cached; see StorageQuota::report(). */
function storage_report(FileService $fs, array $config, bool $force = false): array {
    return quota()->report($force);
}
/**
* Refuse an upload that would breach the whole-store limit or the caller's own
* quota, before a single byte is staged. See StorageQuota::assertFits().
*/
function assert_upload_fits(FileService $fs, array $config, int $size): void {
    cache_ready();
    quota()->assertFits($size, Auth::user()['id'] ?? null);
}
function db(): PDO {
    return \CloudHub\Helpers\Db::connection();
}
/**
* Two-step verification by email, built on first use: only its own routes and
* a sign-in that needs it pay for reading the mail server's configuration.
*/
function two_factor(): TwoFactor {
    static $service = null; global $config;
    return $service ??= new TwoFactor(db(), new TwoFactorAccounts(db()), new LoginRateLimiter(db(), $config),
        Mail::fromConfig($config), $config);
}
/**
* api_try() for the two-step routes. Their refusals carry a stable code of
* their own -- a client tells "wrong code" from "expired" from "wait" by it --
* with details such as the attempts left, and a Retry-After when there is a
* wait. A 503 raised underneath (a database migrate.php has not updated) keeps
* its message, which says what to run.
*/
function two_factor_try(callable $fn): never {
    api_try(function () use ($fn) {
        try {
            return $fn();
        } catch (TwoFactorError $e) {
            if ($e->retryAfter > 0) header('Retry-After: '.$e->retryAfter);
            Http::error($e->getCode(), $e->errorCode, $e->getMessage(), $e->details);
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 503 || $e instanceof PDOException) throw $e;
            error_log('['.Http::requestId().'] '.$e->getMessage());
            Http::error(503, 'NOT_AVAILABLE', $e->getMessage());
        }
    });
}
/**
* The background queue and what its jobs work with, built on first use and
* sharing the request's connection. See CloudHub\Services\Jobs.
*/
function job_env(): JobEnvironment {
    static $env = null; global $config, $fs;
    return $env ??= new JobEnvironment($config, $fs, db(), dirname(__DIR__));
}
function job_types(): JobTypes {
    static $types = null;
    return $types ??= JobTypes::standard();
}
function worker_registry(): WorkerRegistry {
    static $registry = null;
    return $registry ??= new WorkerRegistry(dirname(__DIR__).'/storage/.cache/queue');
}
/**
* Who runs queued tasks: 'cli' when tools/worker.php is running, 'inline' when
* this web server runs them itself after answering, 'none' when they wait for
* a worker to be started.
*
* PHP's built-in server answers one request at a time unless it was started
* with PHP_CLI_SERVER_WORKERS, so a task run inside it would hold up every
* other request until it finished; there, only a worker runs tasks.
*/
function queue_runner(array $config): string {
    $mode = (string)$config['queue_runner'];
    $canInline = $mode !== 'worker' && !(PHP_SAPI === 'cli-server' && (int)getenv('PHP_CLI_SERVER_WORKERS') < 2);
    if ($mode === 'inline' && $canInline) return 'inline';
    if (worker_registry()->alive('cli') !== []) return 'cli';
    return $canInline ? 'inline' : 'none';
}
/**
* The role a task's type needs (JobType::capability), asked of the account
* queueing it or retrying it. The worker asks the owner again when it runs.
*/
function require_capability(string $capability): void {
    if ($capability === 'admin') Authorization::requireAdmin();
    elseif ($capability === 'write') Authorization::requireWrite();
}
/** Refuse a new task when the account already has its fill queued or running. */
function queue_admit(int $userId, array $config): void {
    $max = max(1, (int)$config['queue_max_active_per_user']);
    if (job_env()->jobs()->activeCount($userId) >= $max) {
        throw new RuntimeException('You already have '.$max.' tasks queued or running; wait for one to finish', 429);
    }
}
/** Queue a prepared job for the signed-in account and answer with it as its owner sees it. */
function queue_job(JobType $type, array $prepared, ?string $id = null): array {
    $user = Auth::user();
    $job = job_env()->jobs()->create((int)$user['id'], $type->name(), $prepared['label'], $prepared['target'], $prepared['payload'], $id);
    AuditLog::write(db(), 'job.queue', 'success', ['id' => $job['id'], 'type' => $type->name()]);
    return job_types()->present($job);
}
/**
* Whether a request that offers to run in the background should: it asked
* outright, or asked for 'auto' and is bigger than QUEUE_SYNC_MAX_FILES or
* QUEUE_SYNC_MAX_MB. Small work stays synchronous, as it always was, and so
* does everything when nothing would run the task.
*
* @param callable(int, int): bool $large whether the work exceeds that many files or bytes
*/
function queue_wanted(array $b, array $config, callable $large): bool {
    $asked = $b['background'] ?? false;
    if ($asked === true) return true;
    if ($asked !== 'auto' || queue_runner($config) === 'none') return false;
    return $large(max(1, (int)$config['queue_sync_max_files']), max(1, (int)$config['queue_sync_max_mb']) * 1048576);
}
/**
* Take items out of sight and queue their permanent deletion.
*
* Each item is renamed into the new job's holding folder -- instant, atomic,
* and the same filesystem, as ROOT_DIR/.jobs is inside the store -- before
* the job exists, so no worker can see the job without its items. An item
* that is gone by the time it is moved (restored a moment ago, say) is
* skipped; any other failure puts back what was moved and refuses the whole
* request. See CloudHub\Services\Jobs\PurgeJob.
*
* @param list<string> $items absolute paths
* @return array|null the job, or null when there was nothing left to delete
*/
function queue_purge(array $items, string $label, int $files): ?array {
    $env = job_env();
    $id = JobRepository::newId();
    $hold = PurgeJob::holdingDir($env, $id);
    $moved = [];
    // Put back only where nothing has appeared since: rename() replaces a
    // file, and a new upload under the old name must not be the one lost.
    // Whatever cannot go back stays held, and housekeeping deletes it -- the
    // deletion that was asked for -- rather than anything else.
    $undo = static function () use (&$moved, $hold, $env, $id): void {
        $stranded = false;
        foreach (array_reverse($moved) as $item) {
            if (file_exists($item) || is_link($item) || !@rename($hold.'/'.basename($item), $item)) $stranded = true;
        }
        if (!$stranded) { try { $env->removeWorkDir($id); } catch (Throwable) {} }
    };
    foreach ($items as $item) {
        if (@rename($item, $hold.'/'.basename($item))) { $moved[] = $item; continue; }
        if (!file_exists($item) && !is_link($item)) continue;
        $undo();
        throw new RuntimeException('Unable to delete '.basename($item), 500);
    }
    if (!$moved) { $undo(); return null; }
    try {
        return queue_job(job_types()->get('purge'), ['label' => $label, 'target' => '',
            'payload' => ['entries' => count($moved), 'files' => $files]], $id);
    } catch (Throwable $e) {
        $undo();
        throw $e;
    }
}
/**
* queue_purge() for a route that can still do the work itself: when the items
* cannot be taken out of sight -- a mount point inside the store, a folder
* that will not rename -- or the account has its fill of tasks, the route
* deletes synchronously, as it did before tasks existed. Null means "do it here".
*/
function queue_purge_or_null(array $items, string $label, int $files, array $config): ?array {
    try {
        queue_admit((int)Auth::user()['id'], $config);
        return queue_purge($items, $label, $files);
    } catch (RuntimeException $e) {
        if ($e instanceof PDOException) throw $e;
        error_log('['.Http::requestId().'] deleting in the foreground instead: '.$e->getMessage());
        return null;
    }
}
/** One of the signed-in account's jobs, or a 404 that says nothing about anyone else's. */
function job_for(string $id): array {
    return job_env()->jobs()->findFor($id, (int)Auth::user()['id']) ?? throw new RuntimeException('Task not found', 404);
}
/**
* Drop what a removed job kept for its owner -- an archive waiting to be
* downloaded -- now, rather than at the next housekeeping. A deletion's
* holding folder is housekeeping's: it may be large.
*/
function job_forget_output(string $id): void {
    try {
        $dir = job_env()->workDir($id);
        if (is_dir($dir.'/output') && !is_link($dir.'/output')) job_env()->files->deleteTree($dir.'/output');
        if (is_dir($dir) && (scandir($dir) ?: []) === ['.', '..']) @rmdir($dir);
    } catch (Throwable $e) {
        error_log('['.Http::requestId().'] task output cleanup failed: '.$e->getMessage());
    }
}
/**
* Answer now and keep running once the answer has gone.
*
* Under PHP-FPM (and LiteSpeed) the connection is handed back before the work
* starts. Elsewhere the length and Connection: close let the client finish
* reading; whether the server passes the answer on before the script ends is
* its business, and the web app never waits for this answer anyway.
*/
function finish_response_early(array $data): void {
    ignore_user_abort(true);
    @set_time_limit(0);
    @ini_set('zlib.output_compression', '0');
    $json = json_encode($data, JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    while (ob_get_level() > 0) @ob_end_clean();
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('Content-Length: '.strlen($json));
    header('Connection: close');
    echo $json;
    flush();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
}
/**
 * Absolute origin (scheme://host) for links handed to other people.
 *
 * X-Forwarded-Proto is only believed when TRUST_PROXY is set, matching
 * Security::isHttps(); otherwise anyone could flip a generated share link to
 * http:// by sending a header.
 */
function public_origin(array $config): string {
    $scheme = Security::isHttps($config)?'https':'http';
    $host = (string)($_SERVER['HTTP_HOST']??'');
    if ($host === '' || !preg_match('/^[A-Za-z0-9.\-]+(?::\d+)?$/', $host)) {
        $appUrl = trim((string)($config['app_url']??''));
        if ($appUrl !== '')return rtrim($appUrl, '/');
        $host = 'localhost';
    }
    return $scheme.'://'.$host;
}

/**
 * Public URL of a share token, e.g. https://host/base/share/TOKEN.png.
 *
 * The extension is decoration: it makes a link readable as what it points at,
 * and nothing on the way back in consults it. Only a plausible one is appended
 * -- lowercase alphanumeric, at most ten characters -- so a filename carrying
 * dots, spaces or control characters contributes nothing rather than something
 * surprising in a URL other people are going to paste. A file without an
 * extension simply gets none.
 */
function share_url(array $config, string $basePath, string $token, string $file = ''): string {
    // Encoded: an install in a folder called "Cloud File Hub" otherwise hands
    // out links with real spaces in them, which chat clients cut short.
    return public_origin($config).Http::encodePath($basePath).'/share/'.$token.share_url_suffix($file);
}

/** The ".ext" part of a share URL, or '' when the name does not offer a safe one. */
function share_url_suffix(string $file): string {
    $base = basename($file);
    // A dotfile's leading dot starts its name rather than an extension, so
    // ".hidden" would otherwise put ".hidden" on the URL as though it were one.
    if (str_starts_with($base, '.') && !str_contains(substr($base, 1), '.')) return '';
    $ext = strtolower((string)pathinfo($base, PATHINFO_EXTENSION));
    return preg_match('/^[a-z0-9]{1,10}$/', $ext) === 1 ? '.'.$ext : '';
}

/**
 * Resolve a share token to an on-disk file for an anonymous visitor.
 *
 * Returns [row, absolute path]. Expiry is enforced here so every share route --
 * viewer page, raw bytes and download alike -- goes through the same check.
 */
function share_resolve(FileService $fs, string $token): array {
    $stmt = db()->prepare('SELECT token,file_path,created_at,expires_at FROM share_links WHERE token=?');
    $stmt->execute([$token]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row)throw new RuntimeException('Share link not found or expired', 404);
    if ($row['expires_at'] && strtotime((string)$row['expires_at']) < time())throw new RuntimeException('Share link has expired', 410);
    $file = $fs->sanitize((string)$row['file_path']);
    if (!is_file($file))throw new RuntimeException('The shared file no longer exists', 404);
    return [$row, $file];
}

/**
 * Keep share links pointed at the file they were made for.
 *
 * A link is stored against a path. Without these, deleting a file left its
 * link alive, and whatever was later saved under the same name was served to
 * anyone holding the old link -- a file nobody chose to share -- while
 * renaming or moving a shared file silently broke its link.
 *
 * Paths are compared byte for byte (see ShareLinkRepository): the column's
 * collation calls "/Report.pdf" and "/report.pdf" one path, and renaming one
 * used to hand the other's public link to the renamed file. Failures are
 * logged rather than thrown: the file operation has already happened and must
 * still report its own outcome.
 */
function shares_forget(string $relative): void {
    try {
        (new ShareLinkRepository(db()))->forget($relative);
    } catch (Throwable $e) {
        error_log('['.Http::requestId().'] share cleanup failed: '.$e->getMessage());
    }
}

function shares_relocate(string $from, string $to): void {
    try {
        (new ShareLinkRepository(db()))->relocate($from, $to);
    } catch (Throwable $e) {
        error_log('['.Http::requestId().'] share relocation failed: '.$e->getMessage());
    }
}

function mime_renders_markup(string $mime): bool {
    // SVG is the one that hides inside an image/* prefix check: it is a
    // document that can carry <script>, so serving it inline puts attacker
    // markup on this origin under the viewer's session.
    return $mime === 'image/svg+xml'
        || $mime === 'text/html'
        || $mime === 'application/xhtml+xml'
        || $mime === 'text/xml'
        || $mime === 'application/xml';
}

/**
 * Whether the preview dialog should be handed this file as plain text.
 *
 * The dialog shows source files -- JSON, XML, HTML, scripts, configuration --
 * as escaped text, but libmagic names most of them something other than
 * text/plain, so the route refused them with a 415 the UI reported as
 * "Preview failed". They are served as text/plain instead: with nosniff a
 * browser never renders that as markup, so an HTML or SVG file previews as its
 * source and cannot execute on this origin.
 */
function preview_is_text(string $mime): bool {
    if (str_starts_with($mime, 'text/')) return true;
    return in_array($mime, [
        'application/json', 'application/javascript', 'application/x-javascript',
        'application/xml', 'application/xhtml+xml', 'image/svg+xml',
        'application/x-sh', 'application/x-shellscript', 'application/x-httpd-php', 'application/x-php',
        'application/sql', 'application/x-sql', 'application/yaml', 'application/x-yaml', 'application/toml',
        'application/x-empty', 'inode/x-empty',
    ], true);
}

/**
 * How a shared file should be presented to a logged-out visitor.
 *
 * Only these kinds render inline. Anything else -- documents, archives, and in
 * particular script-capable text such as HTML or SVG -- is downloaded instead,
 * so a share link can never execute markup on this origin.
 */
function share_media_kind(string $file): string {
    $mime = media_mime_type($file);
    if (mime_renders_markup($mime))return 'other';
    if (str_starts_with($mime, 'image/'))return 'image';
    if (str_starts_with($mime, 'video/'))return 'video';
    if (str_starts_with($mime, 'audio/'))return 'audio';
    return 'other';
}

/**
 * A storage server as an administrator sees it: credentials masked.
 *
 * Masked by what a key looks like rather than by a list of three names, which
 * left the HTTP adapter's `headers` -- where an API's bearer token lives -- and
 * an SFTP `passphrase` in the clear. PUT puts a masked value back unchanged.
 */
function mask_server(array $s): array {
    foreach (is_array($s['config'] ?? null) ? $s['config'] : [] as $k => $v) {
        if (!empty($v) && preg_match('/pass|secret|token|key|auth|header|credential|cookie/i', (string)$k)) $s['config'][$k] = '••••••••';
    }
    return $s;
}

/**
 * A storage server as any signed-in account may see it.
 *
 * /api/servers/active is readable by viewers, and the page that asks shows a
 * name and a type. It used to return each server's whole configuration --
 * hosts, accounts, paths and custom request headers -- to every account.
 */
function public_server(array $s): array {
    return ['id' => $s['id'], 'name' => $s['name'], 'type' => $s['type'], 'isActive' => $s['isActive'], 'isDefault' => $s['isDefault']];
}

/** The fields a server may be created or updated with, validated. */
function server_input(array $b, bool $partial): array {
    $types = ['local', 'ftp', 'sftp', 'smb', 'http_api'];
    if (!$partial || array_key_exists('name', $b)) {
        if (!is_string($b['name'] ?? null) || trim($b['name']) === '' || mb_strlen($b['name']) > 190) Http::error(422, 'VALIDATION_FAILED', 'name must be a string of 1 to 190 characters');
    }
    if (!$partial || array_key_exists('type', $b)) {
        if (!in_array($b['type'] ?? null, $types, true)) Http::error(422, 'VALIDATION_FAILED', 'type must be one of '.implode(', ', $types));
    }
    if (!$partial || array_key_exists('config', $b)) {
        if (!is_array($b['config'] ?? null) || ($b['config'] !== [] && array_is_list($b['config']))) Http::error(422, 'VALIDATION_FAILED', 'config must be an object');
    }
    return $b;
}

if ($path === '/api/auth/login' && $method === 'POST') api_try(function()use($config) {
    $b = Http::body(16384); $u = Http::string($b, 'username', 1, 100); $p = Http::string($b, 'password', 1, 4096);
    $limiter = new LoginRateLimiter(db(), $config); $limiter->assertAllowed($u);
    if (!Auth::login(db(), $u, $p)) {
        /*
         * The password was right, but the account wants its emailed code too:
         * the session is waiting for it and is not signed in. 401, because it
         * is not -- a client that knows nothing of two-step verification shows
         * the message rather than mistaking this for a success or for a wrong
         * password. No email is sent until the client asks for one
         * (/api/auth/two-factor/send), so such a client never costs a message.
         */
        if (($pending = Auth::pendingSecondFactor()) !== null) {
            $limiter->clearUserFailures($u);
            $twoFactor = two_factor()->beginSignIn();
            AuditLog::write(db(), 'auth.login', 'second_factor', [], ['id' => (int)$pending['user'], 'username' => (string)$pending['username']]);
            Http::json(['success' => false,
                'error' => ['code' => 'TWO_FACTOR_REQUIRED',
                    'message' => 'This account uses two-step verification. Enter the code sent to your email; if this app cannot ask for it, sign in from the web app.'],
                'requestId' => Http::requestId(),
                'twoFactor' => $twoFactor,
                'csrfToken' => $_SESSION['csrf']], 401);
        }
        $limiter->recordFailure($u); AuditLog::write(db(), 'auth.login', 'failure', ['username' => $u]); throw new RuntimeException('Invalid username or password', 401);
    }
    $limiter->clearUserFailures($u);
    AuditLog::write(db(), 'auth.login', 'success');
    return ['success' => true,
        'user' => Auth::user(),
        'csrfToken' => $_SESSION['csrf']];
});
if ($path === '/api/auth/status' && $method === 'GET') {
    $status = ['authenticated' => Auth::user() !== null, 'user' => Auth::user(), 'csrfToken' => $_SESSION['csrf']];
    // A session whose password was right and whose code is still awaited, so
    // a reload lands back on the code rather than on the password.
    if (Auth::user() === null && Auth::pendingSecondFactor() !== null) {
        try {
            $twoFactor = two_factor()->signInStatus();
            if ($twoFactor !== null) $status['twoFactor'] = $twoFactor;
        } catch (Throwable $e) {
            error_log('['.Http::requestId().'] two-step status unavailable: '.$e->getMessage());
        }
    }
    Http::json($status);
}
/*
 * The second step of signing in, for a session whose password was right.
 * These sit with the other /api/auth routes, outside the guard below that
 * needs a signed-in session, so each checks CSRF itself; the session's
 * pending sign-in is what they act on, and without one they answer 401.
 */
if (str_starts_with($path, '/api/auth/two-factor/') && $method === 'POST') two_factor_try(function () use ($path) {
    Auth::verifyCsrf();
    if ($path === '/api/auth/two-factor/send') return two_factor()->sendSignInCode();
    if ($path === '/api/auth/two-factor/cancel') { two_factor()->cancelSignIn(); return ['success' => true]; }
    if ($path !== '/api/auth/two-factor/verify') throw new RuntimeException('API endpoint not found', 404);
    $b = Http::body(4096);
    $code = array_key_exists('code', $b) ? Http::string($b, 'code', 1, 32) : null;
    $recovery = array_key_exists('recoveryCode', $b) ? Http::string($b, 'recoveryCode', 1, 64) : null;
    if (($code === null) === ($recovery === null)) Http::error(422, 'VALIDATION_FAILED', 'Send either code or recoveryCode');
    $signedIn = two_factor()->verifySignIn($code, $recovery);
    AuditLog::write(db(), 'auth.login', 'success', ['secondFactor' => $signedIn['method']]);
    $answer = ['success' => true, 'user' => $signedIn['user'], 'csrfToken' => $_SESSION['csrf']];
    if ($signedIn['recoveryCodesLeft'] !== null) $answer['recoveryCodesLeft'] = $signedIn['recoveryCodesLeft'];
    return $answer;
});
if ($path === '/api/auth/logout' && $method === 'POST') {
    Authorization::requireRead(); Auth::verifyCsrf(); AuditLog::write(db(), 'auth.logout'); Auth::logout(); Http::json(['success' => true]);
}
$isAuthEndpoint = str_starts_with($path, '/api/auth/');
$isProtectedApi = (str_starts_with($path, '/api/')&&!$isAuthEndpoint) || str_starts_with($path, '/webdav');
if ($isProtectedApi && $method !== 'OPTIONS') {
    Authorization::requireRead();
    /*
     * These POST routes do not write to the file store, so the write
     * capability does not apply to them. They still verify CSRF, and each
     * carries its own authorization:
     *
     *   download-zip     reads only; it POSTs because it takes a JSON body,
     *                    and demanding write locked viewers out of bulk download
     *   thumbnail/video  contributes a derived frame for a file the caller can
     *                    already watch
     *   users/me/password  changes the caller's own password, proven by
     *                    supplying the current one -- a viewer must be able to
     *                    rotate their own credentials
     *   favorites        stars and unstars a file for the caller alone (POST
     *                    and DELETE); a preference, never a change to a file
     *   users/me/two-factor/*  the caller's own two-step verification;
     *                    like the password, a viewer must be able to secure
     *                    their own account, and each change asks for the
     *                    password again and an emailed code
     *
     * POST /api/duplicates/scan is deliberately NOT on this list, though it
     * writes nothing to the file store either. Starting a scan walks the whole
     * store and reads files, which is precisely the on-demand expense
     * /api/storage/me refused to hand every account when it declined to honour
     * ?refresh. Reading the last result is a GET and needs only read, so a
     * viewer can see what a scan found without being able to start one.
     * POST /api/thumbnails/scan stays off it for the same reason: a slice
     * walks the store and decodes photos.
     */
    $writeExemptPost = ['/api/files/download-zip', '/api/thumbnail/video', '/api/users/me/password', '/api/favorites', '/api/users/me/two-factor/start', '/api/users/me/two-factor/resend', '/api/users/me/two-factor/confirm', '/api/users/me/two-factor/cancel'];
    /*
     * Background tasks decide per task, not per route: a checksum or an
     * archive to download is reading, cancelling or removing your own task
     * changes nothing in the store, and copying or extracting is writing. Each
     * /api/jobs route checks what its task's type needs (JobType::capability),
     * and the worker checks it again when the task runs. CSRF still applies.
     */
    $isJobRoute = $path === '/api/jobs' || str_starts_with($path, '/api/jobs/');
    /*
     * Everything that is not a read is a write -- by default, not by list.
     *
     * This used to name POST, PUT, PATCH and DELETE, so WebDAV's own verbs
     * walked straight past it with nothing but a session: a viewer could MKCOL
     * folders and MOVE any file over any other, which deletes the one it lands
     * on, permanently. PROPFIND is WebDAV's directory listing and the only
     * extension method that reads; anything else, including a verb nobody
     * handles, has to clear CSRF and the write capability first.
     */
    if (!in_array($method, ['GET', 'HEAD', 'OPTIONS', 'PROPFIND'], true)) {
        Auth::verifyCsrf();
        if (str_starts_with($path, '/api/servers'))Authorization::requireAdmin();
        elseif (!in_array($path, $writeExemptPost, true) && !$isJobRoute)Authorization::requireWrite();
    }
}
/*
 * A request that may have changed the file store retires the cache generation
 * as it finishes, whatever its outcome -- a copy that failed half way changed
 * the store too -- so no listing or favorite cached before it is believed
 * after it. See CloudHub\Helpers\Cache::bumpGeneration(). Shutdown functions
 * run before PHP completes the response (Http::json() sends no length and
 * flushes nothing early), so no client holds an answer before the bump.
 *
 * Registered after the guard, so a request turned away for want of a session,
 * a CSRF token or the write capability retires nothing. The exempt routes
 * cannot change a listed file: signing in and out, upload staging (the file
 * appears only at /complete, which is not exempt), video frames and the
 * thumbnail scan, which write only outside the store, bulk download, a
 * password, and the duplicate scan's own progress. Being wrong in the other
 * direction only costs a cache miss.
 */
$cacheNeutralWrites = ['/api/auth/login', '/api/auth/logout', '/api/uploads/init', '/api/uploads/chunk',
    '/api/uploads/cancel', '/api/uploads/cleanup', '/api/thumbnail/video', '/api/files/download-zip',
    '/api/users/me/password', '/api/duplicates/scan', '/api/thumbnails/scan'];
// Queueing, cancelling or removing a task changes nothing a listing shows.
// A task that writes to the store retires the generation itself when it
// finishes (Worker::execute()), which is the moment its changes are there.
if (str_starts_with($path, '/api/jobs')) $cacheNeutralWrites[] = $path;
if (!in_array($method, ['GET', 'HEAD', 'OPTIONS', 'PROPFIND'], true) && !in_array($path, $cacheNeutralWrites, true)) {
    register_shutdown_function(static function (): void {
        cache_ready();
        Cache::bumpGeneration();
    });
}
if ($path === '/api/files/config') Http::json([
    'readOnly' => $config['read_only'], 'allowDelete' => $config['allow_delete'], 'allowOverwrite' => $config['allow_overwrite'],
    'maxUploadMb' => $config['max_upload_mb'], 'maxUploadFiles' => $config['max_upload_files'],
    'chunkMb' => $config['upload_chunk_mb'], 'retryCount' => $config['upload_retry_count'],
    'conflict' => $config['upload_conflict'],
    // Published for the same reason the upload limits are: so a client sizes
    // its progress reporting from the server rather than a second copy of the
    // defaults, and can tell why files below a threshold never appear in a
    // duplicate scan. Their presence also tells a client whether this build
    // has the feature at all.
    'duplicateMinBytes' => $config['duplicate_min_bytes'],
    'duplicateScanSeconds' => $config['duplicate_scan_seconds'],
    'duplicateMaxFiles' => $config['duplicate_max_files'],
    // The thumbnail format, which goes in every thumbnail URL so a cache that
    // holds one for a year asks again when it changes -- and, by being here,
    // that this server keeps thumbnails and can make them ahead of time. The
    // Android app (Cloudhub-2, 5.0 and later) reads both: without them it
    // neither runs the scan nor offers to.
    'thumbnailFormat' => ThumbnailService::FORMAT,
    'thumbnailScanSeconds' => ThumbnailScan::SLICE_SECONDS,
]);
if ($path === '/api/files/list' && $method === 'GET') api_try(function()use($fs) {
    release_session_lock();
    $root = $fs->root();
    // Videos say whether a frame is cached; see flag_video_thumbnail(). The
    // flag is added after the cache, as frames come and go on their own.
    return array_map(fn(array $entry): array => flag_video_thumbnail($entry, $root),
        file_cache()->list((string)($_GET['path']??'/')));
});
// HEAD says whether a download will work without sending it: the web client
// asks first, then hands the URL to the browser's own download manager, which
// streams the file to disk instead of holding it in the page's memory.
if ($path === '/api/files/download' && ($method === 'GET' || $method === 'HEAD')) api_try(function()use($fs, $method) {
    release_session_lock();
    $f = $fs->existing((string)($_GET['path']??'')); if (!is_file($f))throw new RuntimeException('File not found', 404); header('Content-Type: '.mime_type($f)); header('Content-Disposition: '.content_disposition('attachment', basename($f))); $downloadSize = @filesize($f); if ($downloadSize !== false)header('Content-Length: '.$downloadSize); if ($method === 'GET')readfile($f); exit;
});
/**
* Streams a file for the authenticated preview dialog.
*
* The browser receives an inline disposition for previewable media. The route
* still uses FileService::sanitize() and the normal authenticated API guard, so
* arbitrary filesystem paths cannot be requested by the client.
*/

/**
* Streams authenticated media for the dedicated cfh-player route.
*
* This keeps video playback on the custom player while allowing the rest of
* the UI to use the generic preview endpoint for non-video assets.
*/
if (($path === '/api/files/stream') && ($method === 'GET' || $method === 'HEAD')) api_try(function()use($fs, $method) {
    release_session_lock();
    $f = $fs->existing((string)($_GET['path']??''));
    if (!is_file($f))throw new RuntimeException('File not found', 404);

    $mime = media_mime_type($f);
    if (!str_starts_with($mime, 'video/') && !str_starts_with($mime, 'audio/')) {
        throw new RuntimeException('This file type does not support media streaming', 415);
    }

    serve_file_range($f, $mime, 'inline', $method, ['Cache-Control: private,max-age=300']);
});
if (($path === '/api/files/preview') && ($method === 'GET' || $method === 'HEAD')) api_try(function()use($fs, $method) {
    release_session_lock();
    $f = $fs->existing((string)($_GET['path']??''));
    if (!is_file($f))throw new RuntimeException('File not found', 404);

    $mime = mime_type($f);
    // Textual files go to the dialog as plain text, which cannot render.
    if (preview_is_text($mime)) {
        serve_file_range($f, 'text/plain; charset=utf-8', 'inline', $method, ['Cache-Control: private,max-age=300']);
    }
    // Markup types are excluded even though SVG matches image/*: served inline
    // from this origin they execute script under the viewer's session.
    $inline = (str_starts_with($mime, 'image/') || str_starts_with($mime, 'audio/') || $mime === 'application/pdf' || $mime === 'text/plain')
        && !mime_renders_markup($mime);
    if (!$inline)throw new RuntimeException('This file type does not support inline preview', 415);

    serve_file_range($f, $mime, 'inline', $method, ['Cache-Control: private,max-age=300']);
});
if ($path === '/api/files/mkdir' && $method === 'POST') api_try(function()use($fs) {
    global $config; $fs->writable(); $b = Http::body(); $p = $fs->destination((string)($b['path']??'')); if (file_exists($p))throw new RuntimeException('Directory already exists', 409); if (!mkdir($p, 0775, true)&&!is_dir($p))throw new RuntimeException('Unable to create directory', 500); return ['success' => true,
        'message' => 'Directory created'];
});
if ($path === '/api/files/delete' && $method === 'DELETE') api_try(function()use($fs, $config) {
    $fs->writable();
    if (!$config['allow_delete'])throw new RuntimeException('Delete is not allowed', 403);
    $b = Http::body();
    $p = $fs->existing((string)($b['path']??''));
    if (!file_exists($p))throw new RuntimeException('File or directory not found', 404);

    // Permanent deletion is one keystroke away and irreversible, so unless the
    // deployment has opted out the item goes to the trash instead. The reply
    // says which happened, so the UI never claims the wrong thing.
    if (!$config['trash_enabled']) {
        $rel = $fs->relative($p);
        // A large folder leaves the listing at once and a worker deletes it,
        // when the client offers that; see queue_purge().
        if (queue_wanted($b, $config, static fn(int $maxFiles): bool => Tree::measure($fs, $p, $maxFiles)['truncated'])
            && ($job = queue_purge_or_null([$p], 'Delete "'.basename($p).'"', 0, $config)) !== null) {
            ledger()->forget($rel);
            shares_forget($rel);
            favorites()->forget($rel);
            thumbs()->removed($rel);
            media()->removed($rel);
            AuditLog::write(db(), 'file.delete', 'success', ['path' => $rel, 'job' => $job['id']]);
            Http::json(['success' => true, 'trashed' => false, 'queued' => true, 'job' => $job, 'message' => 'Deleting in the background'], 202);
        }
        $fs->deleteTree($p);
        ledger()->forget($rel);
        shares_forget($rel);
        favorites()->forget($rel);
        thumbs()->removed($rel);
        media()->removed($rel);
        AuditLog::write(db(), 'file.delete', 'success', ['path' => $rel]);
        return ['success' => true, 'trashed' => false, 'message' => 'Deleted permanently'];
    }
    // The ledger rows go with the trash entry, so a restore gives the bytes
    // back to whoever uploaded them rather than to nobody -- and so do the
    // favorites, so a restore is a real undo, and the media catalogue's rows,
    // so a restored photo keeps its original name and upload date. Share links
    // do not: a link is a grant to someone else, and a delete is the moment to
    // withdraw it.
    $trashed = $fs->relative($p);
    $meta = $fs->trash($p, Auth::user()['username'] ?? null, ledger()->rowsUnder($trashed), favorites()->rowsUnder($trashed), media()->rowsUnder($trashed));
    ledger()->forget($meta['originalPath']);
    shares_forget($meta['originalPath']);
    favorites()->forget($meta['originalPath']);
    // Made again if it is ever restored: a thumbnail is not worth keeping
    // for something in the trash, and the trash holds no mirror of its own.
    thumbs()->removed($meta['originalPath']);
    media()->removed($meta['originalPath']);
    purge_expired_trash_occasionally($fs, (int)$config['trash_retention_days']);
    AuditLog::write(db(), 'file.trash', 'success', ['path' => $meta['originalPath'], 'id' => $meta['id']]);
    return ['success' => true, 'trashed' => true, 'id' => $meta['id'], 'message' => 'Moved to trash'];
});
/**
* Move and copy.
*
* Both take a list of source paths and one destination folder, because these
* are selection operations: the interesting case is twenty files at once. A
* failure on one item does not abandon the rest -- every source is attempted
* and the failures come back named, so the caller can report exactly what did
* not make it rather than a single misleading "failed".
*/
$relocate = function(callable $apply, string $verb)use($fs, $config): array {
    $fs->writable();
    $b = Http::body(65536);
    $paths = array_values(array_filter((array)($b['paths']??[]), 'is_string'));
    if (!$paths)throw new RuntimeException('No items were given to '.$verb, 400);
    if (count($paths) > 500)throw new RuntimeException('Too many items in one request', 413);

    $destination = $fs->existing((string)($b['destination']??'/'));
    if (!is_dir($destination))throw new RuntimeException('The destination is not a folder', 400);

    $done = 0; $failed = [];
    foreach ($paths as $rel) {
        // Reset per item, so a refusal below is judged on this item alone and
        // never on the previous iteration's target.
        $target = null; $applied = false;
        try {
            $source = $fs->existing($rel);
            $target = $fs->childPath($destination, basename($source));

            // Copying into the same folder is a legitimate way to duplicate
            // something; moving into it is a no-op worth reporting.
            if ($verb === 'move' && dirname($source) === rtrim($destination, '/'))throw new RuntimeException('It is already in that folder', 409);
            // Moving or copying a folder into itself would either lose the
            // folder or recurse forever, depending on the operation.
            if (is_dir($source) && str_starts_with($destination.'/', $source.'/'))throw new RuntimeException('A folder cannot be moved into itself', 409);
            if (file_exists($target)) {
                if (!$config['allow_overwrite'])throw new RuntimeException('An item with that name is already there', 409);
                $target = $fs->freeName($target);
            }

            // A copy is new bytes, so it has to fit the way an upload does. It
            // was charged to the copier afterwards but never checked first, so
            // copying one file a hundred times stepped past any quota and
            // could fill the disk.
            if ($verb === 'copy') assert_upload_fits($fs, $config, (int)($fs->measure($source)['bytes'] ?? 0));
            $applied = true;
            $apply($source, $target);
            // A move carries its attribution with it. A copy creates new bytes,
            // so it is charged to whoever made it -- otherwise a quota is
            // avoided by uploading one file and copying it a hundred times.
            if ($verb === 'move') {
                ledger()->relocate($fs->relative($source), $fs->relative($target));
                shares_relocate($fs->relative($source), $fs->relative($target));
                favorites()->relocate($fs->relative($source), $fs->relative($target));
                thumbs()->moved($fs->relative($source), $fs->relative($target));
                media()->moved($fs->relative($source), $fs->relative($target));
            } else {
                foreach ($fs->copiedFiles($target) as $copied) {
                    ledger()->record($fs->relative($copied), basename($copied),
                        (int)(filesize($copied)?:0), null, Auth::user()['id'] ?? null);
                }
                // A copy is a new file in the catalogue, described before its
                // thumbnail arrives so that thumbnail lands on its row.
                media()->addedTree($fs->relative($target));
                // The same picture, so the same thumbnail rather than a decode.
                thumbs()->copied($fs->relative($source), $fs->relative($target));
            }
            $done++;
        }catch(RuntimeException $e) {
            // A copy that threw partway still wrote files. Attribution ran
            // only on success, so those bytes sat on disk with no ledger row
            // and stopped counting against anyone's quota; repeated failures
            // accumulated untracked storage. Charge whatever actually landed
            // -- deleting it instead would destroy data on a partial failure.
            // Only once the copy had begun: a copy refused before it -- the
            // name is taken, the quota is full -- wrote nothing, and $target
            // then names somebody else's file, which this used to charge to
            // the copier, taking it off its real uploader's account.
            if ($verb === 'copy' && $applied) {
                foreach ($fs->copiedFiles($target) as $copied) {
                    ledger()->record($fs->relative($copied), basename($copied),
                        (int)(filesize($copied)?:0), null, Auth::user()['id'] ?? null);
                }
                if (file_exists($target)) media()->addedTree($fs->relative($target));
            }
            $failed[] = ['path' => $rel, 'message' => $e->getMessage()];
        }
    }
    AuditLog::write(db(), 'file.'.$verb, $failed?'partial':'success',
        ['destination' => $fs->relative($destination), 'completed' => $done, 'failed' => count($failed)]);
    return ['success' => $failed === [], 'completed' => $done, 'failed' => $failed];
};
if ($path === '/api/files/move' && $method === 'POST') api_try(function()use($relocate) {
    return $relocate(function(string $src, string $dst) {
        if (!rename($src, $dst))throw new RuntimeException('The move failed', 500);
    }, 'move');
});
if ($path === '/api/files/copy' && $method === 'POST') api_try(function()use($relocate, $fs, $config) {
    /*
     * A client may offer to have a large copy done in the background
     * ("background": "auto", or true to insist). Without it -- as the Android
     * app and scripts call it -- the copy is made here, as it always was.
     */
    $b = Http::body(65536);
    $large = static function (int $maxFiles, int $maxBytes) use ($b, $fs): bool {
        $files = 0; $bytes = 0;
        foreach (array_filter((array)($b['paths'] ?? []), 'is_string') as $p) {
            try { $m = Tree::measure($fs, $fs->existing($p), $maxFiles - $files, $maxBytes - $bytes); }
            catch (RuntimeException) { continue; }
            $files += $m['files']; $bytes += $m['bytes'];
            if ($m['truncated'] || $files > $maxFiles || $bytes > $maxBytes) return true;
        }
        return false;
    };
    if (queue_wanted($b, $config, $large)) {
        queue_admit((int)Auth::user()['id'], $config);
        $type = job_types()->get('copy');
        $prepared = $type->prepare(['paths' => $b['paths'] ?? null, 'destination' => $b['destination'] ?? '/'], job_env(), Auth::user());
        Http::json(['success' => true, 'queued' => true, 'job' => queue_job($type, $prepared), 'message' => 'Copying in the background'], 202);
    }
    return $relocate(fn(string $src, string $dst) => $fs->copyTree($src, $dst), 'copy');
});
/**
* Recursive search.
*
* The client-side filter only ever saw the folder already on screen, so a file
* one folder over looked like it did not exist. This walks the tree under a
* starting folder, under both a result cap and a node-visit cap so a deep tree
* cannot turn one keystroke into an unbounded walk.
*/
if ($path === '/api/files/search' && $method === 'GET') api_try(function()use($fs) {
    release_session_lock();
    $q = trim((string)($_GET['q']??''));
    if (mb_strlen($q) < 2)throw new RuntimeException('Enter at least two characters to search', 400);
    if (mb_strlen($q) > 255)throw new RuntimeException('That search term is too long', 400);
    $limit = max(1, min(500, (int)($_GET['limit']??200)));
    // How long to walk before answering with what has been found so far. A
    // client that asks again when the answer says `incomplete` sees results
    // as they grow; one that does not gets up to twenty seconds, enough for a
    // phone's whole storage in one answer.
    $budget = isset($_GET['budget']) ? max(250, min(20000, (int)$_GET['budget'])) : 20000;

    // The same answer as $fs->search(); after the first, searches replay a
    // record of the folders walked, re-proving each one against the disk.
    $found = file_cache()->search((string)($_GET['path']??'/'), $q, $limit, $budget);
    return ['query' => $q, 'results' => $found['results'], 'truncated' => $found['truncated'],
        'incomplete' => $found['incomplete'], 'scanned' => $found['scanned']];
});
/**
* Favorites: the files an account has starred, for its Favorites screen.
*
* The same contract as Cloudhub-2's, which the Android app speaks. A favorite
* is the caller's own preference rather than a change to the file store, which
* is why a viewer may keep them, why read-only mode does not stop them, and why
* the route is on the write guard's exempt list -- CSRF is still checked for
* both writes.
*
* The folder listing deliberately does not say which of its files are
* favorites. It touches no database, and a gallery fires it beside forty
* thumbnail requests; one query per folder opened to decorate it would change
* that for every visit. Clients read this list once and keep it in step with
* what they star.
*
* Files only. A folder is a place, and the file browser is where places are.
*/
if ($path === '/api/favorites' && $method === 'GET') api_try(function()use($fs) {
    release_session_lock();
    $user = (int)Auth::user()['id'];
    $root = $fs->root();
    $rows = favorites()->list($user);
    // Only a 404 counts as gone -- removed by a route CloudHub does not see,
    // such as a change made on the disk itself. Anything else is no evidence
    // of that, so the favorite is kept and merely not shown. See describeMany().
    $described = file_cache()->describeMany('favorites_'.$user, array_column($rows, 'path'));
    $entries = [];
    $gone = $described['gone'];
    foreach ($rows as $i => $row) {
        $entry = $described['rows'][$i] ?? null;
        if ($entry === null) continue;
        if ($entry['isDirectory']) { $gone[] = $row['path']; continue; }
        $entries[] = flag_video_thumbnail($entry, $root)
            + ['favoritedAt' => gmdate('c', (int)strtotime($row['createdAt']))];
    }
    // Forgotten rather than hidden, so a file saved later under the same name
    // does not arrive already starred.
    if ($gone) favorites()->removeMany($user, $gone);
    return ['favorites' => $entries, 'limit' => FavoriteRepository::MAX_PER_USER];
});
if ($path === '/api/favorites' && $method === 'POST') api_try(function()use($fs) {
    release_session_lock();
    $b = Http::body(16384);
    $f = $fs->existing(Http::string($b, 'path', 1, 4096));
    if (!is_file($f)) throw new RuntimeException('Only files can be favorites', 400);
    // The canonical path, as share links store it: the spelling that rename,
    // move and delete look for when they bring favorites along.
    $rel = $fs->relative($f);
    $added = favorites()->add((int)Auth::user()['id'], $rel);
    return ['success' => true, 'favorite' => true, 'added' => $added, 'path' => $rel,
        'message' => 'Added to favorites'];
});
if ($path === '/api/favorites' && $method === 'DELETE') api_try(function()use($fs) {
    release_session_lock();
    $b = Http::body(16384);
    $asked = Http::string($b, 'path', 1, 4096);
    // Unstarring has to work for a file that is no longer there, which
    // existing() refuses; the path is then cleaned the same way it was when
    // it was stored.
    try {
        $rel = $fs->relative($fs->existing($asked));
    } catch (RuntimeException $e) {
        if ($e->getCode() !== 404) throw $e;
        $rel = $fs->relative($fs->sanitize($asked));
    }
    $removed = favorites()->remove((int)Auth::user()['id'], $rel);
    return ['success' => true, 'favorite' => false, 'removed' => $removed, 'path' => $rel,
        'message' => 'Removed from favorites'];
});
/**
* The media catalogue: every photo and video in the store, newest upload first.
*
*   GET /api/media                   a page of it: ?type=image|video, ?folder=
*                                    (everything beneath it), ?limit= (1-500,
*                                    default 100), ?offset=
*   GET /api/media?path=/a/b.jpg     one file's row
*   GET /api/media?id=12             one row by its id
*
* A read, open to every signed-in account the way a folder listing is. Rows
* are described by MediaLibrary; see there for what each field means.
*/
if ($path === '/api/media' && $method === 'GET') api_try(function()use($fs) {
    release_session_lock();
    $library = media();
    if (!$library->ready()) throw new RuntimeException('The media catalogue needs a database update: run php database/migrate.php on the server', 503);
    $repo = $library->repository();

    if (isset($_GET['id'])) {
        $row = ctype_digit((string)$_GET['id']) ? $repo->byId((int)$_GET['id']) : null;
        if ($row === null) throw new RuntimeException('That is not in the media catalogue', 404);
        return ['media' => MediaLibrary::present($row)];
    }
    if (isset($_GET['path'])) {
        $row = $repo->byPath($fs->relative($fs->existing((string)$_GET['path'])));
        if ($row === null) throw new RuntimeException('That file is not in the media catalogue', 404);
        return ['media' => MediaLibrary::present($row)];
    }

    $type = $_GET['type'] ?? null;
    if ($type !== null && !in_array($type, ['image', 'video'], true)) throw new RuntimeException('type must be image or video', 400);
    $folder = isset($_GET['folder']) ? $fs->existing((string)$_GET['folder']) : null;
    if ($folder !== null && !is_dir($folder)) throw new RuntimeException('That is not a folder', 400);
    $limit = max(1, min(\CloudHub\Repositories\MediaRepository::MAX_PAGE, (int)($_GET['limit'] ?? 100)));
    $offset = max(0, (int)($_GET['offset'] ?? 0));
    $filter = ['type' => $type, 'folder' => $folder === null ? null : $fs->relative($folder)];
    return [
        'media' => array_map([MediaLibrary::class, 'present'], $repo->page($filter, $limit, $offset)),
        'total' => $repo->count($filter),
        'limit' => $limit,
        'offset' => $offset,
    ];
});
/**
* Trash.
*
* Listing is a read: anyone who could see a file before it was deleted can see
* that it is in the trash. Restoring and purging change the file store, so the
* generic write check above already applies to them.
*/
/**
* Storage usage, for the administrator dashboard.
*
* Administrator-only: it names the largest files in the store and how much
* every account has uploaded, which is more than a viewer needs to know.
*
* Measuring walks the whole tree, so the result is cached; ?refresh=1 forces a
* fresh measurement for the Recalculate button.
*/
/**
* Find byte-identical photos and videos.
*
* One POST does a bounded slice of the work and returns progress; the browser
* polls until `done`. Hashing a media library outright would not finish inside
* one request on the device this runs on, and a scan that cannot report
* progress is indistinguishable from one that has hung.
*
* Reading only, so the session lock goes back immediately -- otherwise the poll
* loop would serialise every other request the page makes behind it.
*/
if ($path === '/api/duplicates/scan' && $method === 'POST') api_try(function() {
    // Defence in depth rather than the operative check: the guard above has
    // already required write for any POST, which is what keeps starting a scan
    // to editors. See the note beside $writeExemptPost for why that is
    // deliberate here.
    Authorization::requireRead();
    release_session_lock();
    duplicates_idle();

    $b = Http::body();
    return duplicates()->scan((string)($b['path'] ?? '/'), !empty($b['restart']));
});
/**
* A background scan (DuplicatesJob) drives the same finder, whose one saved
* scan belongs to the whole installation; a slice advanced here meanwhile
* would overwrite its progress, or start the scan over under it. Reading the
* result as it grows is what GET is for.
*/
function duplicates_idle(): void {
    if (job_env()->jobs()->anyActive('duplicates')) {
        throw new RuntimeException('A duplicate scan is running in the background; its results appear here as it goes', 409);
    }
}
// The operative check for reading a finished scan: any signed-in account may
// see what the last one found.
if ($path === '/api/duplicates/scan' && $method === 'GET') api_try(function() {
    Authorization::requireRead();
    release_session_lock();
    return duplicates()->state() ?? ['done' => false, 'groups' => [], 'scanned' => 0, 'started' => false];
});
if ($path === '/api/duplicates/scan' && $method === 'DELETE') api_try(function() {
    Authorization::requireRead();
    duplicates_idle();
    duplicates()->reset();
    return ['success' => true];
});
/**
* Thumbnails for what is already in the store, made ahead of anyone looking.
*
* The same shape as the duplicate scan: POST to start or carry on -- again
* while `done` is false -- and GET to read how far it has got, doing no work.
* Starting or continuing needs write access, as the guard above enforces for
* POST: it walks the store and decodes photos. A finished scan stands for a
* day, so a client may ask on every start and usually cost nothing;
* `restart` begins one regardless. The Android app (Cloudhub-2, 5.0 and
* later) keeps it going in the background for accounts that may write. See
* ThumbnailScan, and tools/thumbnails.php for the command line.
*
* `rebuild` (administrators) begins a scan that makes every image's thumbnail
* again, current or not, and `videos` with it drops every video frame too;
* carrying it on is an ordinary POST. The Storage page runs one to the end as
* a task (RebuildThumbnailsJob), whose Cancel stops it.
*
* It needs no task of its own: a slice is bounded, its place is kept on disk,
* and its lock -- shared with the command line -- turns a second caller away
* as `busy` rather than letting two slices overlap. The Tasks page's "Make
* thumbnails" (ThumbnailsJob) can run beside it; a thumbnail is made under
* its own lock, so a photo is decoded once whoever gets there first.
*/
if ($path === '/api/thumbnails/scan') {
    // With the media catalogue, so the same background scan brings every
    // file's catalogue row up to date -- the files uploaded before it too.
    $thumbnailScan = fn(): ThumbnailScan => new ThumbnailScan($fs, thumbs(), dirname(__DIR__).'/storage/.cache', media());

    if ($method === 'GET') api_try(function()use($thumbnailScan) {
        release_session_lock();
        return $thumbnailScan()->progress();
    });

    if ($method === 'POST') api_try(function()use($thumbnailScan) {
        $body = Http::body();
        // Beginning a rebuild decodes every photo in the store again, which
        // carrying a scan on or restarting one never does for a photo that
        // has a thumbnail: an administrator's call. Carrying a rebuild on once
        // it is under way is not, so the app's ordinary slices help it along.
        $rebuild = !empty($body['rebuild']);
        if ($rebuild) Authorization::requireAdmin();
        // Without GD a rebuild would "finish" at once, every photo skipped.
        if ($rebuild && !extension_loaded('gd')) throw new RuntimeException(ThumbnailService::NO_GD, 503);
        // A slice reads and writes for seconds; nothing in it touches the
        // session, so the account's other requests are not held behind it.
        release_session_lock();
        @set_time_limit(ThumbnailScan::SLICE_SECONDS + 60);
        return $thumbnailScan()->run(ThumbnailScan::SLICE_SECONDS, !empty($body['restart']), $rebuild, !empty($body['videos']));
    });
}
/**
* Background tasks: long file operations a worker runs while nobody waits.
*
* Every route here is scoped to the signed-in account. A task id is 32 hex
* characters or it names nothing, and another account's task is "not found",
* never "forbidden", so ids cannot be probed. Queueing checks the role the
* task's type needs and validates every parameter into canonical paths
* (JobType::prepare()); the worker checks the account and the paths again
* when it runs. Only registered types can be queued, and only those a client
* may queue directly -- a deletion's task is prepared by the route that takes
* the items out of sight.
*
*   GET    /api/jobs                    this account's tasks (?active=1: unfinished only)
*   POST   /api/jobs                    queue one: {"type": ..., "params": {...}}
*   GET    /api/jobs/{id}               one task
*   POST   /api/jobs/{id}/cancel        stop it: at once if queued, at its next checkpoint if running
*   POST   /api/jobs/{id}/retry         queue a failed or cancelled task again
*   DELETE /api/jobs/{id}               forget a finished task, and its download
*   GET    /api/jobs/{id}/download      a finished archive
*   POST   /api/jobs/clear              forget every finished task
*   POST   /api/jobs/run                run queued tasks here, after answering, when no worker does
*/
if ($path === '/api/jobs' && $method === 'GET') api_try(function()use($config) {
    release_session_lock();
    $user = (int)Auth::user()['id'];
    $jobs = job_env()->jobs();
    $types = job_types();
    return ['jobs' => array_map(static fn(array $job): array => $types->present($job), $jobs->listFor($user, !empty($_GET['active']))),
        'active' => $jobs->activeCount($user), 'runner' => queue_runner($config)];
});
if ($path === '/api/jobs' && $method === 'POST') api_try(function()use($config, $fs) {
    $user = Auth::user();
    $b = Http::body(262144);
    $type = job_types()->get(Http::string($b, 'type', 1, 32));
    if ($type === null || !$type->clientCreatable()) throw new RuntimeException('Unknown operation', 400);
    $params = $b['params'] ?? [];
    if (!is_array($params) || ($params !== [] && array_is_list($params))) Http::error(422, 'VALIDATION_FAILED', 'params must be an object');
    require_capability($type->capability($params));
    queue_admit((int)$user['id'], $config);
    // One at a time means one waiting too: a second duplicate scan queued
    // behind the first would only start the same scan over when it ends.
    if ($type->exclusive() && job_env()->jobs()->anyActive($type->name())) {
        throw new RuntimeException('One of these is already queued or running; wait for it to finish', 409);
    }
    $prepared = $type->prepare($params, job_env(), $user);
    require_capability($type->capability($prepared['payload']));
    if ($type->writesStore($prepared['payload'])) $fs->writable();
    Http::json(['success' => true, 'job' => queue_job($type, $prepared)], 201);
});
if ($path === '/api/jobs/clear' && $method === 'POST') api_try(function() {
    $user = (int)Auth::user()['id'];
    $removed = 0;
    foreach (job_env()->jobs()->finishedFor($user) as $job) {
        if (!job_env()->jobs()->remove($job['id'], $user)) continue;
        job_forget_output($job['id']);
        $removed++;
    }
    return ['success' => true, 'removed' => $removed];
});
if ($path === '/api/jobs/run' && $method === 'POST') api_try(function()use($config) {
    release_session_lock();
    if (queue_runner($config) !== 'inline') return ['success' => true, 'running' => false];
    // One web runner at a time is plenty: a second would only compete with
    // the first for the same queue, holding another server process to do it.
    if (worker_registry()->alive('web') !== []) return ['success' => true, 'running' => true];
    $worker = new Worker(job_env(), job_types(), worker_registry(), 'web',
        static function (string $line): void { error_log('[queue] '.$line); });
    $worker->beat();
    finish_response_early(['success' => true, 'running' => true]);
    cache_ready();
    // The answer has gone, so nothing below may try to send another: a
    // failure is the log's, and the task it hit is recovered like any other.
    try {
        $worker->runUntilIdle();
    } catch (Throwable $e) {
        error_log('[queue] '.get_class($e).': '.$e->getMessage());
    } finally {
        $worker->shutdown();
    }
    exit;
});
if (preg_match('#^/api/jobs/([a-f0-9]{32})(?:/(cancel|retry|download))?$#', $path, $m)) api_try(function()use($m, $method, $config, $fs) {
    $job = job_for($m[1]);
    $type = job_types()->get($job['type']);
    $action = $m[2] ?? '';
    $user = (int)Auth::user()['id'];
    $jobs = job_env()->jobs();

    if ($action === '' && $method === 'GET') {
        release_session_lock();
        return ['job' => job_types()->present($job)];
    }
    if ($action === 'download' && ($method === 'GET' || $method === 'HEAD')) {
        release_session_lock();
        $file = $type?->download($job, job_env());
        if ($file === null) throw new RuntimeException('This task has nothing to download, or its download has been removed', 404);
        serve_file_range($file['path'], $file['mime'], 'attachment', $method, ['Cache-Control: private,no-store']);
    }
    if ($action === 'cancel' && $method === 'POST') {
        $outcome = $jobs->requestCancel($job['id'], $user, $type?->cancelableWhileRunning() ?? true, $type?->cancelableWhilePending() ?? true);
        AuditLog::write(db(), 'job.cancel', 'success', ['id' => $job['id'], 'type' => $job['type']]);
        return ['success' => true, 'status' => $outcome, 'job' => job_types()->present($jobs->find($job['id']) ?? $job)];
    }
    if ($action === 'retry' && $method === 'POST') {
        if ($type === null) throw new RuntimeException('This kind of task is not supported by this version of CloudHub', 409);
        // Asked again: the account may have been demoted, or the server made
        // read-only, since the task was first queued.
        require_capability($type->capability($job['payload']));
        if ($type->writesStore($job['payload'])) $fs->writable();
        queue_admit($user, $config);
        if (!$jobs->retry($job['id'], $user)) throw new RuntimeException('Only a failed or cancelled task can be retried', 409);
        AuditLog::write(db(), 'job.retry', 'success', ['id' => $job['id'], 'type' => $job['type']]);
        return ['success' => true, 'job' => job_types()->present($jobs->find($job['id']) ?? $job)];
    }
    if ($action === '' && $method === 'DELETE') {
        if (!$jobs->remove($job['id'], $user)) throw new RuntimeException('Only a finished task can be removed; cancel it first', 409);
        job_forget_output($job['id']);
        return ['success' => true];
    }
    throw new RuntimeException('API endpoint not found', 404);
});
/**
* What the storage this install writes to can actually do.
*
* The same report tools/storage-check.php prints, for an install with no PHP
* CLI -- which KSWEB may well be. It is also the more trustworthy of the two
* there: a shell from a different PHP, Termux for instance, reports its own
* php.ini, user and permissions rather than the ones actually serving uploads,
* which are the values a deployment question is about.
*
* Administrator-only. An earlier version of this diagnostic sat at the project
* root reachable by anyone, dumping absolute paths and a listing of every user
* file, and was removed for it; tools/storage-check.php's docblock records why.
* This one is authenticated, admin-gated, and reports directory entry counts
* rather than names. Absolute paths stay: an administrator can already read
* every file in the store, so a path tells them nothing new, and it is usually
* where a broken deployment is hiding.
*
* Measuring throughput writes and reads a probe file, so it is opt-in via
* ?measure=1 and bounded by ?mb=. A route that moves tens of megabytes every
* time it is called is a way to make the server do expensive work on demand --
* the objection that kept ?refresh off /api/storage/me.
*/
if ($path === '/api/system/storage' && $method === 'GET') api_try(function()use($config) {
    Authorization::requireAdmin();
    release_session_lock();

    $megabytes = empty($_GET['measure']) ? 0 : max(1, min(64, (int)($_GET['mb'] ?? 16)));
    return (new StorageDiagnostics($config, dirname(__DIR__)))->report($megabytes);
});
if ($path === '/api/storage/usage' && $method === 'GET') api_try(function()use($fs, $config) {
    Authorization::requireAdmin();
    release_session_lock();

    $report = storage_report($fs, $config, !empty($_GET['refresh']));

    // Drop ledger rows whose file has since gone by a route CloudHub does not
    // see. Without this the per-account figures below drift upwards forever on
    // an installation that has no quota configured, because nothing else calls
    // the sweep.
    ledger()->sweep($fs);

    // Usage per account, with names resolved here rather than in the ledger so
    // that it stays a pure accounting table.
    $names = [];
    foreach ((new UserRepository(db()))->all() as $u)$names[(int)$u['id']] = $u['username'];
    $byUser = array_map(fn(array $r) => [
        'userId' => $r['userId'],
        'username' => $r['userId'] === null?null:($names[$r['userId']] ?? 'deleted account'),
        'bytes' => $r['bytes'], 'files' => $r['files'],
    ], ledger()->usageByUser());

    return $report + [
        'storageLimitBytes' => (int)round((float)$config['storage_limit_gb'] * 1073741824),
        'userQuotaBytes' => (int)round((float)$config['user_quota_gb'] * 1073741824),
        'cacheSeconds' => (int)$config['usage_cache_seconds'],
        'byUser' => $byUser,
    ];
});
/**
* What *this* account is using, readable by anyone signed in.
*
* /api/storage/usage is admin-only, which left an account with a quota no way
* to see how much of it it had used -- it found out when an upload came back
* 507 after the fact.
*
* Deliberately never forces a measurement. Walking the whole store is
* expensive, and a route every account can call must not be a way to make the
* server do that on demand; ?refresh stays admin-only on the route above.
*
* The response shape is shared with the Android build (TippieNL/Cloudhub-2),
* so field names and types here are a contract -- `versions` is reported as
* zeroes rather than omitted because this build has no file-versioning
* feature and a client reading the field should not have to special-case it.
*/
if ($path === '/api/storage/me' && $method === 'GET') api_try(function()use($fs, $config) {
    release_session_lock();
    $user = Auth::user();

    // Swept exactly as assert_upload_fits() does, so the figure shown here is
    // the figure that will refuse an upload. A number that disagrees with the
    // error you eventually get is worse than no number.
    sweep_ledger_occasionally($fs);

    $report = storage_report($fs, $config);
    $used = $user === null?0:ledger()->usage((int)$user['id']);

    return [
        'usedBytes' => $used,
        'quotaBytes' => (int)round((float)$config['user_quota_gb'] * 1073741824),
        'storeUsedBytes' => (int)($report['bytes'] ?? 0),
        'storageLimitBytes' => (int)round((float)$config['storage_limit_gb'] * 1073741824),
        'diskFreeBytes' => (int)($report['diskFree'] ?? 0),
        'diskTotalBytes' => (int)($report['diskTotal'] ?? 0),
        'files' => (int)($report['files'] ?? 0),
        // storageReport() returns `folders` as a list of per-folder rows, so
        // this is count(), not a cast: (int) on a non-empty array is 1, which
        // would report "1 folder" for every store that has any at all.
        'folders' => count($report['folders'] ?? []),
        'trash' => $report['trash'] ?? ['bytes' => 0, 'files' => 0, 'entries' => 0],
        'versions' => $report['versions'] ?? ['bytes' => 0, 'files' => 0],
        'cached' => (bool)($report['cached'] ?? false),
        'measuredAt' => $report['measuredAt'] ?? null,
        'isAdmin' => $user !== null && ($user['role'] ?? '') === 'admin',
    ];
});
if ($path === '/api/trash' && $method === 'GET') api_try(function()use($fs, $config) {
    release_session_lock();
    return ['enabled' => (bool)$config['trash_enabled'], 'retentionDays' => (int)$config['trash_retention_days'],
        'entries' => $fs->trashList()];
});
if ($path === '/api/trash/restore' && $method === 'POST') api_try(function()use($fs) {
    $fs->writable();
    $b = Http::body();
    $restored = $fs->restore(Http::string($b, 'id', 1, 64));
    // The file is back on disk, and its bytes go back to whoever uploaded
    // them. They used to come back attributed to nobody, so upload, trash,
    // restore stepped round any quota. The sweep leaves the rest consistent.
    ledger()->reattribute($restored['attribution'], $restored['originalPath'], $restored['path']);
    ledger()->sweep($fs);
    favorites()->reinstate($restored['favorites'], $restored['originalPath'], $restored['path']);
    media()->reinstate($restored['media'], $restored['originalPath'], $restored['path']);
    // A restored photo gets its thumbnail back straight away; a restored
    // folder's are made as they are looked at, or by the next scan.
    if (is_file($fs->root().$restored['path']))thumbs()->afterReply([$fs->root().$restored['path']]);
    AuditLog::write(db(), 'file.restore', 'success', ['path' => $restored['path']]);
    return ['success' => true, 'path' => $restored['path'],
        'message' => $restored['renamed']
            ? 'Restored as "'.basename($restored['path']).'" because the original name was taken'
            : 'Restored to '.$restored['path']];
});
if ($path === '/api/trash/purge' && $method === 'POST') api_try(function()use($fs, $config) {
    $fs->writable();
    $b = Http::body();
    $all = !empty($b['all']);
    $id = $all ? null : Http::string($b, 'id', 1, 64);
    // Emptying a large trash, when the client offers that, takes the entries
    // out of the trash at once and leaves the deleting to a worker.
    $entries = null;
    $pick = static function () use (&$entries, $fs, $all, $id): array {
        return $entries ??= array_values(array_filter($fs->trashList(), static fn(array $m): bool => $all || $m['id'] === $id));
    };
    if (queue_wanted($b, $config, static fn(int $maxFiles): bool => array_sum(array_column($pick(), 'files')) > $maxFiles) && $pick()) {
        $picked = $pick();
        $job = queue_purge_or_null(array_map(static fn(array $m): string => $fs->trashRoot().'/'.$m['id'], $picked),
            $all ? 'Empty the trash' : 'Delete "'.$picked[0]['name'].'" for good', (int)array_sum(array_column($picked, 'files')), $config);
        if ($job !== null) {
            AuditLog::write(db(), 'file.purge', 'success', ['entries' => count($picked), 'all' => $all, 'job' => $job['id']]);
            Http::json(['success' => true, 'queued' => true, 'purged' => count($picked), 'job' => $job,
                'message' => 'Deleting '.(count($picked) === 1 ? '1 item' : count($picked).' items').' in the background'], 202);
        }
    }
    $n = $fs->trashPurge($id);
    AuditLog::write(db(), 'file.purge', 'success', ['entries' => $n, 'all' => $all]);
    return ['success' => true, 'purged' => $n,
        'message' => $n === 1?'Permanently deleted 1 item':'Permanently deleted '.$n.' items'];
});
if ($path === '/api/files/rename' && $method === 'POST') api_try(function()use($fs, $config) {
    $fs->writable(); $b = Http::body(); $a = $fs->existing((string)($b['oldPath']??'')); $z = $fs->destination((string)($b['newPath']??'')); if (!file_exists($a))throw new RuntimeException('Source not found', 404);
    /*
     * A rename never destroys what is already there.
     *
     * ALLOW_OVERWRITE defaults to true, so this used to hand the path
     * straight to rename() and silently delete the occupant -- no prompt, no
     * trash, no audit entry -- and because the destination is any path, that
     * included renaming across folders. The move/copy route takes the
     * opposite decision under the very same flag, picking a free name, so the
     * two disagreed about the same situation. This follows move/copy.
     */
    // The file's own name is not a collision: renaming to the current name,
    // or changing only its case on case-insensitive storage, finds the source
    // itself "already there" -- which picked "name (2)" instead.
    if (file_exists($z) && !$fs->isSameFile($a, $z)) {
        if (!$config['allow_overwrite'])throw new RuntimeException('Destination already exists', 409);
        $z = $fs->freeName($z);
    }
    $from = $fs->relative($a);
    if (!rename($a, $z))throw new RuntimeException('Rename failed', 500);
    $to = $fs->relative($z);
    ledger()->relocate($from, $to);
    // A shared file keeps its link when it is renamed, a starred one its star,
    // and a photo its thumbnail.
    shares_relocate($from, $to);
    favorites()->relocate($from, $to);
    thumbs()->moved($from, $to);
    media()->moved($from, $to);
    return ['success' => true, 'path' => $to, 'name' => basename($z),
        'message' => basename($z) === basename((string)($b['newPath']??''))
            ? 'Renamed successfully'
            : 'Renamed to "'.basename($z).'" because that name was taken'];
});
/**
* Resumable upload protocol.
*
* init -> repeated raw chunk PUTs -> complete. The browser can query status at
* any point and continue from the server-confirmed byte offset. This avoids
* PHP's normal multipart/post_max_size limit because each request contains only
* one small chunk.
*/
if ($path === '/api/uploads/init' && $method === 'POST') api_try(function()use($config, $fs) {
    $b = Http::body();
    $size = (int)($b['size']??-1);
    // Checked before anything is staged, so a doomed upload does not first
    // consume the disk it is about to be refused for.
    if ($size > 0)assert_upload_fits($fs, $config, $size);
    return uploads()->init(
        (string)($b['targetPath']??'/'), (string)($b['name']??''), $size,
        (string)($b['uploadId']??''), (string)($b['conflict']??$config['upload_conflict'])
    );
});
if ($path === '/api/uploads/status' && $method === 'GET') api_try(function() {
    release_session_lock();
    return uploads()->status((string)($_GET['id']??''));
});
if ($path === '/api/uploads/chunk' && $method === 'PUT') api_try(function() {
    // The one upload route that still held the session lock. Nothing below
    // writes to $_SESSION, and a chunk holds this for as long as the transfer
    // and the disk write take -- so every other request the browser made during
    // an upload, thumbnails and status polls included, queued behind it.
    release_session_lock();

    $id = (string)($_GET['id']??''); $offset = (int)($_SERVER['HTTP_X_UPLOAD_OFFSET']??-1);
    return uploads()->append($id, $offset, 'php://input');
});
if ($path === '/api/uploads/complete' && $method === 'POST') api_try(function()use($fs, $config) {
    $b = Http::body();
    $id = (string)($b['id']??'');
    // Checked again where the file lands. init only saw what was stored when
    // it began, and bytes still being staged count against nobody, so several
    // uploads started together each passed the quota and all of them landed.
    // The browser sends files one at a time, so for it this changes nothing.
    $staged = (int)(uploads()->status($id)['size'] ?? 0);
    if ($staged > 0)assert_upload_fits($fs, $config, $staged);
    $done = uploads()->complete($id);

    // Attribute the finished file to whoever uploaded it, so a per-account
    // quota has something to count. Best-effort, like the audit log.
    $full = $fs->root().$done['path'];
    ledger()->record((string)$done['path'], (string)$done['name'],
        is_file($full)?(int)(filesize($full)?:0):0, is_file($full)?mime_type($full):null,
        Auth::user()['id'] ?? null);
    // Its thumbnail, made once the reply has gone. Whatever happens to that,
    // the upload has already succeeded: see ThumbnailService::afterReply().
    thumbs()->afterReply([$full]);
    // Catalogued under the name it was sent with, which the store may have
    // changed ("beach.jpg" saved as "beach (1).jpg").
    media()->added((string)$done['path'], isset($done['originalName']) ? (string)$done['originalName'] : null);
    return $done;
});
if ($path === '/api/uploads/cancel' && $method === 'DELETE') api_try(function() {
    $b = Http::body(); return uploads()->cancel((string)($b['id']??''));
});
if ($path === '/api/uploads/cleanup' && $method === 'POST') api_try(fn() => ['success' => true, 'removed' => uploads()->cleanupAbandoned()]);

/**
* Upload one or more files into the requested storage directory, in a single
* multipart request.
*
* The browser does not use this route -- the file manager uploads through the
* resumable chunk protocol above, which is not bound by post_max_size. It is
* kept for API clients and scripted uploads of small files.
*
* Browser-side validation improves feedback, but all limits are repeated here
* because request data is untrusted. PHP upload error codes are translated into
* useful API messages so the upload dialog can explain failures to the user.
*/
if ($path === '/api/files/upload' && $method === 'POST') api_try(function()use($fs, $config) {
    $fs->writable();
    // existing() already 404s on a path that is not there, so reaching this
    // check means the path resolved to a file. Reporting that as "unable to
    // create the upload directory", with a 500, blamed the server for what is
    // a bad request.
    $target = $fs->existing((string)($_POST['targetPath']??'/'));
    if (!is_dir($target)) throw new RuntimeException('The upload target is not a directory', 400);

    $names = $_FILES['files']['name']??[];
    $tmp = $_FILES['files']['tmp_name']??[];
    $errs = $_FILES['files']['error']??[];
    $sizes = $_FILES['files']['size']??[];
    if (!is_array($names)) {
        $names = [$names]; $tmp = [$tmp]; $errs = [$errs]; $sizes = [$sizes];
    }
    if (!$names) throw new RuntimeException('No files were selected', 400);

    $appMax = (int)$config['max_upload_files'];
    if ($appMax > 0 && count($names) > $appMax) throw new RuntimeException('Maximum '.$appMax.' files can be uploaded at once', 400);

    /*
     * PHP's own ceiling, which is the one that actually binds here.
     *
     * max_file_uploads defaults to 20, and a request carrying more is truncated
     * without telling anyone -- $_FILES simply arrives short. What reaches this
     * line is already truncated, so a count that has reached the ceiling cannot
     * be told apart from one that was cut down to it, and the alternative to
     * refusing is answering "20 file(s) uploaded successfully" to a client that
     * sent thirty. The false positive at exactly max_file_uploads is the safe
     * direction, and the message says what to do about it.
     *
     * This bound used to be invisible because the application cap happened to
     * equal it. It no longer does.
     */
    $phpMax = max(1, (int)ini_get('max_file_uploads'));
    if (count($names) >= $phpMax) throw new RuntimeException('This request may exceed the server max_file_uploads limit of '.$phpMax.
        '. Send fewer files per request, raise max_file_uploads, or use the resumable upload API.', 400);

    $maxBytes = max(1, (int)$config['max_upload_mb'])*1024*1024;
    $saved = [];
    $uploadError = function(int $code, string $name): string {
        return match($code) {
            UPLOAD_ERR_INI_SIZE => 'The server rejected '.$name.' because it exceeds upload_max_filesize.',
            UPLOAD_ERR_FORM_SIZE => 'The file '.$name.' exceeds the form upload limit.',
            UPLOAD_ERR_PARTIAL => 'The upload of '.$name.' was interrupted before it completed.',
            UPLOAD_ERR_NO_FILE => 'No file data was received for '.$name.'.',
            UPLOAD_ERR_NO_TMP_DIR => 'The server upload temporary directory is missing.',
            UPLOAD_ERR_CANT_WRITE => 'The server could not write '.$name.' to temporary storage.',
            UPLOAD_ERR_EXTENSION => 'A PHP extension stopped the upload of '.$name.'.',
            default => 'Upload failed for '.$name.'.'
            };
        };

        /*
         * The resumable API's conflict rule, and its default of keeping both.
         * This route used to move the upload straight over whatever held the
         * name -- no version, no trash -- whenever ALLOW_OVERWRITE was on,
         * which is its default; and it neither checked a quota nor recorded
         * who uploaded the file, so it was a way round both.
         */
        $conflict = in_array($_POST['conflict'] ?? '', ['rename', 'overwrite', 'reject'], true) ? (string)$_POST['conflict'] : 'rename';
        foreach ($names as $i => $name) {
            $safe = $fs->safeName((string)$name);
            $error = (int)($errs[$i]??UPLOAD_ERR_NO_FILE);
            if ($error !== UPLOAD_ERR_OK) throw new RuntimeException($uploadError($error, $safe), 400);
            if ((int)($sizes[$i]??0) > $maxBytes) throw new RuntimeException($safe.' exceeds the '.$config['max_upload_mb'].' MB per-file limit', 413);
            if (!is_uploaded_file((string)($tmp[$i]??''))) throw new RuntimeException('Invalid upload data received for '.$safe, 400);
            $size = (int)($sizes[$i]??0);
            assert_upload_fits($fs, $config, $size);
            $dest = $fs->childPath($target, $safe);
            if (file_exists($dest)) {
                if ($conflict === 'reject' || ($conflict === 'overwrite' && (!$config['allow_overwrite'] || is_dir($dest)))) {
                    throw new RuntimeException('File already exists: '.$safe, 409);
                }
                if ($conflict === 'rename') $dest = $fs->freeName($dest);
            }
            if (!move_uploaded_file((string)$tmp[$i], $dest)) throw new RuntimeException('Unable to save '.$safe, 500);
            ledger()->record($fs->relative($dest), basename($dest), $size, null, Auth::user()['id'] ?? null);
            // Its thumbnail once the reply has gone -- asked for file by file,
            // so the ones saved before a later file is refused still get theirs.
            thumbs()->afterReply([$dest]);
            media()->added($fs->relative($dest), $safe);
            $saved[] = basename($dest);
        }
        return ['success' => true,
            'message' => count($saved).' file(s) uploaded successfully',
            'files' => $saved];
    });
    if ($path === '/api/files/download-zip' && $method === 'POST') api_try(function()use($fs) {
        release_session_lock();
        if (!class_exists('ZipArchive'))throw new RuntimeException('PHP zip extension is required', 500);

        $b = Http::body(262144);
        $files = $b['files']??[];
        if (!is_array($files)||!array_is_list($files)||!$files)throw new RuntimeException('No files specified', 400);
        if (count($files) > 500)Http::error(422, 'VALIDATION_FAILED', 'A maximum of 500 files can be downloaded at once');
        foreach ($files as $item)if (!is_string($item) || strlen($item) > 4096)Http::error(422, 'VALIDATION_FAILED', 'Invalid file path in selection');

        $tmp = tempnam(sys_get_temp_dir(), 'cfhzip');
        if ($tmp === false)throw new RuntimeException('Unable to create a temporary archive', 500);
        /*
         * Registered before anything can fail, because the archive has to be
         * removed on paths this function never returns from.
         *
         * With the default ignore_user_abort=0, cancelling the download kills
         * the script inside readfile() below, so the unlink after it never
         * ran. Nothing else cleans sys_get_temp_dir(), so a few cancelled
         * multi-gigabyte downloads filled the disk -- which then breaks
         * session writes and uploads rather than just downloads.
         */
        register_shutdown_function(static function() use ($tmp): void { @unlink($tmp); });

        $zip = new ZipArchive();
        // tempnam() has already created the file, so OVERWRITE is required.
        // The result used to go unchecked: a failed open made every later
        // addFile() a no-op and shipped an empty archive as if it had worked.
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp);
            throw new RuntimeException('Unable to create the archive', 500);
        }

        /*
         * Selections are addressed by full path but enter the archive under
         * their basename, so picking report.pdf from two different folders
         * produced one entry and silently dropped a file. Top-level names are
         * therefore made unique; everything below a unique root is already
         * unique because a directory cannot hold two entries of one name.
         */
        $roots = [];
        $uniqueRoot = function(string $name)use(&$roots): string {
            $key = strtolower($name);
            if (!isset($roots[$key])) {
                $roots[$key] = true;
                return $name;
            }
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $stem = pathinfo($name, PATHINFO_FILENAME);
            for ($i = 2; $i < 10000; $i++) {
                $candidate = $stem.' ('.$i.')'.($ext !== ''?'.'.$ext:'');
                if (!isset($roots[strtolower($candidate)])) {
                    $roots[strtolower($candidate)] = true;
                    return $candidate;
                }
            }
            throw new RuntimeException('Unable to name the archive entries uniquely', 500);
        };

        $add = function(string $full, string $prefix)use(&$add, $zip, $fs): void {
            if (is_dir($full)) {
                // childPaths() applies the listing's rules: symlinks skipped,
                // and CloudHub's own .trash and .uploads left out. Walked with
                // a bare scandir(), a ZIP of "/" handed any signed-in account
                // every deleted file, the trash's per-account bookkeeping and
                // other people's unfinished uploads, which no other route
                // reaches.
                $entries = $fs->childPaths($full);
                // An empty directory has no files to imply it, so without this
                // it disappeared from the archive entirely.
                if (!$entries) {
                    $zip->addEmptyDir(ltrim($prefix, '/'));
                    return;
                }
                foreach ($entries as $child)$add($child, $prefix.'/'.basename($child));
                return;
            }
            if (!is_file($full))return;
            $entry = ltrim($prefix, '/');
            $zip->addFile($full, $entry);
            // Photos, video, audio and archives are compressed already, and
            // deflating them again gains nothing while costing most of the
            // time the archive takes: 100 MB of video took 2.2-3.0 s deflated
            // against 0.1-0.9 s stored, for the same size.
            if (in_array(strtolower(pathinfo($full, PATHINFO_EXTENSION)), ZIP_STORED_EXTENSIONS, true)
                && method_exists($zip, 'setCompressionName')) {
                $zip->setCompressionName($entry, ZipArchive::CM_STORE);
            }
        };

        // Building a large archive can outlast max_execution_time, as streaming
        // one can; serve_file_range() lifts it for the same reason.
        @set_time_limit(0);
        try {
            foreach ($files as $p) {
                $f = $fs->existing((string)$p);
                if (file_exists($f))$add($f, $uniqueRoot(basename($f)));
            }
            if ($zip->numFiles === 0) throw new RuntimeException('None of the selected items could be read', 404);
            if (!$zip->close())throw new RuntimeException('Unable to finalise the archive', 500);
        } catch (Throwable $e) {
            // A rejected path must not leave the staging archive on disk.
            @$zip->close();
            @unlink($tmp);
            throw $e;
        }

        clearstatcache(true, $tmp);
        $zipSize = @filesize($tmp);
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="download.zip"');
        if ($zipSize !== false)header('Content-Length: '.$zipSize);
        readfile($tmp);
        unlink($tmp);
        exit;
    });

    if ($path === '/api/shares/create' && $method === 'POST') api_try(function()use($fs, $config, $basePath) {
        $b = Http::body(16384);
        $f = $fs->existing(Http::string($b, 'filePath', 1, 4096));
        if (!is_file($f))throw new RuntimeException('File not found', 404);
        // The canonical path, not the caller's spelling of it: "/docs/a.pdf"
        // and "/docs//a.pdf" are one file, and storing them as two different
        // file_path values made the reuse lookup below miss and issue a
        // second live token for the same file.
        $rel = $fs->relative($f);

        $hours = Http::optionalInt($b, 'expiresInHours', 0, 8760, (int)$config['share_expiry_hours']);
        $pdo = db();

        /*
         * Reuse a live link for the same file so repeated shares stay stable,
         * unless the caller asked for a different lifetime.
         *
         * The lifetime is part of the match. Without it the comment above was
         * simply not implemented: $hours never reached the query, so asking
         * for a one-hour link on a file that already had a permanent one
         * returned the permanent token and reported expiresAt: null. The
         * reverse was worse -- a file first shared for an hour could never be
         * re-shared for longer, so the caller handed out a link that was
         * already dead.
         *
         * A minute of tolerance absorbs the delay between the original
         * INSERT and this request; anything further apart is a different
         * lifetime and earns a new token.
         */
        $wantPermanent = $hours <= 0;
        $s = $pdo->prepare($wantPermanent
            ? 'SELECT token,file_path,expires_at FROM share_links WHERE file_path=? AND expires_at IS NULL'
            : 'SELECT token,file_path,expires_at FROM share_links WHERE file_path=? AND expires_at IS NOT NULL'
                .' AND expires_at>UTC_TIMESTAMP() AND ABS(TIMESTAMPDIFF(SECOND, expires_at, ?))<=60');
        $s->execute($wantPermanent ? [$rel] : [$rel, gmdate('Y-m-d H:i:s', time()+$hours*3600)]);
        // file_path compares ignoring case and accents, so "/cafe.jpg" found
        // the live link of "/café.jpg" and handed it out as this file's. Only
        // a byte-for-byte match is this file's link; see ShareLinkRepository.
        $r = null;
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) ?: [] as $candidate) {
            if ((string)$candidate['file_path'] === $rel) { $r = $candidate; break; }
        }

        if (!$r) {
            $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $exp = $hours > 0?gmdate('Y-m-d H:i:s', time()+$hours*3600):null;
            $s = $pdo->prepare('INSERT INTO share_links(token,file_path,expires_at) VALUES(?,?,?)');
            $s->execute([$token, $rel, $exp]);
            $r = ['token' => $token, 'expires_at' => $exp];
            AuditLog::write($pdo, 'share.create', 'success', ['path' => $rel, 'expiresInHours' => $hours]);
        }

        return ['token' => $r['token'],
            'url' => share_url($config, $basePath, (string)$r['token'], $rel),
            'name' => basename($f),
            'kind' => share_media_kind($f),
            'expiresAt' => $r['expires_at']?gmdate('c', strtotime((string)$r['expires_at'])):null];
    });
    if ($path === '/api/shares/list' && $method === 'GET') api_try(function()use($config, $basePath, $fs) {
        release_session_lock();
        Authorization::requireAdmin();
        $pdo = db();
        $pdo->exec('DELETE FROM share_links WHERE expires_at IS NOT NULL AND expires_at<UTC_TIMESTAMP()');
        $rows = $pdo->query('SELECT token,file_path,created_at,expires_at FROM share_links ORDER BY created_at DESC')->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn($x) => [
            'token' => $x['token'],
            'filePath' => $x['file_path'],
            'name' => basename((string)$x['file_path']),
            'url' => share_url($config, $basePath, (string)$x['token'], (string)$x['file_path']),
            'createdAt' => gmdate('c', strtotime((string)$x['created_at'])),
            'expiresAt' => $x['expires_at']?gmdate('c', strtotime((string)$x['expires_at'])):null,
        ], $rows);
    });
    if ($path === '/api/shares/revoke' && $method === 'DELETE') api_try(function() {
        $b = Http::body(8192);
        $token = Http::string($b, 'token', 20, 128);
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $token))Http::error(422, 'VALIDATION_FAILED', 'token has an invalid format');
        $s = db()->prepare('DELETE FROM share_links WHERE token=?');
        $s->execute([$token]);
        if (!$s->rowCount())throw new RuntimeException('Token not found', 404);
        AuditLog::write(db(), 'share.revoke', 'success', ['token' => substr($token, 0, 8).'...']);
        return ['success' => true, 'message' => 'Share link revoked'];
    });

    /**
     * Public share endpoints. These are deliberately outside the authenticated
     * API guard: possession of the 256-bit token is the credential, so a
     * recipient never needs an account.
     *
     *   /share/{token}           human-readable viewer page
     *   /share/{token}/raw       the bytes, inline and range-capable
     *   /share/{token}/download  the bytes, as an attachment
     */
    // The extension sits outside the capture group, so $m[1] is the bare token
    // and share_resolve() is handed exactly what it always was. Nothing below
    // reads the suffix: what is served is decided from the stored file, because
    // a URL that could steer its own Content-Type is the thing this route
    // exists to prevent.
    if (preg_match('#^/share/([A-Za-z0-9_-]{20,128})(?:\.[A-Za-z0-9]{1,10})?(?:/(raw|download)(?:\.[A-Za-z0-9]{1,10})?)?$#', $path, $m) && ($method === 'GET' || $method === 'HEAD')) api_try(function()use($m, $fs, $config, $basePath, $assetBase, $method) {
        [$share, $file] = share_resolve($fs, $m[1]);
        $variant = $m[2]??'';
        $kind = share_media_kind($file);

        // Shared links point at private files: keep them out of search results.
        header('X-Robots-Tag: noindex, nofollow');

        if ($variant === '' && $kind !== 'other') {
            // Viewer page. Rendered from our own origin, so it gets the normal
            // application CSP rather than the sandbox applied to the bytes.
            // All three are absolute and share one origin: og:image and
            // og:video are required to be, chat clients being the whole point
            // of them, and a page reached through the origin public_origin()
            // reports can be served from it too.
            $pageUrl = share_url($config, $basePath, (string)$share['token'], $file);
            $bytesUrl = public_origin($config).Http::encodePath($basePath).'/share/'.$share['token'];
            $suffix = share_url_suffix($file);
            $shareFile = [
                'name' => basename($file),
                'kind' => $kind,
                'size' => filesize($file)?:0,
                'mime' => media_mime_type($file),
                'rawUrl' => $bytesUrl.'/raw'.$suffix,
                'downloadUrl' => $bytesUrl.'/download'.$suffix,
                'pageUrl' => $pageUrl,
                'expiresAt' => $share['expires_at']?gmdate('c', strtotime((string)$share['expires_at'])):null,
            ];
            header('Cache-Control: private,no-store');
            require dirname(__DIR__).'/views/pages/share.php';
            exit;
        }

        // Raw bytes. A sandbox CSP plus nosniff keeps anything script-capable
        // inert even when a browser is talked into rendering it, and the range
        // support is what lets a recipient seek within a shared video.
        $disposition = ($variant === 'raw' && $kind !== 'other')?'inline':'attachment';
        serve_file_range($file, media_mime_type($file), $disposition, $method, [
            'Cache-Control: private,max-age=300',
            "Content-Security-Policy: default-src 'none'; sandbox; img-src 'self' data:; media-src 'self'; style-src 'none'; script-src 'none'",
        ]);
    });

    if ($path === '/api/thumbnail' && $method === 'GET') api_try(function()use($fs) {
        // Nothing below writes to the session, and a gallery asks for dozens of
        // these at once, so let the other requests through immediately.
        release_session_lock();

        $f = $fs->existing((string)($_GET['path'] ?? ''));
        if (!is_file($f))throw new RuntimeException('File not found', 404);
        $thumbs = thumbs();

        // A current thumbnail is served the same way whatever produced it, so
        // a video whose frame a client has already contributed costs no more
        // than a photo -- two stats and a look at its header, which turns a
        // thumbnail a crash left empty or short into one made again.
        $cache = $thumbs->current($f, true);
        if ($cache !== null)send_thumbnail($cache);

        if (ThumbnailService::isVideo($f)) {
            // A frame contributed before thumbnails were kept in a mirror of
            // the store is brought across the first time it is asked for.
            if ($thumbs->adoptFrame($f) && ($cache = $thumbs->current($f, true)) !== null)send_thumbnail($cache);
            // Nothing has contributed a frame for this video yet. That is an
            // ordinary state, not a broken request: the file listing carries a
            // hasThumbnail flag so the client knows to decode one instead of
            // asking for it, and only reaches here if the cache entry vanished
            // in between.
            throw new RuntimeException('No thumbnail has been generated for this video yet', 404);
        }

        // Made, kept and sent -- or, for the one name the mirror cannot hold,
        // made and sent. ensure() measures the header before it decodes, and
        // answers a file it already knows is unreadable without reading it.
        // The background thumbnail job and the scan make theirs the same way,
        // so this finds them already made.
        if (ThumbnailService::isImage($f) && !$thumbs->canKeep($f))send_thumbnail_bytes($thumbs->renderUncached($f));
        try {
            $kept = $thumbs->ensure($f, true)['path'];
        } catch (RuntimeException $e) {
            // Made but not kept: a full disk, or storage that will not take a
            // file's time -- which is how a kept thumbnail is matched to its
            // photo, and which Android shared storage has been known to refuse.
            // The gallery is answered all the same, with one made afresh, where
            // the old flat cache answered 500; /api/system/storage says which.
            if ($e->getCode() !== ThumbnailService::CANNOT_KEEP)throw $e;
            error_log('['.Http::requestId().'] [thumbnails] '.$fs->relative($f).' was not kept: '.$e->getMessage());
            send_thumbnail_bytes($thumbs->renderUncached($f));
        }
        send_thumbnail($kept);
    });

    /**
     * Store a video thumbnail decoded by the browser.
     *
     * The server has no video decoder, so a frame can only come from a client.
     * Without somewhere to keep it, every visitor re-fetched and re-decoded the
     * video on every single page load; caching it makes that a one-off.
     *
     * The payload is a derived image for a file the caller can already watch,
     * so any signed-in user may contribute one, but it is validated as a real
     * image of sane size before it is written.
     */
    if ($path === '/api/thumbnail/video' && $method === 'POST') api_try(function()use($fs) {
        release_session_lock();
        $b = Http::body(512 * 1024);
        $rel = Http::string($b, 'path', 1, 4096);

        $f = $fs->existing($rel);
        if (!is_file($f))throw new RuntimeException('File not found', 404);
        if (!ThumbnailService::isVideo($f)) {
            throw new RuntimeException('Only video files take a browser-generated thumbnail', 400);
        }
        if (thumbs()->current($f, true) !== null)return ['success' => true, 'stored' => false];

        $image = Http::string($b, 'image', 32, 400000);
        if (preg_match('#^data:image/(webp|jpeg|png);base64,#i', $image, $m)) {
            $image = substr($image, strlen($m[0]));
        }
        $raw = base64_decode(strtr($image, '-_', '+/'), true);
        if ($raw === false || strlen($raw) < 32 || strlen($raw) > 262144) {
            throw new RuntimeException('The thumbnail image is missing or too large', 422);
        }

        $info = @getimagesizefromstring($raw);
        if (!$info || !in_array($info[2], [IMAGETYPE_WEBP, IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            throw new RuntimeException('The thumbnail must be a WebP, JPEG or PNG image', 422);
        }
        if ($info[0] < 1 || $info[1] < 1 || $info[0] > 1280 || $info[1] > 1280) {
            throw new RuntimeException('The thumbnail dimensions are out of range', 422);
        }

        // Cached thumbnails are always served as image/webp, so anything else
        // is re-encoded rather than stored under a mime type it is not. The
        // browser sends WebP when it can and falls back to JPEG when it cannot.
        if ($info[2] !== IMAGETYPE_WEBP) {
            if (!extension_loaded('gd') || !function_exists('imagewebp')) {
                throw new RuntimeException('A WebP thumbnail is required on this server', 415);
            }
            $decoded = @imagecreatefromstring($raw);
            if ($decoded === false)throw new RuntimeException('The thumbnail image could not be read', 422);
            ob_start();
            $encoded = @imagewebp($decoded, null, 75);
            $raw = (string)ob_get_clean();
            imagedestroy($decoded);
            if (!$encoded || $raw === '')throw new RuntimeException('Unable to convert the thumbnail', 500);
        }

        // Written through a temporary file and renamed into place, stamped
        // with the video's own time: see ThumbnailService::put().
        if (!thumbs()->storeFrame($f, $raw)) {
            throw new RuntimeException('Unable to store the video thumbnail', 500);
        }

        return ['success' => true, 'stored' => true];
    });

    /**
     * Account management.
     *
     * The roles in Authorization have always been enforced, but nothing could
     * create an account with one: tools/create-admin.php only ever made
     * administrators, so viewer and editor were unreachable in practice.
     *
     * Every route here is administrator-only. The guard above has already
     * verified CSRF for the mutating methods.
     */
    if ($path === '/api/users/me/password' && $method === 'POST') api_try(function() {
        Authorization::requireRead();
        $b = Http::body(16384);
        $current = Http::string($b, 'currentPassword', 1, 4096);
        $next = Http::string($b, 'newPassword', USER_PASSWORD_MIN_LENGTH, 4096);

        $id = (int)($_SESSION['user_id'] ?? 0);
        $users = new UserRepository(db());
        // Knowing the current password is what stops a borrowed session from
        // taking the account over.
        if ($id <= 0 || !$users->verifyPassword($id, $current)) {
            AuditLog::write(db(), 'user.password', 'failure');
            throw new RuntimeException('The current password is incorrect', 403);
        }

        $users->update($id, ['password' => $next]);
        AuditLog::write(db(), 'user.password', 'success');
        return ['success' => true, 'message' => 'Password changed'];
    });

    /*
     * The caller's own two-step verification: what it is set to, and changes
     * to it. Each change is start (current password, and for 'email' the new
     * address) -> confirm (the emailed code, or for the current address a
     * recovery code), with resend and cancel in between. The guard above has
     * verified CSRF for the POSTs; see TwoFactor for what each change asks.
     */
    if ($path === '/api/users/me/two-factor' && $method === 'GET') two_factor_try(function() {
        Authorization::requireRead();
        return two_factor()->overview((int)Auth::user()['id']);
    });
    if (str_starts_with($path, '/api/users/me/two-factor/') && $method === 'POST') two_factor_try(function() use ($path) {
        Authorization::requireRead();
        $user = Auth::user();
        $id = (int)$user['id'];
        if ($path === '/api/users/me/two-factor/start') {
            $b = Http::body(16384);
            $action = Http::string($b, 'action', 1, 20);
            $password = Http::string($b, 'currentPassword', 1, 4096);
            $email = array_key_exists('email', $b) ? Http::string($b, 'email', 1, 254) : null;
            $how = array_key_exists('method', $b) ? Http::string($b, 'method', 1, 20) : 'email';
            return two_factor()->startChange($id, (string)$user['username'], $action, $password, $email, $how);
        }
        if ($path === '/api/users/me/two-factor/resend') return two_factor()->resendChange($id);
        if ($path === '/api/users/me/two-factor/cancel') { two_factor()->cancelChange(); return ['success' => true]; }
        if ($path !== '/api/users/me/two-factor/confirm') throw new RuntimeException('API endpoint not found', 404);
        $b = Http::body(4096);
        $code = array_key_exists('code', $b) ? Http::string($b, 'code', 1, 32) : null;
        $recovery = array_key_exists('recoveryCode', $b) ? Http::string($b, 'recoveryCode', 1, 64) : null;
        if (($code === null) === ($recovery === null)) Http::error(422, 'VALIDATION_FAILED', 'Send either code or recoveryCode');
        return two_factor()->confirmChange($id, $code, $recovery);
    });

    if ($path === '/api/users' && $method === 'GET') api_try(function() {
        Authorization::requireAdmin();
        release_session_lock();
        // Whether each account has two-step verification on, so an
        // administrator can tell who a reset would apply to. Never the address.
        $twoFactor = (new TwoFactorAccounts(db()))->enabledUserIds();
        return array_map(static fn(array $u): array => $u + ['twoFactorEnabled' => isset($twoFactor[$u['id']])],
            (new UserRepository(db()))->all());
    });

    /*
     * An administrator turns two-step verification off for someone who has
     * lost access to both their mailbox and their recovery codes. It asks for
     * the administrator's own password, is audited, and emails the owner's
     * address. Not for one's own account: that goes through Security, which
     * asks for the emailed code -- otherwise this would be a way round it.
     */
    if (preg_match('#^/api/users/(\d+)/two-factor$#', $path, $m) && $method === 'DELETE') two_factor_try(function() use ($m) {
        Authorization::requireAdmin();
        $id = (int)$m[1];
        $self = Auth::user();
        if ($id === (int)$self['id']) throw new RuntimeException('Turn off your own two-step verification from Security, which asks for the code from your email', 409);
        $target = (new UserRepository(db()))->get($id) ?? throw new RuntimeException('Account not found', 404);
        $b = Http::body(16384);
        $password = Http::string($b, 'currentPassword', 1, 4096);
        $reset = two_factor()->adminReset((int)$self['id'], (string)$self['username'], $password, $id);
        AuditLog::write(db(), 'two_factor.admin_reset', 'success', ['target' => $target['username'], 'emailHint' => $reset['emailHint']]);
        return ['success' => true, 'message' => 'Two-step verification is off for '.$target['username']];
    });

    if ($path === '/api/users' && $method === 'POST') api_try(function() {
        Authorization::requireAdmin();
        $b = Http::body(16384);
        $username = Http::string($b, 'username', 1, 100);
        if (!preg_match('/^[A-Za-z0-9._@-]+$/', $username)) {
            Http::error(422, 'VALIDATION_FAILED', 'A username may contain letters, digits and . _ @ - only');
        }
        $password = Http::string($b, 'password', USER_PASSWORD_MIN_LENGTH, 4096);
        $role = UserRepository::normaliseRole(Http::string($b, 'role', 1, 20));

        $created = (new UserRepository(db()))->create($username, $password, $role);
        AuditLog::write(db(), 'user.create', 'success', ['username' => $username, 'role' => $role]);
        return $created;
    });

    if (preg_match('#^/api/users/(\d+)$#', $path, $m) && in_array($method, ['GET', 'PATCH', 'DELETE'], true)) api_try(function()use($m, $method) {
        Authorization::requireAdmin();

        $id = (int)$m[1];
        $self = (int)($_SESSION['user_id'] ?? 0);
        $users = new UserRepository(db());

        $target = $users->get($id);
        if ($target === null)throw new RuntimeException('Account not found', 404);

        if ($method === 'GET')return $target;

        if ($method === 'DELETE') {
            // An administrator who deletes themselves, or the last remaining
            // administrator, locks everyone out of the settings for good.
            if ($id === $self)throw new RuntimeException('You cannot delete your own account', 409);
            if ($target['role'] === Authorization::ADMIN && $users->activeAdminCount($id) === 0) {
                throw new RuntimeException('This is the last administrator; promote another account first', 409);
            }
            $users->delete($id);
            // Their favorites go with them. InnoDB can hand a deleted account's
            // id out again after a restart on older MySQL, and a new account
            // must not start life with someone else's stars.
            favorites()->forgetUser($id);
            AuditLog::write(db(), 'user.delete', 'success', ['username' => $target['username']]);
            return ['success' => true, 'message' => 'Account deleted'];
        }

        $b = Http::body(16384);
        $changes = [];
        if (array_key_exists('role', $b))$changes['role'] = UserRepository::normaliseRole(Http::string($b, 'role', 1, 20));
        if (array_key_exists('isActive', $b))$changes['isActive'] = (bool)$b['isActive'];
        if (array_key_exists('password', $b))$changes['password'] = Http::string($b, 'password', USER_PASSWORD_MIN_LENGTH, 4096);
        if (!$changes)throw new RuntimeException('No changes were supplied', 400);

        $losesAdmin = (array_key_exists('role', $changes) && $changes['role'] !== Authorization::ADMIN)
            || (array_key_exists('isActive', $changes) && $changes['isActive'] === false);

        if ($id === $self && $losesAdmin) {
            throw new RuntimeException('You cannot remove your own administrator access', 409);
        }
        if ($losesAdmin && $target['role'] === Authorization::ADMIN && $users->activeAdminCount($id) === 0) {
            throw new RuntimeException('This is the last administrator; promote another account first', 409);
        }

        $updated = $users->update($id, $changes);
        AuditLog::write(db(), 'user.update', 'success', [
            'username' => $target['username'],
            'role' => $updated['role'],
            'isActive' => $updated['isActive'],
            'passwordReset' => array_key_exists('password', $changes),
        ]);
        return $updated;
    });

    if ($path === '/api/security/events' && $method === 'GET') api_try(function() {
        release_session_lock();
        Authorization::requireAdmin();
        $limit = max(1, min(200, (int)($_GET['limit']??100)));
        $stmt = db()->prepare('SELECT id,user_id,username,event_type,outcome,ip_address,user_agent,request_id,context_json,created_at FROM security_events ORDER BY id DESC LIMIT '.$limit);
        $stmt->execute(); $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return array_map(function($r) {
            $r['context'] = $r['context_json']?json_decode($r['context_json'], true):null; unset($r['context_json']); return $r;
        }, $rows);
    });

    if (str_starts_with($path, '/api/servers')) api_try(function()use($path, $method) {
        $repo = new ServerRepository();
        // Configuration is for administrators; everyone else gets the names.
        if ($path === '/api/servers/active' && $method === 'GET')return array_map(Authorization::isAdmin() ? 'mask_server' : 'public_server', $repo->all(true));
        Authorization::requireAdmin();
        if ($path === '/api/servers' && $method === 'GET')return array_map('mask_server', $repo->all()); if ($path === '/api/servers' && $method === 'POST') {
            $b = server_input(Http::body(), false); return mask_server($repo->create(['name' => trim($b['name']), 'type' => $b['type'], 'config' => $b['config'], 'isActive' => (bool)($b['isActive']??true), 'isDefault' => (bool)($b['isDefault']??false)]));
        }if (preg_match('#^/api/servers/(\d+)(?:/(toggle|set-default))?$#', $path, $m)) {
            $id = (int)$m[1]; $s = $repo->get($id); if (!$s)throw new RuntimeException('Server not found', 404); if ($method === 'GET')return mask_server($s); if ($method === 'DELETE') {
                $repo->delete($id); return ['success' => true,
                    'message' => 'Server deleted'];
            }if ($method === 'PUT') {
                $b = server_input(Http::body(), true); if (isset($b['config']))foreach ($b['config'] as $k => $v)if ($v === '••••••••')$b['config'][$k] = $s['config'][$k]??$v; return mask_server($repo->update($id, $b));
            }if (($m[2]??'') === 'toggle' && $method === 'POST')return mask_server($repo->update($id, ['isActive'=>!$s['isActive']])); if (($m[2]??'') === 'set-default' && $method === 'POST') {
                $repo->setDefault($id); return ['success' => true,
                    'message' => $s['name'].' set as default'];
            }}throw new RuntimeException('Endpoint not implemented', 404);
    });

    if (str_starts_with($path, '/webdav')) {
        require dirname(__DIR__).'/src/Services/WebDav.php';
        // The same bookkeeping the API routes do, so a change made over
        // WebDAV does not leave the ledger, share links or audit trail behind.
        \CloudHub\Services\handle_webdav($fs, $config, $path, $method, [
            'attribution' => fn(string $rel): array => ledger()->rowsUnder($rel),
            'favorites' => fn(string $rel): array => favorites()->rowsUnder($rel),
            'media' => fn(string $rel): array => media()->rowsUnder($rel),
            'fits' => function(int $bytes) use ($fs, $config): void { assert_upload_fits($fs, $config, $bytes); },
            'stored' => function(string $rel, int $bytes) use ($fs): void {
                ledger()->record($rel, basename($rel), $bytes, null, Auth::user()['id'] ?? null);
                // A WebDAV client often writes a file empty and fills it a
                // moment later; afterReply() drops what the first write left.
                thumbs()->afterReply([$fs->root().$rel]);
                media()->added($rel);
                AuditLog::write(db(), 'file.webdav.put', 'success', ['path' => $rel, 'bytes' => $bytes]);
            },
            'removed' => function(string $rel): void {
                ledger()->forget($rel);
                shares_forget($rel);
                favorites()->forget($rel);
                thumbs()->removed($rel);
                media()->removed($rel);
                AuditLog::write(db(), 'file.webdav.delete', 'success', ['path' => $rel]);
            },
            'moved' => function(string $from, string $to): void {
                ledger()->relocate($from, $to);
                shares_relocate($from, $to);
                favorites()->relocate($from, $to);
                thumbs()->moved($from, $to);
                media()->moved($from, $to);
                AuditLog::write(db(), 'file.webdav.move', 'success', ['from' => $from, 'to' => $to]);
            },
        ]);
        exit;
    }
    if (str_starts_with($path, '/api/') && $method === 'OPTIONS') {
        http_response_code(204); header('Allow: GET, POST, PUT, PATCH, DELETE, OPTIONS'); exit;
    }
    if (str_starts_with($path, '/api/'))Http::error(404, 'NOT_FOUND', 'API endpoint not found');
    if (in_array($path, ['/', '/servers', '/browse', '/users', '/trash', '/storage', '/duplicates', '/tasks'], true)) {
        require dirname(__DIR__).'/views/pages/app.php'; exit;
    }
/**
* Handles media playback requests by validating the file,
* populating the $mediaFile payload, and rendering the app view.
*/
if ($path === '/play' && $method === 'GET') {
    Authorization::requireRead();

    $relPath = (string)($_GET['path'] ?? '');
    $mediaFile = null;

    if ($relPath !== '') {
        try {
            $f = $fs->existing($relPath);
            if (is_file($f)) {
                // media_mime_type(), not mime_type(): /api/files/stream decides
                // with the extension-first mapper that exists because libmagic
                // is unreliable here, and two functions answering one question
                // meant a video libmagic misread got "Media not available" from
                // this page while the stream route would have served it.
                $mime = media_mime_type($f);
                if (str_starts_with($mime, 'video/') || str_starts_with($mime, 'audio/')) {
                    $size = filesize($f);
                    // So a browser that cannot decode it can say which codec it
                    // is, rather than only that something is unsupported.
                    $codec = (new MediaProbe(dirname(__DIR__).'/storage/.cache'))->probe($f);
                    $mediaFile = [
                        'name' => basename($f),
                        'path' => $relPath,
                        'formatted_size' => method_exists($fs, 'formatSize') ? $fs->formatSize($size) : round($size / 1024 / 1024, 2) . ' MB',
                        'stream_url' => $frontController . '?route=%2Fapi%2Ffiles%2Fstream&path=' . urlencode($relPath),
                        'download_url' => $frontController . '?route=%2Fapi%2Ffiles%2Fdownload&path=' . urlencode($relPath),
                        'codec' => $codec['name'],
                        'codecWidelySupported' => $codec['widelySupported'],
                        'sprite_url' => ''
                    ];
                }
            }
        } catch (Throwable $e) {
            error_log('['.Http::requestId().'] Playback error: '.$e->getMessage());
        }
    }

    require dirname(__DIR__) . '/views/pages/play.php';
    exit;
}
    http_response_code(404); echo 'Not found';

