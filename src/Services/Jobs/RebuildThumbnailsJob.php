<?php
declare(strict_types=1);
namespace CloudHub\Services\Jobs;

use CloudHub\Services\ThumbnailService;
use RuntimeException;

/**
 * Throw away every thumbnail and make them all again from the photos -- the
 * Storage page's "Rebuild thumbnails", run to the end by a worker so it
 * finishes with the page closed.
 *
 * It drives the whole-store scan (ThumbnailScan) in rebuild mode, slice after
 * slice, rather than a walk of its own: the scan keeps its place on disk, so a
 * worker that stops part way carries on where it was, and the Android app and
 * tools/thumbnails.php, which drive the same scan, see the rebuild and help it
 * along instead of starting something else. Each thumbnail is replaced in one
 * rename, so galleries keep being served the old one until its new one is in
 * place.
 *
 * Kept to administrators: it decodes every photo in the store again, which an
 * ordinary scan or "Make thumbnails" never does for a photo that already has
 * a thumbnail. Cancelling it stops the rebuild, wherever it is being driven:
 * the scan carries on as an ordinary one, and what was remade stays remade.
 * A failed one is left under way, so Retry carries it on.
 */
final class RebuildThumbnailsJob extends BaseJobType
{
    /** How long a slice may go without reporting: one slice, one slow decode, and room. */
    private const SLICE_LEASE_SECONDS = 600;

    /** How long a cancelled rebuild waits for a slice running elsewhere to give the scan back. */
    private const STOP_WAIT_SECONDS = 15.0;

    public function name(): string { return 'thumbnails-rebuild'; }
    public function capability(array $payload): string { return 'admin'; }
    public function writesStore(array $payload): bool { return false; }
    public function exclusive(): bool { return true; }

    public function prepare(array $params, JobEnvironment $env, array $user): array
    {
        // Refused here rather than queued to fail: the page is told why at once.
        if (!extension_loaded('gd')) throw new RuntimeException(ThumbnailService::NO_GD, 503);
        $videos = $params['videos'] ?? false;
        if (!is_bool($videos)) throw new RuntimeException('videos must be true or false', 422);
        return [
            'label' => $videos ? 'Rebuild every thumbnail and video frame' : 'Rebuild every thumbnail',
            'target' => '/',
            'payload' => ['videos' => $videos],
        ];
    }

    public function run(JobContext $ctx): array
    {
        // Asked again: PHP may have been reconfigured since it was queued.
        if (!extension_loaded('gd')) throw new RuntimeException(ThumbnailService::NO_GD, 503);
        $scan = $ctx->env()->thumbnailScan();
        $videos = (bool)($ctx->payload()['videos'] ?? false);
        $slice = (float)\CloudHub\Services\ThumbnailScan::SLICE_SECONDS;

        // Which rebuild an earlier attempt was driving, by when it began: still
        // under way, it is carried on; done, this is done. Anything else -- a
        // first attempt, or a retry after it was cancelled and so stopped --
        // begins one, or joins the one already under way.
        $mine = (string)($ctx->state()['scan'] ?? '');
        $now = $scan->progress();
        $ours = $mine !== '' && $now['rebuild'] && $now['startedAt'] === $mine;
        if ($ours && $now['done']) return self::result($now);
        $begin = !$ours;

        $ctx->progress(0, 'Listing photos and videos');
        try {
            while (true) {
                $ctx->checkpoint(true);
                // A slice cannot report while it runs: it checks its clock
                // between photos, and one large photo's decode cannot pause.
                $ctx->extendLease(self::SLICE_LEASE_SECONDS);
                $p = $scan->run($slice, false, $begin, $videos);
                if ($p['busy']) {
                    // A slice of the Android app's, or of the command line's.
                    // It may be the rebuild's too; either way, wait our turn.
                    for ($i = 0; $i < 10; $i++) { usleep(200_000); $ctx->checkpoint(); }
                    continue;
                }
                if ($begin || $p['startedAt'] !== $mine) {
                    $begin = false;
                    $mine = (string)$p['startedAt'];
                    $ctx->saveState(['scan' => $mine]);
                }
                self::report($ctx, $p);
                if ($p['done']) return self::result($p);
            }
        } catch (JobCancelled $e) {
            // Its owner asked for the rebuild to stop, not only this task:
            // otherwise the app's next slice would carry it on regardless.
            if ($mine !== '' && $scan->stopRebuild(self::STOP_WAIT_SECONDS) === null) {
                error_log('[thumbnails] a cancelled rebuild could not be stopped: the scan stayed busy');
            }
            throw $e;
        }
    }

    private static function report(JobContext $ctx, array $p): void
    {
        if ($p['phase'] === 'walk') {
            $ctx->progress((int)$p['found'], 'Listing photos and videos');
            return;
        }
        $ctx->total((int)$p['found'], 'items');
        if ($p['phase'] === 'catalogue') {
            // Before make: each listed file's media catalogue row, then rows whose file has gone.
            $m = (array)($p['media'] ?? []);
            $done = array_sum(array_map('intval', array_intersect_key($m, array_flip(['added', 'updated', 'current', 'skipped', 'removed']))));
            $ctx->progress(min((int)$p['found'], $done), 'Cataloguing photos and videos');
            return;
        }
        $ctx->progress((int)$p['processed'], $p['phase'] === 'make' ? 'Remaking thumbnails' : 'Removing what no longer belongs');
    }

    private static function result(array $p): array
    {
        return [
            'found' => (int)$p['found'],
            'made' => (int)$p['generated'],
            'kept' => (int)$p['valid'] + (int)$p['adopted'],
            'failed' => (int)$p['failed'],
            'skipped' => (int)$p['skipped'],
            'removed' => (int)$p['removed'],
            'videos' => (bool)$p['videos'],
        ];
    }
}
