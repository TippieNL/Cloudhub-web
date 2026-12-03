<?php
declare(strict_types=1);

require dirname(__DIR__) . '/config/bootstrap.php';

$dbConfig = require dirname(__DIR__) . '/config/database.php';
$pdo = new PDO($dbConfig['dsn'], $dbConfig['user'], $dbConfig['pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

function tableExists(PDO $pdo, string $table): bool {
    $s = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $s->execute([$table]);
    return (bool)$s->fetchColumn();
}
function columnExists(PDO $pdo, string $table, string $column): bool {
    $s = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $s->execute([$table, $column]);
    return (bool)$s->fetchColumn();
}
function indexExists(PDO $pdo, string $table, string $index): bool {
    $s = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
    $s->execute([$table, $index]);
    return (bool)$s->fetchColumn();
}
function addColumn(PDO $pdo, string $table, string $column, string $definition): void {
    if (!columnExists($pdo, $table, $column)) {
        $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
        echo "Added $table.$column\n";
    }
}

// Create missing tables first. Statements are separated deliberately to work on MySQL/MariaDB without a migration framework.
$pdo->exec("CREATE TABLE IF NOT EXISTS users (
 id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 username VARCHAR(100) NOT NULL,
 password_hash VARCHAR(255) NOT NULL,
 is_active TINYINT(1) NOT NULL DEFAULT 1,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 last_login_at TIMESTAMP NULL DEFAULT NULL,
 UNIQUE KEY uq_users_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS storage_servers (
 id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(190) NOT NULL,
 type ENUM('local','ftp','sftp','smb','http_api') NOT NULL DEFAULT 'local',
 is_active TINYINT(1) NOT NULL DEFAULT 1,
 is_default TINYINT(1) NOT NULL DEFAULT 0,
 config JSON NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS file_metadata (
 id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 server_id INT UNSIGNED NOT NULL,
 file_path TEXT NOT NULL,
 original_name VARCHAR(255) NOT NULL,
 size BIGINT UNSIGNED NOT NULL DEFAULT 0,
 mime_type VARCHAR(190) NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS share_links (
 token CHAR(43) NOT NULL PRIMARY KEY,
 file_path TEXT NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 expires_at TIMESTAMP NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Phase 4 authentication throttling. LoginRateLimiter queries this table on
// every login attempt, so a database without it makes every login fail with a
// PDOException surfacing as HTTP 500 rather than a friendly error.
$pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 scope ENUM('user','ip','verify_user','verify_ip','email_user','email_ip','email_address') NOT NULL,
 attempt_key CHAR(64) NOT NULL,
 attempted_at DATETIME NOT NULL,
 INDEX idx_login_attempt_lookup(scope, attempt_key, attempted_at),
 INDEX idx_login_attempt_cleanup(attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Phase 7 security audit trail.
$pdo->exec("CREATE TABLE IF NOT EXISTS security_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 user_id INT UNSIGNED NULL,
 username VARCHAR(100) NULL,
 event_type VARCHAR(80) NOT NULL,
 outcome VARCHAR(20) NOT NULL DEFAULT 'success',
 ip_address VARCHAR(45) NOT NULL DEFAULT '',
 user_agent VARCHAR(255) NOT NULL DEFAULT '',
 request_id VARCHAR(32) NOT NULL DEFAULT '',
 context_json JSON NULL,
 created_at DATETIME NOT NULL,
 INDEX idx_security_events_created(created_at),
 INDEX idx_security_events_user(user_id,created_at),
 INDEX idx_security_events_type(event_type,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Favorites. /api/favorites reads and writes this, and every rename, move and
// delete keeps it in step -- quietly, so an installation that has not run this
// yet loses nothing but the Favorites feature.
$pdo->exec("CREATE TABLE IF NOT EXISTS favorites (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 user_id INT UNSIGNED NOT NULL,
 file_path TEXT NOT NULL,
 path_hash CHAR(64) NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_favorite_user_path(user_id, path_hash),
 INDEX idx_favorite_user(user_id, created_at),
 INDEX idx_favorite_path(file_path(190))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Background jobs. Queueing a long file operation, and the worker that runs
// it, need this; everything else works as before until it exists.
$pdo->exec("CREATE TABLE IF NOT EXISTS jobs (
 id CHAR(32) NOT NULL PRIMARY KEY,
 user_id INT UNSIGNED NOT NULL,
 type VARCHAR(32) NOT NULL,
 status ENUM('pending','processing','completed','failed','cancelled') NOT NULL DEFAULT 'pending',
 label VARCHAR(255) NOT NULL DEFAULT '',
 target VARCHAR(1024) NOT NULL DEFAULT '',
 payload MEDIUMTEXT NOT NULL,
 state MEDIUMTEXT NULL,
 result MEDIUMTEXT NULL,
 progress_done BIGINT UNSIGNED NOT NULL DEFAULT 0,
 progress_total BIGINT UNSIGNED NOT NULL DEFAULT 0,
 progress_unit VARCHAR(10) NOT NULL DEFAULT 'items',
 current_item VARCHAR(1024) NULL,
 error VARCHAR(1000) NULL,
 attempts INT UNSIGNED NOT NULL DEFAULT 0,
 cancel_requested TINYINT(1) NOT NULL DEFAULT 0,
 claim_token CHAR(32) NULL,
 worker VARCHAR(100) NULL,
 revision INT UNSIGNED NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL,
 started_at DATETIME NULL,
 heartbeat_at DATETIME NULL,
 finished_at DATETIME NULL,
 INDEX idx_jobs_queue (status, created_at),
 INDEX idx_jobs_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// The media catalogue (MediaLibrary): what each photo and video in the store
// is. Every write keeps it in step from now on; the files already in the store
// are described at the end of this script.
$hadMedia = tableExists($pdo, 'media');
$pdo->exec("CREATE TABLE IF NOT EXISTS media (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 file_path TEXT NOT NULL,
 path_hash CHAR(64) NOT NULL,
 filename VARCHAR(255) NOT NULL,
 original_filename VARCHAR(255) NOT NULL,
 mime_type VARCHAR(127) NOT NULL,
 media_type ENUM('image','video') NOT NULL,
 file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
 thumbnail_path TEXT NULL,
 width INT UNSIGNED NULL,
 height INT UNSIGNED NULL,
 duration_ms BIGINT UNSIGNED NULL,
 uploaded_at DATETIME NOT NULL,
 file_mtime BIGINT NOT NULL DEFAULT 0,
 UNIQUE KEY uq_media_path(path_hash),
 INDEX idx_media_uploaded(uploaded_at, id),
 INDEX idx_media_type_uploaded(media_type, uploaded_at, id),
 INDEX idx_media_path(file_path(190))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
if (!$hadMedia) echo "Created the media catalogue (media)\n";

// Two-step verification: the one-time recovery codes of accounts that have it
// on. Nothing reads them until an account turns the feature on, and every
// account starts with it off. (Emailed codes wait in the session that asked
// for them, not in the database.)
$pdo->exec("CREATE TABLE IF NOT EXISTS two_factor_recovery_codes (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 user_id INT UNSIGNED NOT NULL,
 code_hash CHAR(64) NOT NULL,
 created_at DATETIME NOT NULL,
 used_at DATETIME NULL,
 UNIQUE KEY uq_two_factor_recovery(user_id, code_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Upgrade legacy tables in place. No existing columns or rows are removed.
addColumn($pdo, 'users', 'is_active', 'TINYINT(1) NOT NULL DEFAULT 1');
addColumn($pdo, 'users', 'created_at', 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
addColumn($pdo, 'users', 'updated_at', 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');
addColumn($pdo, 'users', 'last_login_at', 'TIMESTAMP NULL DEFAULT NULL');

// Phase 6 authorization. Auth::login() has a fallback for a missing role
// column, but every account degrades to 'viewer' until this exists.
$hadRole = columnExists($pdo, 'users', 'role');
addColumn($pdo, 'users', 'role', "ENUM('viewer','editor','admin') NOT NULL DEFAULT 'viewer' AFTER is_active");
if (!$hadRole) {
    // Pre-Phase-6 installations had a single all-powerful account named admin.
    // Preserve that capability rather than locking the operator out.
    $promoted = $pdo->prepare("UPDATE users SET role = 'admin' WHERE username = ?");
    $promoted->execute(['admin']);
    if ($promoted->rowCount()) echo "Promoted existing admin account to the admin role.\n";
}

// Two-step verification by email, off (NULL) for every existing account. Both
// are nullable and appended, which MySQL and MariaDB add without rewriting rows.
addColumn($pdo, 'users', 'two_factor_email', 'VARCHAR(254) NULL');
addColumn($pdo, 'users', 'two_factor_enabled_at', 'DATETIME NULL');

/*
 * Two-step verification throttles codes checked ('verify_*') and code emails
 * sent ('email_*') in login_attempts, beside the password failures it already
 * holds. Until this runs, those inserts fail and every two-step request is
 * refused -- closed, not open -- while sign-in for everyone else is unchanged.
 *
 * A database set up for text-message codes has 'sms_*' values instead. The
 * email ones are appended first, so nothing is refused while this runs; then
 * the text-message rows -- an hour of throttle history, nothing else -- and
 * their values go. Should that last step fail (strict mode, and a text-message
 * row written meanwhile by a server still running the old code), the extra
 * values simply stay until this is run again; they do no harm.
 */
$scopes = "'user','ip','verify_user','verify_ip','email_user','email_ip','email_address'";
$scopeType = $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'login_attempts' AND COLUMN_NAME = 'scope'")->fetchColumn();
if (is_string($scopeType) && str_contains($scopeType, "'sms_")) {
    if (!str_contains($scopeType, "'email_address'")) {
        $pdo->exec("ALTER TABLE login_attempts MODIFY scope ENUM('user','ip','verify_user','verify_ip','sms_user','sms_ip','sms_phone','email_user','email_ip','email_address') NOT NULL");
    }
    $pdo->exec("DELETE FROM login_attempts WHERE scope IN ('sms_user','sms_ip','sms_phone')");
    try {
        $pdo->exec("ALTER TABLE login_attempts MODIFY scope ENUM($scopes) NOT NULL");
        echo "Moved login_attempts.scope from text-message to email two-step verification\n";
    } catch (PDOException $e) {
        echo "login_attempts.scope keeps its old text-message values for now (".$e->getMessage()."); run this script again to remove them.\n";
    }
} elseif (is_string($scopeType) && !str_contains($scopeType, "'email_address'")) {
    $pdo->exec("ALTER TABLE login_attempts MODIFY scope ENUM($scopes) NOT NULL");
    echo "Extended login_attempts.scope for two-step verification\n";
}

/*
 * Left by the text-message version of two-step verification, and no longer
 * read. Kept, so this script deletes nothing; SECURITY.md has the statement
 * that removes it. An account that had codes texted keeps two-step
 * verification on -- turning it off here would quietly drop a protection its
 * owner chose -- and, having no address yet, finishes signing in with a
 * recovery code until it adds one, or an administrator resets it.
 */
if (columnExists($pdo, 'users', 'two_factor_phone')) {
    $waiting = (int)$pdo->query('SELECT COUNT(*) FROM users WHERE two_factor_enabled_at IS NOT NULL AND two_factor_email IS NULL')->fetchColumn();
    echo "users.two_factor_phone, from text-message codes, is no longer used and can be dropped (see SECURITY.md).\n";
    if ($waiting > 0) {
        echo "$waiting account(s) have two-step verification on from then, with no email address yet: they sign in with a\n";
        echo "recovery code and add one under Security, or an administrator resets it (Users screen, or tools/reset-two-factor.php).\n";
    }
}

/*
 * Where emailed codes used to wait, before they moved into the session that
 * asked for them. Nothing reads or writes it any more, and what is left in it
 * -- hashes of codes that expired within five minutes of being sent -- is of
 * no use to anyone. Kept, so this script deletes nothing; it can be dropped.
 */
if (tableExists($pdo, 'two_factor_challenges')) {
    echo "two_factor_challenges is no longer used and can be dropped: DROP TABLE two_factor_challenges;\n";
}

addColumn($pdo, 'storage_servers', 'is_active', 'TINYINT(1) NOT NULL DEFAULT 1');
addColumn($pdo, 'storage_servers', 'is_default', 'TINYINT(1) NOT NULL DEFAULT 0');
addColumn($pdo, 'storage_servers', 'config', 'JSON NULL');
addColumn($pdo, 'storage_servers', 'created_at', 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
addColumn($pdo, 'storage_servers', 'updated_at', 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');
$pdo->exec("UPDATE storage_servers SET config = JSON_OBJECT() WHERE config IS NULL");

addColumn($pdo, 'file_metadata', 'size', 'BIGINT UNSIGNED NOT NULL DEFAULT 0');
addColumn($pdo, 'file_metadata', 'mime_type', 'VARCHAR(190) NULL');
addColumn($pdo, 'file_metadata', 'created_at', 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
// Which account an upload came from, so a per-user quota can be computed.
// Nullable on purpose: rows that predate this, and files that arrive by any
// other route, are unattributed rather than wrongly blamed on someone.
addColumn($pdo, 'file_metadata', 'uploaded_by', 'INT UNSIGNED NULL');

addColumn($pdo, 'share_links', 'created_at', 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
addColumn($pdo, 'share_links', 'expires_at', 'TIMESTAMP NULL DEFAULT NULL');

if (!indexExists($pdo, 'storage_servers', 'idx_storage_active')) $pdo->exec('ALTER TABLE storage_servers ADD INDEX idx_storage_active (is_active)');
if (!indexExists($pdo, 'storage_servers', 'idx_storage_default')) $pdo->exec('ALTER TABLE storage_servers ADD INDEX idx_storage_default (is_default)');
if (!indexExists($pdo, 'share_links', 'idx_share_expires')) $pdo->exec('ALTER TABLE share_links ADD INDEX idx_share_expires (expires_at)');
// Creating a share looks for an existing link by path before issuing a token,
// so without this every Share click scanned the whole table. TEXT needs a
// prefix length, matching the (190) file_metadata already uses.
if (!indexExists($pdo, 'share_links', 'idx_share_path')) $pdo->exec('ALTER TABLE share_links ADD INDEX idx_share_path (file_path(190))');
if (!indexExists($pdo, 'file_metadata', 'idx_file_server')) $pdo->exec('ALTER TABLE file_metadata ADD INDEX idx_file_server (server_id)');
if (!indexExists($pdo, 'file_metadata', 'idx_file_server_path')) $pdo->exec('ALTER TABLE file_metadata ADD INDEX idx_file_server_path (server_id, file_path(190))');
// Per-user usage is a SUM grouped by this column on every upload attempt.
if (!indexExists($pdo, 'file_metadata', 'idx_file_uploader')) $pdo->exec('ALTER TABLE file_metadata ADD INDEX idx_file_uploader (uploaded_by)');

/*
 * Usernames must be unique, and on an upgraded installation they were not.
 *
 * The UNIQUE KEY is declared in the CREATE TABLE above, which only runs when
 * `users` does not yet exist -- so precisely the legacy table this script is
 * written to repair never gained it. Without the constraint,
 * UserRepository::create() is a check-then-insert with no transaction, and two
 * concurrent requests can create two accounts with one name; Auth::login()
 * then does WHERE username = ? LIMIT 1 with no ORDER BY, so which of them you
 * authenticate as is whatever InnoDB returns first.
 *
 * Adding a unique index to a table that already holds duplicates fails, and
 * this script must not abort half-way through on an installation that has
 * them -- so they are reported for a human to resolve and the rest of the
 * migration continues.
 */
if (!indexExists($pdo, 'users', 'uq_users_username')) {
    $dupes = $pdo->query('SELECT username, COUNT(*) AS n FROM users GROUP BY username HAVING n > 1')->fetchAll();
    if ($dupes) {
        echo "\n!! users.username has no unique index and duplicates exist, so it cannot be added yet:\n";
        foreach ($dupes as $d) echo "     {$d['username']} ({$d['n']} accounts)\n";
        echo "   Which account a duplicated name signs in as is undefined until this is resolved.\n";
        echo "   Keep one row per name, then re-run this script.\n\n";
    } else {
        $pdo->exec('ALTER TABLE users ADD UNIQUE KEY uq_users_username (username)');
        echo "Added users.uq_users_username\n";
    }
}

/*
 * Deleting a storage server must not delete anybody's usage history.
 *
 * schema.sql used to declare this foreign key ON DELETE CASCADE while this
 * script created the table without it, so a fresh installation and an upgraded
 * one behaved completely differently: on a fresh one, removing a server row
 * silently wiped every file_metadata row, and since sweep() only ever deletes
 * rows and never re-inserts them, the accounting never recovered. server_id is
 * a fiction anyway -- files always live on the local filesystem via
 * FileService. The constraint is gone from schema.sql; drop it here so
 * installations created before that converge.
 */
$fk = $pdo->query("SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'file_metadata'
      AND CONSTRAINT_TYPE = 'FOREIGN KEY' AND CONSTRAINT_NAME = 'fk_file_metadata_server'")->fetchColumn();
if ($fk) {
    $pdo->exec('ALTER TABLE file_metadata DROP FOREIGN KEY fk_file_metadata_server');
    echo "Dropped file_metadata.fk_file_metadata_server (it cascade-deleted the usage ledger)\n";
}

// Phase 4 removed the predefined account: seeding a known password hash here
// meant every migrated installation carried a working admin/change-me login.
// Administrators are created deliberately instead.
$userCount = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
if ($userCount === 0) {
    echo "No user accounts exist. Create one with: php tools/create-admin.php admin\n";
}

// A fresh install should have usable local storage. Existing server rows are left untouched.
$count = (int)$pdo->query('SELECT COUNT(*) FROM storage_servers')->fetchColumn();
if ($count === 0) {
    $s = $pdo->prepare('INSERT INTO storage_servers (name, type, is_active, is_default, config) VALUES (?, ?, 1, 1, ?)');
    $s->execute(['Local Storage', 'local', json_encode(['path' => 'storage/files'], JSON_UNESCAPED_SLASHES)]);
    echo "Created default local storage server.\n";
}

/*
 * The photos and videos already in the store get their catalogue rows here, so
 * the catalogue covers every file uploaded before it existed -- each with the
 * name it was uploaded under and its upload date where the upload ledger has
 * them, its own name and modification time where it does not. Run again, this
 * only checks: a file whose row is current costs a stat and a lookup.
 * --skip-media leaves it to the background scan, or to php tools/media.php.
 */
if (in_array('--skip-media', array_slice($argv ?? [], 1), true)) {
    echo "Skipped the media catalogue; the background scan fills it in, or run: php tools/media.php\n";
} else {
    try {
        // The ledger's upload times are read as UTC, as the application reads them.
        $pdo->exec("SET time_zone = '+00:00'");
        $files = new CloudHub\Services\FileService($config);
        $media = new CloudHub\Services\Media\MediaLibrary($pdo, $files,
            new CloudHub\Services\ThumbnailService($files, dirname(__DIR__).'/storage/.thumbnails'), dirname(__DIR__));
        echo "Cataloguing the photos and videos in the store...\n";
        $seen = 0;
        $c = $media->catalogueAll(static function () use (&$seen): void {
            if (++$seen % 1000 === 0) echo "  $seen checked\n";
        });
        printf("Media catalogue: %d added, %d updated, %d already current, %d removed.\n", $c['added'], $c['updated'], $c['current'], $c['removed']);
    } catch (Throwable $e) {
        echo 'Could not catalogue the photos and videos now ('.$e->getMessage()."); the background scan will, or run: php tools/media.php\n";
    }
}

echo "Cloud File Hub database migration complete.\n";
