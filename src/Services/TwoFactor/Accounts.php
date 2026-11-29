<?php
declare(strict_types=1);

namespace CloudHub\Services\TwoFactor;

use PDO;
use PDOException;

/**
 * What the database keeps about an account's two-step verification: whether it
 * is on and since when (users.two_factor_enabled_at), the address codes go to
 * (users.two_factor_email), and its recovery codes.
 *
 * Codes waiting to be entered are not here -- they live in the session that
 * asked for them (see Code). Times are UTC 'Y-m-d H:i:s' written by PHP, never
 * by the database, so SQLite in the tests agrees with MySQL and a test can move
 * the clock.
 */
final class Accounts
{
    /** @var \Closure(): int */
    private \Closure $clock;
    private ?bool $ready = null;

    public function __construct(private readonly PDO $db, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn(): int => time();
    }

    /**
     * Whether a database error means "this database has not been migrated".
     *
     * Only that reads as "nobody has it on": nobody can have turned it on
     * without the columns. Any other error must propagate, or an outage would
     * wave a sign-in through on its password alone.
     */
    public static function missingSchema(PDOException $e): bool
    {
        if (in_array((string)$e->getCode(), ['42S22', '42S02'], true)) return true;
        return (bool)preg_match('/no such (?:column|table)|Unknown column|Base table or view not found/i', $e->getMessage());
    }

    /** Whether the columns and table that changing it needs exist. */
    public function schemaReady(): bool
    {
        if ($this->ready !== null) return $this->ready;
        try {
            $this->db->query('SELECT two_factor_email, two_factor_enabled_at FROM users WHERE 1 = 0');
            $this->db->query('SELECT id FROM two_factor_recovery_codes WHERE 1 = 0');
            return $this->ready = true;
        } catch (PDOException $e) {
            if (!self::missingSchema($e)) throw $e;
            return $this->ready = false;
        }
    }

    /**
     * An account's two-step state, or null when there is no such account.
     *
     * Whether it is on rests on two_factor_enabled_at alone, which databases
     * set up for text-message codes have too. Such a database, not yet given
     * the email column, still asks those accounts for a second step -- which
     * only a recovery code can then answer: a missing column narrows what can
     * be read, never what is required.
     *
     * @return array{enabled: bool, email: ?string, enabledAt: ?int}|null
     */
    public function state(int $userId): ?array
    {
        $row = false;
        foreach (['two_factor_email, two_factor_enabled_at',
                  'NULL AS two_factor_email, two_factor_enabled_at',
                  'NULL AS two_factor_email, NULL AS two_factor_enabled_at'] as $columns) {
            try {
                $stmt = $this->db->prepare("SELECT $columns FROM users WHERE id = ?");
                $stmt->execute([$userId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                break;
            } catch (PDOException $e) {
                if (!self::missingSchema($e)) throw $e;
            }
        }
        if (!$row) return null;
        $email = $row['two_factor_email'];
        $enabledAt = $row['two_factor_enabled_at'];
        $at = is_string($enabledAt) && $enabledAt !== '' ? strtotime($enabledAt.' UTC') : false;
        return [
            'enabled' => $enabledAt !== null,
            'email' => is_string($email) && $email !== '' ? $email : null,
            'enabledAt' => $at === false ? null : $at,
        ];
    }

    /** Whether signing in to this account takes a code as well as the password. */
    public function requiredFor(int $userId): bool
    {
        return (bool)($this->state($userId)['enabled'] ?? false);
    }

    /** @return array<int, true> the accounts that have it on, for the Users screen */
    public function enabledUserIds(): array
    {
        try {
            $ids = $this->db->query('SELECT id FROM users WHERE two_factor_enabled_at IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException $e) {
            if (!self::missingSchema($e)) throw $e;
            return [];
        }
        return array_fill_keys(array_map('intval', $ids ?: []), true);
    }

    /**
     * Send the account's codes to $email, turning it on if it was off. Returns
     * whether this call is the one that turned it on.
     *
     * Off-to-on is a compare-and-set, so of two confirmations racing to turn it
     * on exactly one says it did -- and only that one hands out recovery codes.
     * (MySQL counts rows changed, not matched; this sets a column that was
     * NULL, so the count means what it says.)
     */
    public function enable(int $userId, string $email): bool
    {
        $stmt = $this->db->prepare('UPDATE users SET two_factor_email = ?, two_factor_enabled_at = ? WHERE id = ? AND two_factor_enabled_at IS NULL');
        $stmt->execute([$email, $this->stamp(), $userId]);
        if ($stmt->rowCount() === 1) return true;
        $this->db->prepare('UPDATE users SET two_factor_email = ? WHERE id = ?')->execute([$email, $userId]);
        return false;
    }

    /** Turn it off: the address and the recovery codes go with it. */
    public function disable(int $userId): void
    {
        $this->transaction(function () use ($userId): void {
            $this->db->prepare('UPDATE users SET two_factor_email = NULL, two_factor_enabled_at = NULL WHERE id = ?')->execute([$userId]);
            $this->db->prepare('DELETE FROM two_factor_recovery_codes WHERE user_id = ?')->execute([$userId]);
        });
    }

    /** @param list<string> $hashes every recovery code the account will have from now on */
    public function replaceRecoveryCodes(int $userId, array $hashes): void
    {
        $now = $this->stamp();
        $this->transaction(function () use ($userId, $hashes, $now): void {
            $this->db->prepare('DELETE FROM two_factor_recovery_codes WHERE user_id = ?')->execute([$userId]);
            $insert = $this->db->prepare('INSERT INTO two_factor_recovery_codes (user_id, code_hash, created_at) VALUES (?, ?, ?)');
            foreach ($hashes as $hash) $insert->execute([$userId, $hash, $now]);
        });
    }

    /** Spend the recovery code with this hash. A compare-and-set: true for exactly one caller however many race. */
    public function useRecoveryCode(int $userId, string $hash): bool
    {
        $stmt = $this->db->prepare('UPDATE two_factor_recovery_codes SET used_at = ? WHERE user_id = ? AND code_hash = ? AND used_at IS NULL');
        $stmt->execute([$this->stamp(), $userId, $hash]);
        return $stmt->rowCount() === 1;
    }

    public function recoveryCodesLeft(int $userId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM two_factor_recovery_codes WHERE user_id = ? AND used_at IS NULL');
        $stmt->execute([$userId]);
        return (int)$stmt->fetchColumn();
    }

    private function stamp(): string
    {
        return gmdate('Y-m-d H:i:s', ($this->clock)());
    }

    private function transaction(callable $work): void
    {
        $this->db->beginTransaction();
        try {
            $work();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
