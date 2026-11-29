<?php
declare(strict_types=1);

namespace CloudHub\Services\TwoFactor;

use CloudHub\Helpers\Http;
use CloudHub\Repositories\UserRepository;
use CloudHub\Services\AuditLog;
use CloudHub\Services\Auth;
use CloudHub\Services\EmailAddress;
use CloudHub\Services\LoginRateLimiter;
use CloudHub\Services\Mail\Mail;
use CloudHub\Services\Mail\MailException;
use CloudHub\Services\Mail\MailSender;
use PDO;

/**
 * Two-step verification by email: after the password, a six-digit code sent to
 * an address the account's owner has proven.
 *
 * Where things live. Everything about a sign-in or a change under way is in
 * this session, and only this session:
 *
 *   two_factor_login        a sign-in whose password was right: {user, username,
 *                           at} from Auth::login(), plus the emailed 'code'
 *   two_factor_action       a change under way: {user, action, email, stage,
 *                           viaRecovery, currentProven, at, code}
 *   two_factor_verified_at  when this session last proved a second factor
 *
 * The database keeps what has to outlive a session -- whether it is on, the
 * address and the recovery codes (Accounts) -- and the hourly limits on guesses
 * and emails per account and per client address (login_attempts, through
 * LoginRateLimiter::claim()). Those limits are what bound someone who has the
 * password, however many sessions they open: by default ten guesses an hour per
 * account, every code they cause landing in the owner's mailbox.
 *
 * Signing in. Auth::login() proves the password and leaves the session waiting,
 * with no user_id, so every route still treats it as signed out.
 * sendSignInCode() emails a code; verifySignIn() checks it, or a recovery code,
 * and only then does Auth::finishSecondFactor() sign the session in.
 *
 * Changing it. Every change needs the password. Turning it on, or moving it to
 * another address, needs the code sent to that address. Turning it off and
 * replacing the recovery codes need the current address (or a recovery code);
 * so does moving it, unless this session proved the current address in the last
 * RECENT_SECONDS -- signing in counts. That lets someone whose mailbox is gone
 * sign in with a recovery code and move to a new address without spending a
 * second one. Without the rule, "change the address, then turn it off" would
 * make the mailbox optional for turning it off.
 *
 * Codes, recovery codes and addresses are never logged; answers, notices and
 * the audit trail show at most a masked address, "k•••@example.com".
 */
final class TwoFactor
{
    public const ACTIONS = ['email', 'disable', 'recovery'];

    /** How long a started change waits for its code before it has to be started again. */
    public const CHANGE_WINDOW = 900;

    /** A second factor proven in this session this recently covers moving to a new address. */
    public const RECENT_SECONDS = 600;

    /** @var \Closure(): int */
    private \Closure $clock;
    private Messages $messages;

    public function __construct(
        private readonly PDO $db,
        private readonly Accounts $accounts,
        private readonly LoginRateLimiter $limiter,
        private readonly ?MailSender $mailer,
        private readonly array $config,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn(): int => time();
        $this->messages = Messages::fromConfig($config);
    }

    /**
     * What GET /api/users/me/two-factor answers: the account's settings, and
     * what this server can do. An administrator also gets mailProblem while
     * email is off: which setting is at fault, never its value, so the reason
     * is on the screen rather than only in a log on the server.
     */
    public function overview(int $userId): array
    {
        $ready = $this->accounts->schemaReady();
        $state = $ready ? $this->accounts->state($userId) : null;
        $enabled = (bool)($state['enabled'] ?? false);
        $problem = $this->mailProblemForAdmin();
        return ($problem !== null ? ['mailProblem' => $problem] : []) + [
            'available' => $ready && $this->mailer !== null,
            'schemaReady' => $ready,
            'emailAvailable' => $this->mailer !== null,
            'enabled' => $enabled,
            'emailHint' => $enabled && $state['email'] !== null ? EmailAddress::mask($state['email']) : null,
            'enabledAt' => $enabled && $state['enabledAt'] !== null ? gmdate('c', $state['enabledAt']) : null,
            'recoveryCodesLeft' => $enabled ? $this->accounts->recoveryCodesLeft($userId) : 0,
            'codeLength' => Code::LENGTH,
        ];
    }

    /* ---- signing in ----------------------------------------------------------- */

    /**
     * What a client needs for the code step, straight after Auth::login() left
     * this session waiting. Nothing is emailed until the client asks, so one
     * that cannot take a code never costs a message.
     */
    public function beginSignIn(): array
    {
        [, , $state] = $this->pendingSignIn();
        return $this->signInInfo($state, null);
    }

    /** The code step for /api/auth/status while a sign-in waits, so a reload lands back on it; null otherwise. */
    public function signInStatus(): ?array
    {
        try {
            [, , $state] = $this->pendingSignIn();
        } catch (TwoFactorError) {
            return null;
        }
        return $this->signInInfo($state, Code::fromArray($_SESSION['two_factor_login']['code'] ?? null));
    }

    /** Email a code for the sign-in waiting in this session. */
    public function sendSignInCode(): array
    {
        [$userId, $actor, $state] = $this->pendingSignIn();
        // On, with no address: turned on when codes went by text message. Only
        // a recovery code -- or an administrator -- gets it in.
        if ($state['email'] === null) throw TwoFactorError::noEmailAddress();
        return $this->deliver($_SESSION['two_factor_login'], $userId, $state['email'], 'login', $actor);
    }

    /**
     * Check the code, or a recovery code, for the sign-in waiting in this
     * session, and sign it in.
     *
     * @return array{user: array, method: string, recoveryCodesLeft: ?int}
     */
    public function verifySignIn(?string $code, ?string $recoveryCode): array
    {
        [$userId, $actor, $state] = $this->pendingSignIn();
        $method = $recoveryCode !== null ? 'recovery' : 'email';
        try {
            $this->prove($_SESSION['two_factor_login'], $userId, $state['email'], $code, $recoveryCode, true);
        } catch (TwoFactorError $e) {
            AuditLog::write($this->db, 'auth.two_factor', $e->countsAsFailure ? 'failure' : 'refused',
                ['method' => $method, 'reason' => $e->errorCode], $actor);
            throw $e;
        }
        // Null for an account disabled while it waited: the code is spent and
        // nobody is signed in.
        $user = Auth::finishSecondFactor($this->db, $this->now()) ?? throw TwoFactorError::signInExpired();
        return [
            'user' => $user,
            'method' => $method,
            'recoveryCodesLeft' => $method === 'recovery' ? $this->accounts->recoveryCodesLeft($userId) : null,
        ];
    }

    /** Give up the sign-in waiting in this session; its code goes with it. */
    public function cancelSignIn(): void
    {
        Auth::abandonSecondFactor();
    }

    /**
     * The sign-in waiting in this session: its account, who that is for the
     * audit trail (the session has no user_id yet), and the account's state.
     *
     * @return array{0: int, 1: array{id: int, username: string}, 2: array{enabled: bool, email: ?string, enabledAt: ?int}}
     */
    private function pendingSignIn(): array
    {
        $pending = Auth::pendingSecondFactor() ?? throw TwoFactorError::signInExpired();
        $userId = (int)$pending['user'];
        $state = $this->accounts->state($userId);
        if ($state === null || !$state['enabled']) {
            // Deleted, or reset by an administrator while this sign-in waited:
            // the password alone decides now, so it is asked for again.
            Auth::abandonSecondFactor();
            throw TwoFactorError::signInExpired();
        }
        return [$userId, ['id' => $userId, 'username' => (string)($pending['username'] ?? '')], $state];
    }

    private function signInInfo(array $state, ?Code $code): array
    {
        $now = $this->now();
        // A code sent to an address the account no longer uses is as good as none.
        if ($code !== null && ($state['email'] === null || strcasecmp($code->email, $state['email']) !== 0)) $code = null;
        return [
            'method' => 'email',
            'emailHint' => $state['email'] !== null ? EmailAddress::mask($state['email']) : null,
            'codeLength' => Code::LENGTH,
            'emailAvailable' => $this->mailer !== null && $state['email'] !== null,
            'codeSent' => $code !== null,
            'resendIn' => $code?->resendIn($now, $this->resendSeconds()) ?? 0,
            'expiresIn' => $code?->expiresIn($now),
        ];
    }

    /* ---- changing it ----------------------------------------------------------- */

    /**
     * Start a change: 'email' turns it on or moves it to a new address,
     * 'disable' turns it off, 'recovery' replaces the recovery codes. Replaces
     * any change already under way in this session.
     *
     * $method 'recovery' means the current address will be answered with a
     * recovery code, so nothing is sent to it: the way through for someone
     * whose mailbox is out of reach.
     */
    public function startChange(int $userId, string $username, string $action, string $password, ?string $emailInput, string $method = 'email'): array
    {
        if (!in_array($action, self::ACTIONS, true)) throw TwoFactorError::unknownAction();
        if (!$this->accounts->schemaReady()) throw TwoFactorError::notMigrated();
        $this->reauthenticate($userId, $username, $password);
        $state = $this->accounts->state($userId) ?? throw TwoFactorError::noPendingChange();

        $email = null;
        if ($action === 'email') {
            $email = EmailAddress::normalize((string)$emailInput) ?? throw TwoFactorError::emailInvalid();
            if ($state['enabled'] && $state['email'] !== null && strcasecmp($state['email'], $email) === 0) throw TwoFactorError::sameEmail();
            // An address nobody can email cannot be proven, so it cannot be set.
            if ($this->mailer === null) throw TwoFactorError::emailNotConfigured($this->mailProblemForAdmin());
        } elseif (!$state['enabled']) {
            throw TwoFactorError::notEnabled();
        }

        $proveCurrent = $state['enabled'] && ($action !== 'email' || !$this->recentlyVerified());
        $_SESSION['two_factor_action'] = [
            'user' => $userId,
            'action' => $action,
            'email' => $email,
            'stage' => $proveCurrent ? 'current' : 'new',
            'viaRecovery' => $proveCurrent && $method === 'recovery',
            // Whether the current address counts as proven for this change:
            // once it has been, or when this session proved it a moment ago.
            'currentProven' => $state['enabled'] && !$proveCurrent,
            'at' => $this->now(),
            'code' => null,
        ];
        return $this->openStage($userId, $state);
    }

    /** Email the code for the change under way again (also the way back from "use a recovery code"). */
    public function resendChange(int $userId): array
    {
        $flow = $this->pendingChange($userId);
        $state = $this->accounts->state($userId) ?? throw TwoFactorError::noPendingChange();
        [$target, $purpose] = $this->stageTarget($flow, $state);
        if ($target === null) throw TwoFactorError::noEmailAddress();
        $_SESSION['two_factor_action']['viaRecovery'] = false;
        return array_merge($this->stageInfo($flow, $target), $this->deliver($_SESSION['two_factor_action'], $userId, $target, $purpose));
    }

    /**
     * Check the code for the stage the change has reached and carry the change
     * out -- or, when the current address has just been proven for a new one,
     * go on to proving the new one ('done' false).
     */
    public function confirmChange(int $userId, ?string $code, ?string $recoveryCode): array
    {
        $flow = $this->pendingChange($userId);
        $state = $this->accounts->state($userId) ?? throw TwoFactorError::noPendingChange();
        [$target] = $this->stageTarget($flow, $state);
        $current = $flow['stage'] === 'current';
        try {
            $this->prove($_SESSION['two_factor_action'], $userId, $target, $code, $recoveryCode, $current);
        } catch (TwoFactorError $e) {
            AuditLog::write($this->db, 'two_factor.'.$flow['action'], $e->countsAsFailure ? 'failure' : 'refused',
                ['stage' => $flow['stage'], 'method' => $recoveryCode !== null ? 'recovery' : 'email', 'reason' => $e->errorCode]);
            throw $e;
        }

        if ($current) {
            // The current address, or a recovery code, has just been proven here.
            $_SESSION['two_factor_verified_at'] = $this->now();
            if ($flow['action'] === 'email') {
                $_SESSION['two_factor_action'] = ['stage' => 'new', 'viaRecovery' => false, 'currentProven' => true, 'code' => null]
                    + $_SESSION['two_factor_action'];
                return ['done' => false] + $this->openStage($userId, $state);
            }
        }
        unset($_SESSION['two_factor_action']);
        return ['done' => true] + $this->apply($userId, $flow);
    }

    /** Abandon the change under way, if any; its code goes with it. */
    public function cancelChange(): void
    {
        unset($_SESSION['two_factor_action']);
    }

    /**
     * An administrator turns it off for someone who has lost both their mailbox
     * and their recovery codes. The administrator's own password is asked for
     * first, and the owner's address is told, so a reset nobody asked for does
     * not go unnoticed.
     */
    public function adminReset(int $adminId, string $adminUsername, string $password, int $targetId): array
    {
        if (!$this->accounts->schemaReady()) throw TwoFactorError::notMigrated();
        $this->reauthenticate($adminId, $adminUsername, $password);
        $state = $this->accounts->state($targetId) ?? throw new \RuntimeException('Account not found', 404);
        if (!$state['enabled']) throw TwoFactorError::notEnabled();
        $this->accounts->disable($targetId);
        if ($state['email'] !== null) $this->notify($state['email'], 'reset');
        return ['emailHint' => $state['email'] !== null ? EmailAddress::mask($state['email']) : null];
    }

    /** The change under way in this session for this account, or TWO_FACTOR_NO_PENDING_CHANGE. */
    private function pendingChange(int $userId): array
    {
        $flow = $_SESSION['two_factor_action'] ?? null;
        $valid = is_array($flow)
            && ($flow['user'] ?? null) === $userId
            && in_array($flow['action'] ?? null, self::ACTIONS, true)
            && in_array($flow['stage'] ?? null, ['current', 'new'], true)
            && ($flow['action'] !== 'email' || is_string($flow['email'] ?? null))
            && is_int($flow['at'] ?? null)
            && $this->now() - $flow['at'] <= self::CHANGE_WINDOW;
        if (!$valid) {
            unset($_SESSION['two_factor_action']);
            throw TwoFactorError::noPendingChange();
        }
        return $flow + ['email' => null, 'viaRecovery' => false, 'currentProven' => false, 'code' => null];
    }

    /**
     * Email the code for the stage the change has reached -- unless a recovery
     * code will answer it. An email that cannot go out is reported in the
     * answer rather than thrown: the change is under way, and the code can be
     * asked for again or answered with a recovery code.
     */
    private function openStage(int $userId, array $state): array
    {
        $flow = $_SESSION['two_factor_action'];
        [$target, $purpose] = $this->stageTarget($flow, $state);
        $info = $this->stageInfo($flow, $target);
        if ($flow['viaRecovery']) return $info;
        // The current stage of an account on with no address: a recovery code answers it.
        if ($target === null) return $info + ['error' => TwoFactorError::noEmailAddress()->asProblem()];
        try {
            return array_merge($info, $this->deliver($_SESSION['two_factor_action'], $userId, $target, $purpose));
        } catch (TwoFactorError $e) {
            return $info + ['error' => $e->asProblem()];
        }
    }

    /** @return array{0: ?string, 1: string} where this stage's code goes, and what its email says it is for */
    private function stageTarget(array $flow, array $state): array
    {
        if ($flow['stage'] === 'new') return [$flow['email'], 'new-email'];
        return [$state['email'], $flow['action'] === 'email' ? 'change' : $flow['action']];
    }

    private function stageInfo(array $flow, ?string $target): array
    {
        return [
            'action' => $flow['action'],
            'stage' => $flow['stage'],
            'emailHint' => $target !== null ? EmailAddress::mask($target) : null,
            'codeLength' => Code::LENGTH,
            'recoveryAllowed' => $flow['stage'] === 'current',
            'sent' => false,
            'resendIn' => 0,
            'expiresIn' => null,
        ];
    }

    /** Carry out a change whose codes have all been proven. */
    private function apply(int $userId, array $flow): array
    {
        $before = $this->accounts->state($userId) ?? throw TwoFactorError::noPendingChange();
        if ($flow['action'] === 'email') {
            // Turned on in another session since this change began, without
            // this one proving that address: start again, which will ask for it.
            if ($before['enabled'] && !$flow['currentProven']) throw TwoFactorError::noPendingChange();
            $email = (string)$flow['email'];
            $turnedOn = $this->accounts->enable($userId, $email);
            // This session has just proven the address the account now uses.
            $_SESSION['two_factor_verified_at'] = $this->now();
            $codes = $turnedOn ? $this->issueRecoveryCodes($userId) : null;
            AuditLog::write($this->db, $turnedOn ? 'two_factor.enable' : 'two_factor.email_change', 'success',
                ['emailHint' => EmailAddress::mask($email)]);
            if (!$turnedOn && $before['email'] !== null && strcasecmp($before['email'], $email) !== 0) {
                $this->notify($before['email'], 'email-changed', $email);
            }
            return ['enabled' => true, 'emailHint' => EmailAddress::mask($email), 'recoveryCodes' => $codes,
                'recoveryCodesLeft' => $this->accounts->recoveryCodesLeft($userId)];
        }
        // Turned off in another session meanwhile: nothing left to turn off or renew.
        if (!$before['enabled']) throw TwoFactorError::notEnabled();
        if ($flow['action'] === 'disable') {
            $this->accounts->disable($userId);
            AuditLog::write($this->db, 'two_factor.disable', 'success');
            if ($before['email'] !== null) $this->notify($before['email'], 'disabled');
            return ['enabled' => false];
        }
        $codes = $this->issueRecoveryCodes($userId);
        AuditLog::write($this->db, 'two_factor.recovery_codes', 'success');
        return ['enabled' => true, 'recoveryCodes' => $codes, 'recoveryCodesLeft' => count($codes)];
    }

    private function recentlyVerified(): bool
    {
        $at = (int)($_SESSION['two_factor_verified_at'] ?? 0);
        return $at > 0 && $this->now() - $at <= self::RECENT_SECONDS;
    }

    /**
     * The account's password, asked for again before any change. Wrong
     * guesses count against the same limits as signing in, so a borrowed
     * session cannot be used to guess it here instead.
     */
    private function reauthenticate(int $userId, string $username, string $password): void
    {
        $this->limiter->assertAllowed($username);
        if (!(new UserRepository($this->db))->verifyPassword($userId, $password)) {
            $this->limiter->recordFailure($username);
            AuditLog::write($this->db, 'two_factor.reauth', 'failure');
            throw TwoFactorError::wrongPassword();
        }
    }

    /* ---- codes ------------------------------------------------------------------ */

    /**
     * Email a fresh code to $email and keep it in $flow['code'], replacing the
     * last one.
     *
     * In this order: the resend cooldown (requests on one session are
     * serialized by its lock, so a double-click sends one message); a slot from
     * each hourly limit, per account, per address and per client address; then
     * the code, kept before it is sent, since a timeout can follow a message
     * the server did accept. A server that refused the address sent nothing and
     * gets its slots back; an outage keeps them. Either way the code is the
     * only way on: a failed email never lets anyone past it.
     */
    private function deliver(array &$flow, int $userId, string $email, string $purpose, ?array $actor = null): array
    {
        if ($this->mailer === null) throw TwoFactorError::emailNotConfigured($this->mailProblemForAdmin());
        $now = $this->now();
        $wait = Code::fromArray($flow['code'] ?? null)?->resendIn($now, $this->resendSeconds()) ?? 0;
        if ($wait > 0) throw TwoFactorError::resendCooldown($wait);

        $perHour = $this->setting('two_factor_email_per_hour', 5, 1, 100);
        $slots = $this->claim([
            ['email_user', (string)$userId, $perHour],
            // Mail servers treat the local part as case-blind, so the limit does too.
            ['email_address', strtolower($email), $perHour],
            ['email_ip', $this->limiter->clientIp(), $this->setting('two_factor_email_ip_per_hour', 20, 1, 1000)],
        ], function (string $scope, int $retryAfter) use ($purpose, $actor): TwoFactorError {
            AuditLog::write($this->db, 'two_factor.email', 'blocked', ['purpose' => $purpose, 'limit' => $scope], $actor);
            return TwoFactorError::emailLimit($retryAfter);
        });

        [$code, $digits] = Code::issue($email, $now, $this->ttl());
        $flow['code'] = $code->toArray();
        [$subject, $body] = $this->messages->code($purpose, $digits, $this->ttl());
        try {
            $this->mailer->send($email, $subject, $body);
        } catch (MailException $e) {
            if ($e->kind !== MailException::UNAVAILABLE) $this->release($slots);
            error_log('['.Http::requestId().'] two-step code not sent: '.$e->getMessage());
            AuditLog::write($this->db, 'two_factor.email', 'failure',
                ['purpose' => $purpose, 'provider' => $this->mailer->name(), 'kind' => $e->kind], $actor);
            throw TwoFactorError::fromMail($e, $this->resendSeconds(), $purpose === 'new-email', $this->isAdmin() ? Mail::explain($e) : null);
        }
        AuditLog::write($this->db, 'two_factor.email', 'success',
            ['purpose' => $purpose, 'provider' => $this->mailer->name(), 'emailHint' => EmailAddress::mask($email)], $actor);
        return ['sent' => true, 'emailHint' => EmailAddress::mask($email), 'expiresIn' => $this->ttl(),
            'resendIn' => $this->resendSeconds(), 'codeLength' => Code::LENGTH];
    }

    /**
     * Check a second factor: the code in $flow['code'], which must have gone to
     * $email, or a recovery code. Spends what it is given -- an attempt on the
     * code, the recovery code -- and throws TwoFactorError when it does not hold.
     *
     * A guess takes a slot from the hourly failure limits before anything is
     * compared, and gives it back only when it was right. So while a limit is
     * reached the right code is refused like any other, and the lock cannot be
     * used to tell right from wrong. What is not a guess at all -- a malformed,
     * expired or used-up code -- is refused before a slot is taken.
     */
    private function prove(array &$flow, int $userId, ?string $email, ?string $code, ?string $recoveryCode, bool $recoveryAllowed): void
    {
        if ($recoveryCode !== null) {
            if (!$recoveryAllowed) throw TwoFactorError::recoveryNotAllowed();
            $normalized = RecoveryCodes::normalize($recoveryCode) ?? throw TwoFactorError::malformedRecoveryCode();
            $slots = $this->claimGuess($userId);
            // A compare-and-set in the database: of two racing requests, one spends it.
            if (!$this->accounts->useRecoveryCode($userId, RecoveryCodes::hash($userId, $normalized))) throw TwoFactorError::recoveryWrong();
            $this->release($slots);
            return;
        }

        $digits = Code::normalize((string)$code) ?? throw TwoFactorError::malformedCode();
        $pending = Code::fromArray($flow['code'] ?? null) ?? throw TwoFactorError::noCodeSent();
        // Expired, or sent to an address this step no longer asks about.
        if ($pending->expired($this->now()) || $email === null || strcasecmp($pending->email, $email) !== 0) throw TwoFactorError::codeExpired();
        if ($pending->attempts >= $this->maxAttempts()) throw TwoFactorError::codeExhausted();

        $slots = $this->claimGuess($userId);
        // Counted before it is compared.
        $pending = $pending->withAttempt();
        $flow['code'] = $pending->toArray();
        if (!$pending->matches($digits)) throw TwoFactorError::codeWrong(max(0, $this->maxAttempts() - $pending->attempts));
        unset($flow['code']);
        $this->release($slots);
    }

    /** @return list<int> */
    private function claimGuess(int $userId): array
    {
        return $this->claim([
            ['verify_user', (string)$userId, $this->setting('two_factor_failures_per_hour', 10, 1, 100)],
            ['verify_ip', $this->limiter->clientIp(), $this->setting('two_factor_ip_failures_per_hour', 30, 1, 1000)],
        ], static fn(string $scope, int $retryAfter): TwoFactorError => TwoFactorError::locked($retryAfter));
    }

    /**
     * A slot from each of these hourly limits, or none at all: a refusal, or a
     * database that cannot take one, gives back what was already taken.
     *
     * @param list<array{0: string, 1: string, 2: int}> $limits scope, value, how many per hour
     * @param \Closure(string, int): TwoFactorError $refuse the error for the limit that was reached
     * @return list<int>
     */
    private function claim(array $limits, \Closure $refuse): array
    {
        $slots = [];
        try {
            foreach ($limits as [$scope, $value, $max]) {
                $slot = $this->limiter->claim($scope, $value, $max, 3600);
                if ($slot === null) throw $refuse($scope, $this->limiter->retryAfter($scope, $value, $max, 3600));
                $slots[] = $slot;
            }
        } catch (\Throwable $e) {
            $this->release($slots);
            throw $e;
        }
        return $slots;
    }

    /** @param list<int> $slots */
    private function release(array $slots): void
    {
        foreach ($slots as $slot) $this->limiter->release($slot);
    }

    /** @return list<string> the new codes, formatted to be shown once */
    private function issueRecoveryCodes(int $userId): array
    {
        $codes = RecoveryCodes::generate();
        $this->accounts->replaceRecoveryCodes($userId, array_map(static fn(string $c): string => RecoveryCodes::hash($userId, $c), $codes));
        return array_map([RecoveryCodes::class, 'format'], $codes);
    }

    /** Tell an address about a change it was not asked to approve. Best effort. */
    private function notify(string $email, string $what, ?string $newEmail = null): void
    {
        if ($this->mailer === null) return;
        [$subject, $body] = $this->messages->notice($what, $newEmail);
        try {
            $this->mailer->send($email, $subject, $body);
        } catch (MailException $e) {
            error_log('['.Http::requestId().'] two-step notice not sent: '.$e->getMessage());
        }
    }

    /**
     * Signed in as an administrator: told which setting keeps email off, and
     * where a send failed, as the log is. Nobody else is: a session waiting
     * for its code is not signed in, so it is never told either.
     */
    private function isAdmin(): bool
    {
        return (Auth::user()['role'] ?? null) === 'admin';
    }

    private function mailProblemForAdmin(): ?string
    {
        if ($this->mailer !== null || !$this->isAdmin()) return null;
        return Mail::diagnose($this->config, (array)($this->config['env_repeated'] ?? [])) ?? 'Email is off.';
    }

    /* ---- settings -------------------------------------------------------------- */

    private function now(): int
    {
        return ($this->clock)();
    }

    private function ttl(): int
    {
        return $this->setting('two_factor_code_ttl_seconds', 300, 60, 900);
    }

    private function maxAttempts(): int
    {
        return $this->setting('two_factor_max_attempts', 5, 1, 10);
    }

    private function resendSeconds(): int
    {
        return $this->setting('two_factor_resend_seconds', 60, 30, 900);
    }

    private function setting(string $key, int $default, int $min, int $max): int
    {
        $value = (int)($this->config[$key] ?? $default);
        return max($min, min($max, $value > 0 ? $value : $default));
    }
}
