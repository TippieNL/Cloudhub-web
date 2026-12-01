<?php
declare(strict_types=1);

namespace CloudHub\Repositories;

use PDO;
use PDOException;

/**
 * The media catalogue's table: one row per photo and video in the store.
 *
 * Rows are kept against a path, like a favorite or a ledger row, with one
 * row per path held by a unique SHA-256 of it (path_hash) -- the path column's
 * collation ignores case and accents, so it cannot be the key: "/IMG.jpg" and
 * "/img.jpg" are two files on Linux. Looking a path up goes by its hash, and
 * matching everything beneath a folder narrows in SQL and decides in PHP, byte
 * for byte, as StorageLedger::matching() explains.
 *
 * MediaLibrary decides what goes in a row; this only stores it.
 */
final class MediaRepository
{
    /** Every column a row is written with; nothing else reaches a statement as a name. */
    public const COLUMNS = ['file_path', 'path_hash', 'filename', 'original_filename', 'mime_type', 'media_type',
        'file_size', 'thumbnail_path', 'width', 'height', 'duration_ms', 'uploaded_at', 'file_mtime'];

    public const MAX_PAGE = 500;

    public function __construct(private readonly PDO $db) {}

    public static function hash(string $path): string
    {
        return hash('sha256', $path);
    }

    /** Whether the table is there: an installation that has not migrated simply has no catalogue. */
    public function exists(): bool
    {
        try {
            $this->db->query('SELECT 1 FROM media LIMIT 1');
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function byPath(string $path): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM media WHERE path_hash = ?');
        $stmt->execute([self::hash($path)]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) if ((string)$row['file_path'] === $path) return $row;
        return null;
    }

    public function byId(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM media WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Write the row for $row['file_path'], keeping the id of one already there.
     *
     * Two requests describing the same new file at once both find no row; the
     * unique key turns the second insert away, and it updates the row the
     * first one made instead.
     */
    public function put(array $row): int
    {
        $row['path_hash'] = self::hash((string)$row['file_path']);
        $existing = $this->byPath((string)$row['file_path']);
        if ($existing !== null) {
            $this->update((int)$existing['id'], $row);
            return (int)$existing['id'];
        }
        try {
            $stmt = $this->db->prepare(
                'INSERT INTO media (file_path, path_hash, filename, original_filename, mime_type, media_type, file_size,
                    thumbnail_path, width, height, duration_ms, uploaded_at, file_mtime)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute(array_map(static fn(string $c) => $row[$c] ?? null, self::COLUMNS));
            return (int)$this->db->lastInsertId();
        } catch (PDOException $e) {
            if ($e->getCode() !== '23000') throw $e;
            $existing = $this->byPath((string)$row['file_path']);
            if ($existing === null) throw $e;
            $this->update((int)$existing['id'], $row);
            return (int)$existing['id'];
        }
    }

    /** Change the given columns of one row. Unknown keys are ignored, so a whole row can be passed. */
    public function update(int $id, array $fields): void
    {
        if (array_key_exists('file_path', $fields)) $fields['path_hash'] = self::hash((string)$fields['file_path']);
        $fields = array_intersect_key($fields, array_flip(self::COLUMNS));
        if (!$fields) return;
        $set = implode(', ', array_map(static fn(string $c): string => $c.' = ?', array_keys($fields)));
        $stmt = $this->db->prepare('UPDATE media SET '.$set.' WHERE id = ?');
        $stmt->execute([...array_values($fields), $id]);
    }

    /** @param list<int> $ids */
    public function deleteIds(array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        // Every element is an int, so nothing else can reach the statement.
        foreach (array_chunk($ids, 500) as $chunk) $this->db->exec('DELETE FROM media WHERE id IN ('.implode(',', $chunk).')');
    }

    /**
     * Rows at a path or beneath it, compared byte for byte.
     *
     * mb_strlen for SQL's SUBSTR(), which counts characters; str_starts_with()
     * in PHP, which compares bytes. See StorageLedger::matching().
     *
     * @return list<array>
     */
    public function matching(string $path): array
    {
        $prefix = rtrim($path, '/').'/';
        $stmt = $this->db->prepare('SELECT * FROM media WHERE path_hash = ? OR SUBSTR(file_path, 1, ?) = ?');
        $stmt->execute([self::hash($path), mb_strlen($prefix), $prefix]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $p = (string)$row['file_path'];
            if ($p === $path || str_starts_with($p, $prefix)) $rows[] = $row;
        }
        return $rows;
    }

    /** The next $limit rows after $afterId, by id: the window a sweep checks. */
    public function window(int $afterId, int $limit): array
    {
        $stmt = $this->db->prepare('SELECT id, file_path, media_type FROM media WHERE id > ? ORDER BY id LIMIT '.max(1, min(5000, $limit)));
        $stmt->execute([$afterId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * What the upload ledger knows of a path: the name it was uploaded under
     * and when. Only files uploaded through CloudHub have a ledger row.
     *
     * @return array{name:string,at:string}|null
     */
    public function origin(string $path): ?array
    {
        try {
            $stmt = $this->db->prepare('SELECT file_path, original_name, created_at FROM file_metadata WHERE file_path = ? ORDER BY id');
            $stmt->execute([$path]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                if ((string)$row['file_path'] !== $path) continue;
                $at = strtotime((string)$row['created_at'].' UTC');
                return ['name' => (string)$row['original_name'], 'at' => $at === false ? '' : gmdate('Y-m-d H:i:s', $at)];
            }
        } catch (\Throwable) {
            // No ledger: nothing is known of how the file arrived.
        }
        return null;
    }

    /**
     * One page of the catalogue, newest upload first.
     *
     * @param array{type?:?string,folder?:?string,path?:?string} $filter
     *        type: 'image' or 'video'; folder: everything beneath it, at any
     *        depth; path: that one file
     */
    public function page(array $filter, int $limit, int $offset): array
    {
        [$where, $args] = $this->where($filter);
        $limit = max(1, min(self::MAX_PAGE, $limit));
        $offset = max(0, $offset);
        $stmt = $this->db->prepare('SELECT * FROM media'.$where.' ORDER BY uploaded_at DESC, id DESC LIMIT '.$limit.' OFFSET '.$offset);
        $stmt->execute($args);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function count(array $filter = []): int
    {
        [$where, $args] = $this->where($filter);
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM media'.$where);
        $stmt->execute($args);
        return (int)$stmt->fetchColumn();
    }

    /** @return array{image:array{files:int,bytes:int},video:array{files:int,bytes:int}} */
    public function totals(): array
    {
        $out = ['image' => ['files' => 0, 'bytes' => 0], 'video' => ['files' => 0, 'bytes' => 0]];
        foreach ($this->db->query('SELECT media_type, COUNT(*) AS files, COALESCE(SUM(file_size), 0) AS bytes FROM media GROUP BY media_type')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            if (isset($out[$r['media_type']])) $out[$r['media_type']] = ['files' => (int)$r['files'], 'bytes' => (int)$r['bytes']];
        }
        return $out;
    }

    /**
     * Run $work inside a transaction, joining one that is already open.
     */
    public function transactionally(callable $work): void
    {
        if ($this->db->inTransaction()) { $work(); return; }
        $this->db->beginTransaction();
        try {
            $work();
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * The WHERE clause for a page's filter. Paths are compared byte for byte
     * here as well, because a page cannot be filtered afterwards in PHP
     * without coming back short: MySQL by comparing as binary, SQLite by
     * default.
     *
     * @return array{0:string,1:list<mixed>}
     */
    private function where(array $filter): array
    {
        $binary = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'BINARY ' : '';
        $clauses = []; $args = [];
        if (in_array($filter['type'] ?? null, ['image', 'video'], true)) { $clauses[] = 'media_type = ?'; $args[] = $filter['type']; }
        if (isset($filter['path']) && $filter['path'] !== null) {
            $clauses[] = 'path_hash = ?';
            $args[] = self::hash((string)$filter['path']);
        }
        $folder = isset($filter['folder']) ? rtrim((string)$filter['folder'], '/') : '';
        if ($folder !== '') {
            $prefix = $folder.'/';
            $clauses[] = 'SUBSTR(file_path, 1, ?) = '.$binary.'?';
            array_push($args, mb_strlen($prefix), $prefix);
        }
        return [$clauses ? ' WHERE '.implode(' AND ', $clauses) : '', $args];
    }
}
