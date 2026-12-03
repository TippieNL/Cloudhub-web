<?php
declare(strict_types=1);

/**
 * Make the thumbnails for everything already in the store, from the command line.
 *
 *   php tools/thumbnails.php                    carry on, or begin if the last scan is a day old
 *   php tools/thumbnails.php --restart          begin a new scan now
 *   php tools/thumbnails.php --rebuild          make every thumbnail again from its photo
 *   php tools/thumbnails.php --rebuild --videos and drop every video frame too
 *   php tools/thumbnails.php --stop             stop a rebuild under way; the scan finishes as an ordinary one
 *   php tools/thumbnails.php --status           say how far the last scan got, doing nothing
 *
 * The same scan the Android app runs in the background through POST
 * /api/thumbnails/scan, and the same lock: one at a time, whoever started it.
 * Here the slices are longer and run back to back, so a large store is done in
 * one sitting -- suitable for cron, too, since a scan that finished within the
 * day is not begun again.
 *
 * A rebuild replaces each thumbnail in one rename, so galleries are served
 * the old one until the new one is there. Stopped part way -- Ctrl+C -- it is
 * still under way, and the app's next slice or the next run of this carries it
 * on; --stop ends it.
 *
 * Run it as the user the web server runs as, as tools/worker.php is: the
 * thumbnails it writes are ones the web server later replaces and removes.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require dirname(__DIR__).'/config/bootstrap.php';

use CloudHub\Helpers\Db;
use CloudHub\Services\FileService;
use CloudHub\Services\Media\MediaLibrary;
use CloudHub\Services\ThumbnailScan;
use CloudHub\Services\ThumbnailService;

$usage = "Usage: php tools/thumbnails.php [--restart | --rebuild [--videos] | --stop | --status]\n";
$args = array_slice($argv, 1);
foreach ($args as $arg) {
    if (!in_array($arg, ['--restart', '--rebuild', '--videos', '--stop', '--status'], true)) {
        fwrite(STDERR, "Unknown option: $arg\n".$usage);
        exit(2);
    }
}
$restart = in_array('--restart', $args, true);
$rebuild = in_array('--rebuild', $args, true);
$videos = in_array('--videos', $args, true);
$stop = in_array('--stop', $args, true);
$statusOnly = in_array('--status', $args, true);
if (($videos && !$rebuild) || count(array_filter([$restart, $rebuild, $stop, $statusOnly])) > 1) {
    fwrite(STDERR, $usage);
    exit(2);
}

/** @var array $config from config/bootstrap.php */
$fs = new FileService($config);
// The media catalogue is kept by the same scan, as the API's is, and told of
// each thumbnail as it is kept. Without a database to reach, the scan makes
// thumbnails alone.
$media = null;
$thumbs = new ThumbnailService($fs, dirname(__DIR__).'/storage/.thumbnails',
    static function (string $file) use (&$media): void { $media?->thumbnailKept($file); });
try {
    $media = new MediaLibrary(Db::connection(), $fs, $thumbs, dirname(__DIR__));
} catch (\Throwable $e) {
    fwrite(STDERR, 'The database cannot be reached, so the media catalogue is not updated: '.$e->getMessage().PHP_EOL);
}
$scan = new ThumbnailScan($fs, $thumbs, dirname(__DIR__).'/storage/.cache', $media);

$line = function (array $p): string {
    $phase = $p['done'] ? 'done' : ($p['phase'] ?? 'not started');
    $kind = $p['rebuild'] ? ($p['videos'] ? ' (rebuild, video frames dropped)' : ' (rebuild)') : '';
    $m = $p['media'];
    return sprintf('%-9s %d found, %d checked: %d made, %d already there, %d frames kept, %d unreadable, %d skipped, %d removed%s'
        .' | catalogue: %d added, %d updated, %d current, %d removed',
        $phase, $p['found'], $p['processed'], $p['generated'], $p['valid'], $p['adopted'], $p['failed'], $p['skipped'], $p['removed'], $kind,
        $m['added'], $m['updated'], $m['current'], $m['removed']);
};

if ($statusOnly) {
    $p = $scan->progress();
    fwrite(STDOUT, ($p['started'] ? $line($p) : 'No thumbnail scan has run yet.').PHP_EOL);
    exit(0);
}

if ($stop) {
    $stopped = $scan->stopRebuild(90.0);
    fwrite($stopped === null ? STDERR : STDOUT, match ($stopped) {
        true => "Stopped the rebuild. The scan finishes as an ordinary one; what was remade stays.\n",
        false => "No rebuild is under way.\n",
        null => "The scan stayed busy; try again.\n",
    });
    exit($stopped === null ? 1 : 0);
}

if (!extension_loaded('gd')) {
    fwrite(STDERR, "The PHP GD extension is not loaded, so no image thumbnails can be made.\n");
    exit(1);
}

try {
    do {
        $p = $scan->run(30, $restart, $rebuild, $videos);
        if ($p['busy']) {
            fwrite(STDOUT, 'busy   another scan is running -- '.$line($p).PHP_EOL);
            sleep(5);
            continue;
        }
        // Begun, or joined: from here on it is carried on.
        $restart = $rebuild = false;
        fwrite(STDOUT, $line($p).PHP_EOL);
    } while (!$p['done']);
} catch (Throwable $e) {
    fwrite(STDERR, 'The thumbnail scan stopped: '.$e->getMessage().PHP_EOL);
    exit(1);
}
exit(0);
