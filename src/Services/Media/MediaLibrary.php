<?php
declare(strict_types=1);
namespace CloudHub\Services\Media;

use CloudHub\Repositories\MediaRepository;
use CloudHub\Services\FileService;
use CloudHub\Services\ThumbnailService;
use PDO;
use Throwable;

/**
 * The media catalogue: what each photo and video in the store is.
 *
 * One row per file -- its name now and the name it was uploaded with, MIME
 * type, image or video, size, where it is, where its thumbnail is kept, its
 * width and height as shown, a video's duration, and when it was uploaded.
 *
 * Files are described where they are. Nothing is renamed, moved or copied to
 * build this: folders, WebDAV, share links, favorites and thumbnails all find
 * a file by its path, and every file already uploaded stays exactly where it
 * is. The catalogue follows the files, not the other way round:
 *
 *  - every route that writes, moves or removes a file tells it (added(),
 *    moved(), removed(), and rowsUnder()/reinstate() across the trash), next
 *    to the ledger, share-link and favorite bookkeeping it already does;
 *  - refresh() describes a file found any other way, and the background scan
 *    (ThumbnailScan), `php tools/media.php` and `php database/migrate.php`
 *    run it over everything in the store -- which is how files uploaded
 *    before the catalogue existed get their rows;
 *  - prune() drops rows whose file has gone by a route CloudHub does not see.
 *
 * For a file that was already there, the original name and upload date are the
 * upload ledger's (file_metadata), which recorded both for everything uploaded
 * through CloudHub since quotas began; a file the ledger never saw has its own
 * name and its modification time.
 *
 * Like the ledger it fails open: a catalogue problem is logged, and never fails
 * the upload, move or delete it was describing.
 */
final class MediaLibrary
{
    private MediaRepository $repo;
    private ?bool $ready = null;

    /**
     * @param string $projectDir thumbnail paths are kept relative to it, as
     *        `storage/.thumbnails/files/Photos/beach.jpg.webp`
     */
    public function __construct(
        PDO $db,
        private readonly FileService $files,
        private readonly ?ThumbnailService $thumbs = null,
        private readonly string $projectDir = '',
    ) {
        $this->repo = new MediaRepository($db);
    }

    public function repository(): MediaRepository { return $this->repo; }

    /** Whether there is a catalogue to keep: false until `php database/migrate.php` has made the table. */
    public function ready(): bool
    {
        return $this->ready ??= $this->repo->exists();
    }

    /* ---- what CloudHub did to a file -------------------------------------- */

    /**
     * A file stored at $relative by an upload, a WebDAV PUT, a copy or a task.
     * It is new, or new bytes over an old file: either way it was uploaded now.
     *
     * @param ?string $originalName the name it was sent with, where the store
     *        gave it another ("beach.jpg" saved as "beach (1).jpg")
     */
    public function added(string $relative, ?string $originalName = null): void
    {
        $this->guard('added', function () use ($relative, $originalName): void {
            if (Probe::kindOf($relative) === null) return;
            $file = $this->fileAt($relative);
            if ($file === null) { $this->forgetExactly($relative); return; }
            $row = $this->describe($file, $relative);
            if ($row === null) return;
            $row['original_filename'] = self::name($originalName ?? basename($relative));
            $row['uploaded_at'] = gmdate('Y-m-d H:i:s');
            $this->repo->put($row);
        });
    }

    /**
     * Every photo and video at or beneath $relative, as added(): what a copy or
     * a task (extract, copy) has just put there.
     *
     * @param callable(): void|null $tick called per file, for a task to report in
     */
    public function addedTree(string $relative, ?callable $tick = null): void
    {
        $this->guard('addedTree', function () use ($relative, $tick): void {
            foreach ($this->mediaFiles($relative) as $file) {
                if ($tick !== null) $tick();
                $this->added($this->files->relative($file));
            }
        });
    }

    /**
     * A file or folder renamed or moved within the store: its rows go with it,
     * keeping their ids, original names and upload dates.
     */
    public function moved(string $from, string $to): void
    {
        $this->guard('moved', function () use ($from, $to): void {
            $prefix = rtrim($from, '/').'/';
            $retype = [];
            $this->repo->transactionally(function () use ($from, $to, $prefix, &$retype): void {
                foreach ($this->repo->matching($from) as $row) {
                    $old = (string)$row['file_path'];
                    $new = $old === $from ? $to : rtrim($to, '/').'/'.substr($old, strlen($prefix));
                    // Whatever was catalogued at the new path was displaced by the move.
                    $displaced = $this->repo->byPath($new);
                    if ($displaced !== null && (int)$displaced['id'] !== (int)$row['id']) $this->repo->deleteIds([(int)$displaced['id']]);
                    $this->repo->update((int)$row['id'], [
                        'file_path' => $new,
                        'filename' => self::name(basename($new)),
                        // The thumbnail moved with the file (ThumbnailService::moved()).
                        'thumbnail_path' => $row['thumbnail_path'] === null ? null : $this->thumbnailPathFor($new),
                    ]);
                    if (Probe::kindOf($new) !== $row['media_type']) $retype[] = $new;
                }
            });
            // A rename that changes what the file is: photo.jpg to photo.txt
            // stops being a photo, notes.txt to notes.jpg starts being one.
            foreach ($retype as $path) {
                if (Probe::kindOf($path) === null) $this->forgetExactly($path);
                else $this->refreshRelative($path);
            }
            if (Probe::kindOf($to) !== null && $this->repo->byPath($to) === null) $this->refreshRelative($to);
        });
    }

    /** A file or folder gone from the store, deleted or trashed: its rows go too. */
    public function removed(string $relative): void
    {
        $this->guard('removed', function () use ($relative): void {
            $this->repo->deleteIds(array_map(static fn(array $r): int => (int)$r['id'], $this->repo->matching($relative)));
        });
    }

    /**
     * The rows for a path and everything beneath it, for a trash entry to keep,
     * so a restore brings back the original names and upload dates.
     *
     * @return list<array>
     */
    public function rowsUnder(string $relative): array
    {
        if (!$this->ready()) return [];
        try {
            return array_map(static function (array $row): array {
                unset($row['id'], $row['path_hash']);
                return $row;
            }, $this->repo->matching($relative));
        } catch (Throwable $e) {
            error_log('[media] rowsUnder failed: '.$e->getMessage());
            return [];
        }
    }

    /**
     * Give a restored item its rows back. $rows are what rowsUnder() returned
     * when it was trashed; $from is where it was then and $to where it was
     * restored, which differs when the original name had been taken. Anything
     * restored without a row is described afresh.
     */
    public function reinstate(array $rows, string $from, string $to): void
    {
        $this->guard('reinstate', function () use ($rows, $from, $to): void {
            $prefix = rtrim($from, '/').'/';
            foreach ($rows as $row) {
                $path = is_array($row) ? (string)($row['file_path'] ?? '') : '';
                if ($path === $from) $restored = $to;
                elseif ($path !== '' && str_starts_with($path, $prefix)) $restored = rtrim($to, '/').'/'.substr($path, strlen($prefix));
                else continue;
                if (Probe::kindOf($restored) === null) continue;
                $file = $this->fileAt($restored);
                if ($file === null) continue;
                $fresh = $this->describe($file, $restored);
                if ($fresh === null) continue;
                // What the file is comes from the file; how it arrived from the row.
                $fresh['original_filename'] = self::name((string)($row['original_filename'] ?? basename($restored)));
                $fresh['uploaded_at'] = self::datetime($row['uploaded_at'] ?? null) ?? gmdate('Y-m-d H:i:s');
                $this->repo->put($fresh);
            }
            foreach ($this->mediaFiles($to) as $file) $this->refresh($file);
        });
    }

    /**
     * A thumbnail was just kept for $file (absolute): ThumbnailService calls
     * this, so the row says where it is from the moment it exists.
     */
    public function thumbnailKept(string $file): void
    {
        $this->guard('thumbnailKept', function () use ($file): void {
            $relative = $this->files->relative($file);
            $row = $this->repo->byPath($relative);
            // A file first seen by the gallery is catalogued there and then.
            if ($row === null) { $this->refresh($file); return; }
            $thumb = $this->thumbnailOf($file);
            if ($thumb !== $row['thumbnail_path']) $this->repo->update((int)$row['id'], ['thumbnail_path' => $thumb]);
        });
    }

    /* ---- keeping up with the store ---------------------------------------- */

    /**
     * Make the row for $file (absolute) match the file, and say what that took:
     * 'added' (a file with no row), 'updated' (one that changed, or whose
     * thumbnail did), 'current', 'removed' (a row whose file has gone) or
     * 'skipped' (not a photo or video, or not readable here).
     *
     * A file whose size and modification time are what the row says is not
     * read again: checking a current one costs a stat and a lookup.
     */
    public function refresh(string $file): string
    {
        if (!$this->ready()) return 'skipped';
        try {
            $relative = $this->files->relative($file);
            if (Probe::kindOf($relative) === null || !mb_check_encoding($relative, 'UTF-8')) return 'skipped';
            $row = $this->repo->byPath($relative);
            clearstatcache(true, $file);
            if (!is_file($file)) {
                if ($row === null) return 'skipped';
                $this->repo->deleteIds([(int)$row['id']]);
                return 'removed';
            }
            $size = (int)(@filesize($file) ?: 0);
            $mtime = (int)(@filemtime($file) ?: 0);
            if ($row !== null && (int)$row['file_size'] === $size && (int)$row['file_mtime'] === $mtime
                && $row['media_type'] === Probe::kindOf($relative)) {
                $thumb = $this->thumbnailOf($file);
                if ($thumb === $row['thumbnail_path']) return 'current';
                $this->repo->update((int)$row['id'], ['thumbnail_path' => $thumb]);
                return 'updated';
            }
            $fresh = $this->describe($file, $relative);
            if ($fresh === null) return 'skipped';
            if ($row !== null) {
                // Changed in place, outside CloudHub: what it is is new, how it arrived is not.
                $this->repo->update((int)$row['id'], $fresh);
                return 'updated';
            }
            $origin = $this->repo->origin($relative);
            $fresh['original_filename'] = self::name($origin['name'] ?? basename($relative));
            $fresh['uploaded_at'] = ($origin['at'] ?? '') !== '' ? $origin['at'] : gmdate('Y-m-d H:i:s', $mtime > 0 ? $mtime : time());
            $this->repo->put($fresh);
            return 'added';
        } catch (Throwable $e) {
            error_log('[media] refresh failed: '.$e->getMessage());
            return 'skipped';
        }
    }

    /**
     * Drop rows whose file has gone, $limit of them at a time from just after
     * $afterId. Returns where the next window starts (null once the end of the
     * table is reached) and how many rows went.
     *
     * @return array{next:?int,removed:int}
     */
    public function pruneWindow(int $afterId, int $limit = 500): array
    {
        if (!$this->ready()) return ['next' => null, 'removed' => 0];
        try {
            $rows = $this->repo->window($afterId, $limit);
            $gone = [];
            foreach ($rows as $row) {
                $path = (string)$row['file_path'];
                if (Probe::kindOf($path) === null || $this->fileAt($path) === null) $gone[] = (int)$row['id'];
            }
            if ($gone) $this->repo->deleteIds($gone);
            $next = count($rows) < $limit || !$rows ? null : (int)$rows[count($rows) - 1]['id'];
            return ['next' => $next, 'removed' => count($gone)];
        } catch (Throwable $e) {
            error_log('[media] prune failed: '.$e->getMessage());
            return ['next' => null, 'removed' => 0];
        }
    }

    /**
     * Bring the whole catalogue up to date with the store: every photo and
     * video described, every row without a file dropped. For the command line
     * and the migration; the background scan does the same a slice at a time.
     *
     * @param callable(array $counts, string $relative): void|null $progress called per file
     * @return array{added:int,updated:int,current:int,removed:int,skipped:int}
     */
    public function catalogueAll(?callable $progress = null): array
    {
        $counts = ['added' => 0, 'updated' => 0, 'current' => 0, 'removed' => 0, 'skipped' => 0];
        if (!$this->ready()) return $counts;
        foreach ($this->mediaFiles('/') as $file) {
            $counts[$this->refresh($file)]++;
            if ($progress !== null) $progress($counts, $this->files->relative($file));
        }
        $after = 0;
        do {
            $window = $this->pruneWindow($after, 500);
            $counts['removed'] += $window['removed'];
            $after = $window['next'];
        } while ($after !== null);
        return $counts;
    }

    /* ---- reading it -------------------------------------------------------- */

    /** A row as the API gives it. */
    public static function present(array $row): array
    {
        $at = strtotime((string)$row['uploaded_at'].' UTC');
        $int = static fn($v): ?int => $v === null ? null : (int)$v;
        return [
            'id' => (int)$row['id'],
            'filename' => (string)$row['filename'],
            'originalFilename' => (string)$row['original_filename'],
            'mimeType' => (string)$row['mime_type'],
            'mediaType' => (string)$row['media_type'],
            'fileSize' => (int)$row['file_size'],
            'filePath' => (string)$row['file_path'],
            'thumbnailPath' => $row['thumbnail_path'] === null ? null : (string)$row['thumbnail_path'],
            'width' => $int($row['width']),
            'height' => $int($row['height']),
            'durationMs' => $int($row['duration_ms']),
            'uploadedAt' => $at === false ? null : gmdate('Y-m-d\TH:i:s\Z', $at),
        ];
    }

    /* ---- plumbing ---------------------------------------------------------- */

    /**
     * Everything the catalogue holds about a file but how it arrived, or null
     * for a file that is not a photo or video.
     */
    private function describe(string $file, string $relative): ?array
    {
        if (!mb_check_encoding($relative, 'UTF-8')) return null;   // no utf8mb4 column can hold its path
        $info = Probe::inspect($file);
        if ($info === null) return null;
        clearstatcache(true, $file);
        return [
            'file_path' => $relative,
            'filename' => self::name(basename($relative)),
            'mime_type' => $info['mimeType'],
            'media_type' => $info['mediaType'],
            'file_size' => (int)(@filesize($file) ?: 0),
            'file_mtime' => (int)(@filemtime($file) ?: 0),
            'width' => $info['width'],
            'height' => $info['height'],
            'duration_ms' => $info['durationMs'],
            'thumbnail_path' => $this->thumbnailOf($file),
        ];
    }

    private function refreshRelative(string $relative): void
    {
        $file = $this->fileAt($relative);
        if ($file !== null) $this->refresh($file);
        else $this->forgetExactly($relative);
    }

    private function forgetExactly(string $relative): void
    {
        $row = $this->repo->byPath($relative);
        if ($row !== null) $this->repo->deleteIds([(int)$row['id']]);
    }

    /** The file at a store path, or null when there is no file there (or the path is not one). */
    private function fileAt(string $relative): ?string
    {
        try {
            $file = $this->files->existing($relative);
        } catch (Throwable) {
            return null;
        }
        clearstatcache(true, $file);
        return is_file($file) ? $file : null;
    }

    /**
     * The photos and videos at or beneath a store path, by the store's own
     * rules: no symlinks followed, none of CloudHub's folders at the root (the
     * trash among them).
     *
     * @return \Generator<int, string> absolute paths
     */
    private function mediaFiles(string $relative): \Generator
    {
        try {
            $start = $this->files->existing($relative);
        } catch (Throwable) {
            return;
        }
        if (is_file($start)) {
            if (Probe::kindOf($start) !== null) yield $start;
            return;
        }
        $pending = [$start];
        while ($pending) {
            $dir = array_pop($pending);
            foreach ($this->files->childPaths($dir) as $child) {
                if (is_dir($child)) $pending[] = $child;
                elseif (Probe::kindOf($child) !== null && is_file($child)) yield $child;
            }
        }
    }

    /** Where this file's current thumbnail is kept, relative to the project, or null while it has none. */
    private function thumbnailOf(string $file): ?string
    {
        if ($this->thumbs === null) return null;
        $thumb = $this->thumbs->current($file);
        return $thumb === null ? null : $this->display($thumb);
    }

    /** Where a store path's thumbnail is kept once made, relative to the project. */
    private function thumbnailPathFor(string $relative): ?string
    {
        $thumb = $this->thumbs?->pathFor($relative);
        return $thumb === null ? null : $this->display($thumb);
    }

    private function display(string $absolute): string
    {
        $base = rtrim(str_replace('\\', '/', $this->projectDir), '/');
        return $base !== '' && str_starts_with($absolute, $base.'/') ? substr($absolute, strlen($base) + 1) : $absolute;
    }

    private function guard(string $what, callable $work): void
    {
        if (!$this->ready()) return;
        try {
            $work();
        } catch (Throwable $e) {
            error_log('[media] '.$what.' failed: '.$e->getMessage());
        }
    }

    /** A name as the column holds it: at most 255 characters, valid UTF-8. */
    private static function name(string $name): string
    {
        return mb_substr(mb_scrub($name, 'UTF-8'), 0, 255, 'UTF-8');
    }

    private static function datetime(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') return null;
        $at = strtotime($value.' UTC');
        return $at === false ? null : gmdate('Y-m-d H:i:s', $at);
    }
}
