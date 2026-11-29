<?php
declare(strict_types=1);

namespace CloudHub\Services\TwoFactor;

/**
 * One emailed code, as the session that asked for it keeps it.
 *
 * It lives in the PHP session, never in the database: a code proves the
 * mailbox to the session it was sent for and to no other, and a copy of the
 * database (a backup, phpMyAdmin left open) holds nothing that brute-forces
 * into a live code. What has to hold across sessions -- how many guesses and
 * emails an account and a client address get per hour -- stays in the database
 * (login_attempts), where an attacker opening fresh sessions cannot reset it.
 *
 * Immutable: a change is a new value written back to the session.
 */
final class Code
{
    public const LENGTH = 6;

    private function __construct(
        /** Where it was sent. A code is only good for the address it went to. */
        public readonly string $email,
        private readonly string $salt,
        private readonly string $hash,
        public readonly int $sentAt,
        public readonly int $expiresAt,
        public readonly int $attempts,
    ) {}

    /**
     * A new code for $email: LENGTH digits, uniformly from the CSPRNG.
     *
     * @return array{0: self, 1: string} the code to keep, and the digits to send
     */
    public static function issue(string $email, int $now, int $ttl): array
    {
        $digits = str_pad((string)random_int(0, 10 ** self::LENGTH - 1), self::LENGTH, '0', STR_PAD_LEFT);
        $salt = bin2hex(random_bytes(16));
        return [new self($email, $salt, self::digest($salt, $digits), $now, $now + $ttl, 0), $digits];
    }

    /** The digits as typed, spaces ignored; null when they cannot be a code. */
    public static function normalize(string $input): ?string
    {
        $digits = preg_replace('/\s+/', '', $input) ?? '';
        return preg_match('/^[0-9]{'.self::LENGTH.'}$/', $digits) === 1 ? $digits : null;
    }

    public function matches(string $digits): bool
    {
        return hash_equals($this->hash, self::digest($this->salt, $digits));
    }

    public function expired(int $now): bool
    {
        return $now >= $this->expiresAt;
    }

    public function expiresIn(int $now): int
    {
        return max(0, $this->expiresAt - $now);
    }

    /** Seconds until another code may be sent in its place. */
    public function resendIn(int $now, int $cooldown): int
    {
        return max(0, $this->sentAt + $cooldown - $now);
    }

    public function withAttempt(): self
    {
        return new self($this->email, $this->salt, $this->hash, $this->sentAt, $this->expiresAt, $this->attempts + 1);
    }

    public function toArray(): array
    {
        return ['email' => $this->email, 'salt' => $this->salt, 'hash' => $this->hash,
            'sentAt' => $this->sentAt, 'expiresAt' => $this->expiresAt, 'attempts' => $this->attempts];
    }

    /** What toArray() stored, or null for anything else -- nothing stored, or a session from an older version. */
    public static function fromArray(mixed $stored): ?self
    {
        if (!is_array($stored)) return null;
        foreach (['email', 'salt', 'hash'] as $key) if (!is_string($stored[$key] ?? null)) return null;
        foreach (['sentAt', 'expiresAt', 'attempts'] as $key) if (!is_int($stored[$key] ?? null)) return null;
        return new self($stored['email'], $stored['salt'], $stored['hash'], $stored['sentAt'], $stored['expiresAt'], $stored['attempts']);
    }

    /**
     * Salted so two sessions' codes never share a stored form. No server
     * secret: what would read this -- the session store -- also holds every
     * signed-in session, so a key here would protect nothing that matters.
     */
    private static function digest(string $salt, string $digits): string
    {
        return hash('sha256', 'cloudhub-two-factor|'.$salt.'|'.$digits);
    }
}
