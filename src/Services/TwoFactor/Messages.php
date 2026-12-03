<?php
declare(strict_types=1);

namespace CloudHub\Services\TwoFactor;

use CloudHub\Services\EmailAddress;

/**
 * The emails two-step verification sends: codes, and notices about changes.
 *
 * Each code email says what the code is for, so one nobody asked for stands
 * out. The code is in the body only: a subject shows on a locked phone.
 * Plain text, and never an address in full other than the recipient's own.
 */
final class Messages
{
    public const PURPOSES = ['login', 'disable', 'recovery', 'change', 'new-email'];

    public function __construct(private readonly string $app) {}

    /** MAIL_FROM_NAME as it may appear in a message: one short line, or CloudHub. */
    public static function fromConfig(array $config): self
    {
        $name = trim(mb_substr(preg_replace('/\p{C}+/u', '', (string)($config['mail_from_name'] ?? '')) ?? '', 0, 30));
        return new self($name !== '' ? $name : 'CloudHub');
    }

    /** @return array{0: string, 1: string} subject and body */
    public function code(string $purpose, string $digits, int $ttlSeconds): array
    {
        $app = $this->app;
        [$subject, $what, $warning] = match ($purpose) {
            'login' => ["Your $app sign-in code", "to finish signing in to $app",
                "If you didn't just sign in, someone knows your password: change it, and tell your administrator."],
            'disable' => ["Your $app code to turn off two-step verification", "to turn off two-step verification for your $app account",
                "If you didn't ask for this, change your password, and tell your administrator."],
            'recovery' => ["Your $app code for new recovery codes", "to create new recovery codes for your $app account",
                "If you didn't ask for this, change your password, and tell your administrator."],
            'change' => ["Your $app code to change your sign-in email", "to send your $app sign-in codes to another address",
                "If you didn't ask for this, change your password, and tell your administrator."],
            'new-email' => ["Confirm this address for $app sign-in codes", "to confirm this address for $app two-step verification",
                "If you didn't ask for this, you can ignore this email."],
            default => throw new \InvalidArgumentException('Unknown message purpose'),
        };
        $minutes = intdiv($ttlSeconds + 59, 60);
        $body = "Your code $what:\n\n    $digits\n\nIt expires in $minutes minute".($minutes === 1 ? '' : 's')
            ." and works once. Don't share it with anyone -- $app will never ask you for it.\n\n$warning";
        return [$subject, $body];
    }

    /**
     * A notice to an address about a change it was not asked to approve.
     *
     * @param 'email-changed'|'disabled'|'reset' $what
     * @return array{0: string, 1: string}
     */
    public function notice(string $what, ?string $newEmail = null): array
    {
        $app = $this->app;
        return match ($what) {
            'email-changed' => ["Your $app sign-in codes now go to another address",
                "The address for your $app sign-in codes was just changed"
                .($newEmail !== null ? ' to '.EmailAddress::mask($newEmail) : '')
                .". Codes are no longer sent here.\n\nIf you didn't do this, contact your administrator."],
            'disabled' => ['Two-step verification was turned off',
                "Two-step verification was turned off for your $app account.\n\nIf you didn't do this, contact your administrator."],
            'reset' => ['Two-step verification was turned off by an administrator',
                "An administrator turned off two-step verification for your $app account.\n\nIf you didn't ask for this, contact them."],
            default => throw new \InvalidArgumentException('Unknown notice'),
        };
    }
}
