<?php
declare(strict_types=1);

namespace CloudHub\Services\TwoFactor;

/**
 * One-time recovery codes: the way in when the mailbox is out of reach.
 *
 * Sixteen characters from a 31-letter alphabet (lower case and digits, without
 * 0 o 1 i l) -- 79 bits, beyond any brute force of the stored hash, which is why
 * a plain SHA-256 is enough and checking one stays a single indexed lookup.
 *
 * hash() must not change: the hashes of codes people have already saved are in
 * the database.
 */
final class RecoveryCodes
{
    public const COUNT = 10;
    public const LENGTH = 16;
    public const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    /** @return list<string> COUNT distinct codes, normalized */
    public static function generate(): array
    {
        // A list, not array keys: an all-digit code would become an int key.
        $codes = [];
        while (count($codes) < self::COUNT) {
            $code = self::generateOne();
            if (!in_array($code, $codes, true)) $codes[] = $code;
        }
        return $codes;
    }

    public static function generateOne(): string
    {
        $code = '';
        $last = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < self::LENGTH; $i++) $code .= self::ALPHABET[random_int(0, $last)];
        return $code;
    }

    /** As shown once to the person: abcd-efgh-jkmn-pqrs. */
    public static function format(string $normalized): string
    {
        return implode('-', str_split($normalized, 4));
    }

    /** A code as typed -- any case, with or without dashes and spaces -- or null if it cannot be one. */
    public static function normalize(string $input): ?string
    {
        $code = strtolower(preg_replace('/[\s-]+/', '', $input) ?? '');
        return strlen($code) === self::LENGTH && strspn($code, self::ALPHABET) === self::LENGTH ? $code : null;
    }

    /** What is stored: bound to the account, so one account's code is nothing to another. */
    public static function hash(int $userId, string $normalized): string
    {
        return hash('sha256', 'cloudhub-recovery|'.$userId.'|'.$normalized);
    }
}
