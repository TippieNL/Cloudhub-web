<?php
declare(strict_types=1);

/**
 * The media catalogue, from the command line.
 *
 *   php tools/media.php            describe every photo and video in the store now
 *   php tools/media.php --status   say how many are catalogued, doing nothing
 *
 * database/migrate.php does the same when it runs, and the background scan
 * (tools/thumbnails.php, or the Android app through POST /api/thumbnails/scan)
 * keeps the catalogue up to date a slice at a time. This does it all at once --
 * after copying files straight onto the disk, say. Safe to run as often as you
 * like: a file whose row is current costs a stat and a lookup.
 *
 * Run it as the user the web server runs as, as tools/worker.php is.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require dirname(__DIR__).'/config/bootstrap.php';

use CloudHub\Helpers\Db;
use CloudHub\Services\FileService;
use CloudHub\Services\Media\MediaLibrary;
use CloudHub\Services\ThumbnailService;

$args = array_slice($argv, 1);
$statusOnly = in_array('--status', $args, true);
foreach ($args as $arg) {
    if ($arg !== '--status') {
        fwrite(STDERR, "Unknown option: $arg\nUsage: php tools/media.php [--status]\n");
        exit(2);
    }
}

try {
    /** @var array $config from config/bootstrap.php */
    $fs = new FileService($config);
    $media = new MediaLibrary(Db::connection(), $fs, new ThumbnailService($fs, dirname(__DIR__).'/storage/.thumbnails'), dirname(__DIR__));
} catch (Throwable $e) {
    fwrite(STDERR, 'Cannot open the media catalogue: '.$e->getMessage().PHP_EOL);
    exit(1);
}
if (!$media->ready()) {
    fwrite(STDERR, "There is no media catalogue yet. Run php database/migrate.php first.\n");
    exit(1);
}

if ($statusOnly) {
    $t = $media->repository()->totals();
    fwrite(STDOUT, sprintf("%d photos (%s) and %d videos (%s) catalogued.\n",
        $t['image']['files'], CloudHub\Services\StorageQuota::humanBytes($t['image']['bytes']),
        $t['video']['files'], CloudHub\Services\StorageQuota::humanBytes($t['video']['bytes'])));
    exit(0);
}

$began = microtime(true);
$seen = 0;
$counts = $media->catalogueAll(static function () use (&$seen): void {
    if (++$seen % 500 === 0) fwrite(STDOUT, "  $seen checked\n");
});
fwrite(STDOUT, sprintf("Done in %.1f s: %d added, %d updated, %d already current, %d removed, %d skipped.\n",
    microtime(true) - $began, $counts['added'], $counts['updated'], $counts['current'], $counts['removed'], $counts['skipped']));
exit(0);
