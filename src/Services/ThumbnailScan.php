<?php
declare(strict_types=1);
namespace CloudHub\Services;

use CloudHub\Services\Media\MediaLibrary;
use CloudHub\Services\Media\Probe;
use RuntimeException;

/**
 * Thumbnails for everything already in the store, made in the background a
 * slice at a time.
 *
 * A gallery makes a thumbnail the first time it is asked for one, which is
 * fine for a photo uploaded today and slow for the ten thousand that were
 * there before thumbnails were kept: every folder is a cold cache the first
 * time it is opened. This works through the store ahead of anyone looking, in
 * four passes, each resumable from where the last slice stopped:
 *
 *  - walk: list every image and video, a folder at a time, into a file on
 *    disk -- so a store of a million photos costs a file of their names, not a
 *    million entries in memory;
 *  - catalogue: read that list and bring each file's row in the media
 *    catalogue up to date (MediaLibrary::refresh()) -- which is how photos and
 *    videos uploaded before the catalogue existed get their rows -- then drop
 *    the rows of files that have gone. Before make, so that a server whose
 *    storage cannot keep thumbnails (make stops at once, saying why) still
 *    gets its catalogue;
 *  - make: read that list from where it got to and give every image a current
 *    thumbnail, skipping those that have one and those known to be
 *    unreadable, and bring video frames over from the first layout;
 *  - sweep: walk the mirror and remove what no longer belongs to anything --
 *    thumbnails of files deleted outside CloudHub, stale ones, half-written
 *    leftovers -- and finally the first layout's folder.
 *
 * Paths are written down URL-encoded, one to a line: a file name may hold any
 * byte but "/" and NUL, which JSON cannot carry and a newline would split.
 *
 * A rebuild is the same four passes, except that make remakes every image's
 * thumbnail from its photo, current or not, and decodes again the photos
 * remembered as unreadable -- for when the thumbnails kept are not the ones
 * this code would make: made before a fix, or by a build whose output has
 * changed without the format being raised. Each is replaced in one rename,
 * so the galleries are served the old one until the new one is in its place,
 * rather than nothing; asked for, it also drops every video frame, which the
 * next browser or phone to show the video makes again. Once a rebuild is under
 * way it is what the scan is doing: carrying on, or beginning again, carries
 * the rebuild on rather than throwing away what it has done, until it is done
 * or stopped (see stopRebuild()).
 *
 * One scan at a time, whoever asks: a slice holds the scan (see hold()), and a
 * second caller is told the scan is busy and shown how far it has got.
 */
final class ThumbnailScan
{
    /** How long one request carries the scan on for. */
    public const SLICE_SECONDS = 8;

    /** How long a finished scan stands before another is begun without being asked for. */
    public const FRESH_SECONDS = 86400;

    /** A half-written thumbnail older than this belongs to a request that died. */
    private const STALE_TEMP_SECONDS = 3600;

    /**
     * How long a claim on the scan outlives the slice it was taken for. A
     * slice can run past its own deadline by one photo's decode or one large
     * folder's walk; a claim older than this belongs to a slice that died.
     */
    private const CLAIM_GRACE_SECONDS = 120;

    private const COUNTS = ['generated' => 0, 'valid' => 0, 'adopted' => 0, 'failed' => 0, 'skipped' => 0, 'removed' => 0];

    /** The catalogue pass's counts: what MediaLibrary::refresh() answered, and rows pruned. */
    private const MEDIA_COUNTS = ['added' => 0, 'updated' => 0, 'current' => 0, 'removed' => 0, 'skipped' => 0];

    /**
     * The state's layout. 2 added the catalogue pass: a scan recorded by an
     * earlier version is begun again, so every file already in the store is
     * catalogued on the first slice after an upgrade.
     */
    private const VERSION = 2;

    private const PHASES = ['walk', 'catalogue', 'make', 'sweep', 'done'];
    private string $stateFile;
    private string $listFile;
    private string $lockFile;
    private string $claimFile;

    /**
     * @param string $stateDir where the scan keeps its place, `storage/.cache`
     * @param ?MediaLibrary $media the catalogue to keep up to date; without it
     *        there is no catalogue pass
     */
    public function __construct(private FileService $fs, private ThumbnailService $thumbs, string $stateDir, private ?MediaLibrary $media = null)
    {
        $dir = rtrim(str_replace('\\', '/', $stateDir), '/');
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $this->stateFile = $dir.'/thumbnail-scan.json';
        $this->listFile = $dir.'/thumbnail-scan.list';
        $this->lockFile = $dir.'/thumbnail-scan.lock';
        $this->claimFile = $dir.'/thumbnail-scan.claim';
    }

    /** How far the last scan got, doing no work. */
    public function progress(): array
    {
        return $this->report($this->load(), false);
    }

    /**
     * Carry the scan on for up to $seconds and say how far it has got.
     *
     * $restart begins a new scan whatever state the last one is in. Without
     * it a scan in progress is continued, and a finished one is begun again
     * only once it is FRESH_SECONDS old -- so a client may ask on every start
     * and cost the server nothing on most of them.
     *
     * $rebuild begins a rebuild, unless one of the same kind is already under
     * way, which is carried on instead: asking twice does the work once.
     * $videos makes it one that drops every video frame too. A rebuild under
     * way is not ended by $restart, which carries it on.
     */
    public function run(float $seconds, bool $restart = false, bool $rebuild = false, bool $videos = false): array
    {
        $held = $this->hold($seconds);
        if ($held === null) return $this->report($this->load(), true);
        try {
            $state = $this->load();
            $stale = $state !== null && $state['phase'] === 'done'
                && time() - (int)$state['finishedTs'] > self::FRESH_SECONDS;
            $rebuilding = $state !== null && $state['rebuild'] && $state['phase'] !== 'done';
            if ($rebuild && !($rebuilding && $state['videos'] === $videos)) $state = $this->begin(true, $videos);
            elseif (!$rebuilding && ($restart || $state === null || $stale)) $state = $this->begin(false, false);

            $deadline = microtime(true) + max(0.0, $seconds);
            while ($state['phase'] !== 'done' && microtime(true) < $deadline) {
                $state = match ($state['phase']) {
                    'walk' => $this->walk($state, $deadline),
                    'catalogue' => $this->catalogue($state, $deadline),
                    'make' => $this->make($state, $deadline),
                    'sweep' => $this->sweep($state, $deadline),
                };
                $this->save($state);
            }
            $this->save($state);
            return $this->report($state, false);
        } finally {
            $this->release($held);
        }
    }

    /**
     * Stop a rebuild under way: the scan carries on from where it got to as an
     * ordinary one, which makes only what is missing, stale or damaged. What
     * the rebuild has remade stays; what it has not reached keeps the
     * thumbnail it had. True when a rebuild was stopped.
     *
     * Waits up to $wait seconds for a slice running elsewhere to give the scan
     * back. Null when it did not: that slice carries the rebuild on, and so
     * does the next, until this is asked again.
     */
    public function stopRebuild(float $wait = 0.0): ?bool
    {
        $deadline = microtime(true) + max(0.0, $wait);
        while (($held = $this->hold(1.0)) === null) {
            if (microtime(true) >= $deadline) return null;
            usleep(250_000);
        }
        try {
            $state = $this->load();
            if ($state === null || !$state['rebuild'] || $state['phase'] === 'done') return false;
            $state['rebuild'] = false;
            $state['videos'] = false;
            $this->save($state);
            return true;
        } finally {
            $this->release($held);
        }
    }

    /* ---- one slice at a time ------------------------------------------------ */

    /**
     * Take the scan for one slice of $seconds, or null when another holds it.
     *
     * An advisory lock where the filesystem has one, which goes with the
     * process however the slice ends. Android's shared storage -- where a
     * phone keeps storage/.cache -- has none: flock() fails at once, every
     * time, which read as "another slice holds the scan", so every slice
     * answered busy and the scan never ran. So a failed lock is only taken
     * for another slice's when a file nobody else can know of locks; without
     * advisory locks the scan is claimed instead (see claim()).
     *
     * @return array{0:string,1:mixed}|null
     */
    private function hold(float $seconds): ?array
    {
        $lock = @fopen($this->lockFile, 'c');
        if ($lock === false) throw new RuntimeException('Unable to open the thumbnail scan', 500);
        if (@flock($lock, LOCK_EX | LOCK_NB)) return ['lock', $lock];
        fclose($lock);
        return $this->locksWork() ? null : $this->claim($seconds);
    }

    /**
     * Whether advisory locks work where the scan keeps its place: a new file
     * of a name nobody else can know is locked, or the filesystem has none.
     * Asked of the filesystem rather than read from flock()'s error, which
     * differs from one to another.
     */
    private function locksWork(): bool
    {
        $probe = $this->lockFile.'.'.bin2hex(random_bytes(6)).'.probe';
        $h = @fopen($probe, 'x');
        // Not knowing is the old answer: a slice that may be running elsewhere.
        if ($h === false) return true;
        $locked = @flock($h, LOCK_EX | LOCK_NB);
        if ($locked) @flock($h, LOCK_UN);
        fclose($h);
        @unlink($probe);
        return $locked;
    }

    /**
     * Claim the scan by creating its claim file, which only one caller can do
     * -- exclusive creation is atomic on every filesystem, FUSE included. The
     * claim says until when it holds, so one left by a slice that died is
     * taken over once that has passed, and whose it is, so a slice that ran
     * past it removes only its own.
     *
     * A lapsed claim is moved aside, not deleted. Two callers can both find it
     * lapsed: the quicker takes it over and makes its own, and the slower,
     * deleting by name, deleted that one instead -- and both slices ran.
     * rename() moves one file, atomically, so the slower moves the quicker's
     * claim, finds that it holds, and puts it back.
     *
     * @return array{0:string,1:string}|null
     */
    private function claim(float $seconds): ?array
    {
        $token = bin2hex(random_bytes(8));
        for ($try = 0; $try < 2; $try++) {
            $h = @fopen($this->claimFile, 'x');
            if ($h !== false) {
                fwrite($h, (time() + (int)ceil($seconds) + self::CLAIM_GRACE_SECONDS).' '.$token);
                fclose($h);
                return ['claim', $token];
            }
            if ($this->claimHolds($this->claimFile)) return null;
            $aside = $this->claimFile.'.'.$token;
            // Gone already: its slice ended, or another caller moved it.
            if (!@rename($this->claimFile, $aside)) continue;
            if (!$this->claimHolds($aside)) {
                @unlink($aside);
                continue;
            }
            @rename($aside, $this->claimFile);
            return null;
        }
        return null;
    }

    private function claimHolds(string $file): bool
    {
        clearstatcache(true, $file);
        $until = explode(' ', (string)@file_get_contents($file), 2)[0];
        // Empty only while its taker is writing it: as fresh as the file.
        $expires = ctype_digit($until) ? (int)$until : (int)@filemtime($file) + self::CLAIM_GRACE_SECONDS;
        return $expires >= time();
    }

    /** @param array{0:string,1:mixed} $held what hold() returned */
    private function release(array $held): void
    {
        [$how, $what] = $held;
        if ($how === 'lock') {
            @flock($what, LOCK_UN);
            fclose($what);
            return;
        }
        if (str_ends_with((string)@file_get_contents($this->claimFile), ' '.$what)) @unlink($this->claimFile);
    }

    private function begin(bool $rebuild, bool $videos): array
    {
        if (@file_put_contents($this->listFile, '') === false) {
            throw new RuntimeException('Unable to start the thumbnail scan', 500);
        }
        return [
            'version' => self::VERSION,
            'phase' => 'walk',
            'rebuild' => $rebuild,
            'videos' => $rebuild && $videos,
            'startedAt' => gmdate('c'),
            'finishedAt' => null,
            'finishedTs' => 0,
            'walk' => [rawurlencode('/')],
            'found' => 0,
            'offset' => 0,
            'processed' => 0,
            'sweep' => [''],
            'counts' => self::COUNTS,
            'catalogueOffset' => 0,
            'pruneAfter' => 0,
            'media' => self::MEDIA_COUNTS,
        ];
    }

    /* ---- walk: what is there -------------------------------------------- */

    private function walk(array $state, float $deadline): array
    {
        $out = @fopen($this->listFile, 'ab');
        if ($out === false) throw new RuntimeException('Unable to write the thumbnail scan', 500);
        try {
            $root = $this->fs->root();
            while ($state['walk'] && microtime(true) < $deadline) {
                $relative = rawurldecode((string)array_pop($state['walk']));
                $dir = $relative === '/' ? $root : $root.$relative;
                if (!is_dir($dir)) continue;
                // childPaths() applies the store's own rules: no symlinks, and
                // none of CloudHub's folders at the root (the trash among them).
                foreach ($this->fs->childPaths($dir) as $child) {
                    $rel = $this->fs->relative($child);
                    if (is_dir($child)) {
                        $state['walk'][] = rawurlencode($rel);
                    } elseif (is_file($child) && (ThumbnailService::isImage($child) || ThumbnailService::isVideo($child)
                        || ($this->media !== null && Probe::kindOf($child) !== null))) {
                        fwrite($out, rawurlencode($rel)."\n");
                        $state['found']++;
                    }
                }
            }
        } finally {
            fclose($out);
        }
        if (!$state['walk']) $state['phase'] = $this->media !== null && $this->media->ready() ? 'catalogue' : 'make';
        return $state;
    }

    /* ---- catalogue: a row for each ---------------------------------------- */

    /**
     * Bring each listed file's catalogue row up to date, then drop rows whose
     * file is gone, a window of them at a time. A file whose row is current
     * costs a stat and a lookup, so a scan of an unchanged store is quick.
     */
    private function catalogue(array $state, float $deadline): array
    {
        if ($this->media === null || !$this->media->ready()) {
            $state['phase'] = 'make';
            return $state;
        }
        if ($state['catalogueOffset'] >= 0) {
            $in = @fopen($this->listFile, 'rb');
            if ($in === false) {
                $state['catalogueOffset'] = -1;
            } else {
                try {
                    fseek($in, $state['catalogueOffset']);
                    $root = $this->fs->root();
                    while (microtime(true) < $deadline) {
                        $line = fgets($in);
                        if ($line === false) { $state['catalogueOffset'] = -1; break; }
                        $state['catalogueOffset'] = (int)ftell($in);
                        $rel = rawurldecode(rtrim($line, "\r\n"));
                        if ($rel === '' || $rel === '/') continue;
                        $state['media'][$this->media->refresh($root.$rel)]++;
                    }
                } finally {
                    fclose($in);
                }
            }
        }
        // Listed files done: now the rows the listing did not account for.
        while ($state['catalogueOffset'] < 0 && microtime(true) < $deadline) {
            $window = $this->media->pruneWindow($state['pruneAfter'], 500);
            $state['media']['removed'] += $window['removed'];
            if ($window['next'] === null) { $state['phase'] = 'make'; break; }
            $state['pruneAfter'] = $window['next'];
        }
        return $state;
    }

    /* ---- make: a thumbnail for each ---------------------------------------- */

    private function make(array $state, float $deadline): array
    {
        $in = @fopen($this->listFile, 'rb');
        if ($in === false) {
            $state['phase'] = 'sweep';
            return $state;
        }
        $finished = false;
        try {
            fseek($in, (int)$state['offset']);
            $root = $this->fs->root();
            while (microtime(true) < $deadline) {
                $line = fgets($in);
                if ($line === false) { $finished = true; break; }
                $state['offset'] = (int)ftell($in);
                $rel = rawurldecode(rtrim($line, "\r\n"));
                if ($rel === '' || $rel === '/') continue;
                $state['processed']++;
                $file = $root.$rel;
                if ($state['videos'] && ThumbnailService::isVideo($file)) {
                    // Dropped, not made: a video's frame comes from a client.
                    if ($this->thumbs->forget($file)) $state['counts']['removed']++;
                    $state['counts']['skipped']++;
                    continue;
                }
                $state['counts'][$this->one($file, $state['rebuild'])]++;
            }
        } finally {
            fclose($in);
        }
        if ($finished) $state['phase'] = 'sweep';
        return $state;
    }

    /**
     * One file's thumbnail, and which count it belongs in.
     *
     * Unreadable files are the files' own business and counted as failed --
     * the service has recorded them, so they are not decoded again until they
     * change. What this server cannot do (no GD, no AVIF) is skipped rather
     * than blamed on the file, and a fault of the server's is logged.
     *
     * A thumbnail that cannot be kept at all stops the slice, saying why: no
     * room, nowhere to write, or storage that will not set a file's time. That
     * is the server's storage, and the next photo would fail the same way --
     * counting each as unreadable told the app's Settings that every photo was
     * damaged. The thumbnails made before it stay made.
     *
     * In a rebuild every image is made again, current or not, and so is one
     * remembered as unreadable. A video keeps its frame.
     */
    private function one(string $file, bool $rebuild): string
    {
        if (!is_file($file)) return 'skipped';
        if (ThumbnailService::isVideo($file)) {
            if ($this->thumbs->current($file, true) !== null) return 'valid';
            return $this->thumbs->adoptFrame($file) ? 'adopted' : 'skipped';
        }
        if (!ThumbnailService::canDecode(ThumbnailService::extensionOf($file)) || !$this->thumbs->canKeep($file)) {
            return 'skipped';
        }
        try {
            return $this->thumbs->ensure($file, true, $rebuild)['status'] === ThumbnailService::GENERATED ? 'generated' : 'valid';
        } catch (RuntimeException $e) {
            if ($e->getCode() === ThumbnailService::CANNOT_KEEP) throw $e;
            if (in_array($e->getCode(), [415, 422], true)) return 'failed';
            error_log('[thumbnails] '.$this->fs->relative($file).': '.$e->getMessage());
            return 'failed';
        }
    }

    /* ---- sweep: what no longer belongs ------------------------------------- */

    private function sweep(array $state, float $deadline): array
    {
        $tree = $this->thumbs->tree();
        while ($state['sweep'] && microtime(true) < $deadline) {
            $rel = rawurldecode((string)array_pop($state['sweep']));
            $dir = $tree.$rel;
            if (!is_dir($dir) || is_link($dir)) continue;
            $kept = 0;
            foreach (scandir($dir) ?: [] as $name) {
                if ($name === '.' || $name === '..') continue;
                $full = $dir.'/'.$name;
                if (!is_link($full) && is_dir($full)) {
                    $state['sweep'][] = rawurlencode($rel.'/'.$name);
                    $kept++;
                } elseif ($this->belongs($full)) {
                    $kept++;
                } elseif (@unlink($full)) {
                    $state['counts']['removed']++;
                }
            }
            // Emptied by this pass: a folder of the mirror whose folder in the
            // store is gone. Its parent goes on the next pass, if it empties.
            if ($kept === 0 && $rel !== '') @rmdir($dir);
        }
        if (!$state['sweep']) {
            $state['counts']['removed'] += $this->removeLegacy();
            @unlink($this->listFile);
            $state['phase'] = 'done';
            $state['finishedAt'] = gmdate('c');
            $state['finishedTs'] = time();
        }
        return $state;
    }

    /** Whether a file in the mirror is a current thumbnail or marker of something in the store. */
    private function belongs(string $file): bool
    {
        if (is_link($file)) return false;
        // Stamped with its original's time before the rename, so only its
        // change time says how old a half-written one is.
        if (str_ends_with($file, '.tmp')) return time() - (int)@filectime($file) < self::STALE_TEMP_SECONDS;
        $source = $this->thumbs->sourceOf($file);
        if ($source === null) return false;
        $original = $this->fs->root().$source;
        if (!is_file($original)) return false;
        if (!ThumbnailService::isImage($original) && !ThumbnailService::isVideo($original)) return false;
        return @filemtime($file) === @filemtime($original);
    }

    /**
     * The first layout's folder, once every frame in it has been brought
     * across -- which is what a finished pass means. What is left belongs to
     * files long gone, or to images that have been made again at this size.
     */
    private function removeLegacy(): int
    {
        $dir = $this->thumbs->legacyDir();
        if (!is_dir($dir) || is_link($dir)) return 0;
        $removed = 0;
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') continue;
            $full = $dir.'/'.$name;
            if (is_file($full) && @unlink($full)) $removed++;
        }
        @rmdir($dir);
        return $removed;
    }

    /* ---- the scan's own state ---------------------------------------------- */

    private function load(): ?array
    {
        if (!is_file($this->stateFile)) return null;
        $state = json_decode((string)@file_get_contents($this->stateFile), true);
        if (!is_array($state) || ($state['version'] ?? 0) !== self::VERSION
            || !in_array($state['phase'] ?? null, self::PHASES, true)) {
            return null;
        }
        // Absent from a scan recorded before rebuilds: an ordinary one.
        $state['rebuild'] = (bool)($state['rebuild'] ?? false);
        $state['videos'] = $state['rebuild'] && (bool)($state['videos'] ?? false);
        $state['counts'] = array_merge(self::COUNTS, array_map('intval', (array)($state['counts'] ?? [])));
        $state['media'] = array_merge(self::MEDIA_COUNTS, array_map('intval', array_intersect_key((array)($state['media'] ?? []), self::MEDIA_COUNTS)));
        foreach (['catalogueOffset', 'pruneAfter'] as $key) $state[$key] = (int)($state[$key] ?? 0);
        $state['walk'] = array_values(array_map('strval', (array)($state['walk'] ?? [])));
        $state['sweep'] = array_values(array_map('strval', (array)($state['sweep'] ?? [])));
        foreach (['found', 'offset', 'processed', 'finishedTs'] as $key) $state[$key] = (int)($state[$key] ?? 0);
        return $state;
    }

    private function save(array $state): void
    {
        $tmp = $this->stateFile.'.'.bin2hex(random_bytes(4)).'.tmp';
        $body = json_encode($state, JSON_UNESCAPED_SLASHES);
        if ($body === false || @file_put_contents($tmp, $body) === false || !@rename($tmp, $this->stateFile)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to record the thumbnail scan', 500);
        }
    }

    private function report(?array $state, bool $busy): array
    {
        $counts = $state['counts'] ?? self::COUNTS;
        return [
            'started' => $state !== null,
            'done' => ($state['phase'] ?? null) === 'done',
            'busy' => $busy,
            'phase' => $state['phase'] ?? null,
            'rebuild' => (bool)($state['rebuild'] ?? false),
            'videos' => (bool)($state['videos'] ?? false),
            'found' => (int)($state['found'] ?? 0),
            'processed' => (int)($state['processed'] ?? 0),
            'generated' => $counts['generated'],
            'valid' => $counts['valid'],
            'adopted' => $counts['adopted'],
            'failed' => $counts['failed'],
            'skipped' => $counts['skipped'],
            'removed' => $counts['removed'],
            // The media catalogue pass (see catalogue()): rows added, updated,
            // already current, removed, and files skipped.
            'media' => array_merge(self::MEDIA_COUNTS, (array)($state['media'] ?? [])),
            'startedAt' => $state['startedAt'] ?? null,
            'finishedAt' => $state['finishedAt'] ?? null,
            'format' => ThumbnailService::FORMAT,
            // False: this PHP cannot make an image thumbnail at all (ThumbnailService::NO_GD).
            'gd' => extension_loaded('gd'),
        ];
    }
}
