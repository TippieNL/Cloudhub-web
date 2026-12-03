<?php
declare(strict_types=1);

/**
 * Two-step verification by email, exercised in one process.
 *
 * Runs against SQLite with the tables taken from database/schema.sql, so a
 * column the code writes and the schema lacks fails here, with a clock the
 * test moves and a mailer that records instead of sending. Auth's sign-in runs
 * for real against a PHP session in files, which is where codes now wait.
 *
 * The SMTP client has its own checks (phase57_mail_test.php). What only a
 * deployment has -- MariaDB, HTTP, cookies, CSRF, racing requests on one
 * session, an SMTP server over the network -- is covered by
 * tests/http/two_factor_run.php.
 *
 * Every session operation runs before anything is printed: PHP will not start
 * or regenerate a session once output has gone, so results are collected and
 * reported at the end.
 */
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CloudHub\\')) return;
    $file = dirname(__DIR__).'/src/'.str_replace('\\', '/', substr($class, 9)).'.php';
    if (is_file($file)) require $file;
});

use CloudHub\Repositories\UserRepository;
use CloudHub\Services\Auth;
use CloudHub\Services\LoginRateLimiter;
use CloudHub\Services\Mail\Mail;
use CloudHub\Services\Mail\MailException;
use CloudHub\Services\Mail\MailSender;
use CloudHub\Services\Mail\SmtpConnection;
use CloudHub\Services\TwoFactor\Accounts;
use CloudHub\Services\TwoFactor\Code;
use CloudHub\Services\TwoFactor\Messages;
use CloudHub\Services\TwoFactor\RecoveryCodes;
use CloudHub\Services\TwoFactor\TwoFactor;
use CloudHub\Services\TwoFactor\TwoFactorError;

$root = dirname(__DIR__);
$scratch = sys_get_temp_dir().'/cloudhub-p54-'.bin2hex(random_bytes(5));
mkdir($scratch.'/sessions', 0775, true);
// Mail failures and audit problems are logged, not thrown: keep them out of
// the output, and read them back to prove no code or address is in them.
$errorLog = $scratch.'/error.log';
ini_set('error_log', $errorLog);
ini_set('session.save_path', $scratch.'/sessions');
ini_set('session.use_cookies', '0');
ini_set('session.use_only_cookies', '0');
ini_set('session.use_strict_mode', '0');
ini_set('session.cache_limiter', '');
session_start();

$checks = [];

/** The error code a call is refused with, 'HTTP<status>' for anything else, null when it goes through. */
function refusal(callable $fn): ?string
{
    try { $fn(); return null; }
    catch (TwoFactorError $e) { return $e->errorCode; }
    catch (RuntimeException $e) { return 'HTTP'.$e->getCode(); }
}

/** The TwoFactorError a call is refused with, or null. */
function refused(callable $fn): ?TwoFactorError
{
    try { $fn(); return null; } catch (TwoFactorError $e) { return $e; }
}

final class FakeMailer implements MailSender
{
    /** @var list<array{to:string,subject:string,body:string}> */
    public array $sent = [];
    public ?MailException $fail = null;
    public function send(string $to, string $subject, string $body): string
    {
        if ($this->fail !== null) throw $this->fail;
        $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
        return 'fake-'.count($this->sent).'@example.com';
    }
    public function name(): string { return 'fake'; }
    public function lastCode(): string
    {
        $last = end($this->sent);
        return $last !== false && preg_match('/^    (\d{6})$/m', $last['body'], $m) ? $m[1] : '';
    }
}

/** An SMTP server that answers from a script, for the one end-to-end check. */
final class ScriptedSmtp implements SmtpConnection
{
    public array $commands = [];
    public string $data = '';
    public function __construct(private array $replies) {}
    public function open(string $host, int $port, bool $implicitTls, int $timeoutSeconds): void {}
    public function enableTls(): void { $this->commands[] = '[tls]'; }
    public function writeLine(string $line): void { $this->commands[] = $line; }
    public function writeRaw(string $data): void { $this->data .= $data; }
    public function readLine(): string
    {
        if ($this->replies === []) throw new MailException(MailException::UNAVAILABLE, 'smtp: no answer');
        return array_shift($this->replies);
    }
    public function close(): void {}
}

// --- the database ------------------------------------------------------------------

$schema = (string)file_get_contents($root.'/database/schema.sql');
function sqlite_table(string $schema, string $table): string
{
    if (!preg_match('/CREATE TABLE IF NOT EXISTS '.$table.' \((.*?)\) ENGINE=[^;]*;/s', $schema, $m)) return '';
    $body = preg_replace([
        '/\b(?:BIG)?INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY/', '/ENUM\([^)]*\)/', '/\bUNSIGNED\b/',
        '/UNIQUE KEY \w+\s*\(/', '/ON UPDATE CURRENT_TIMESTAMP/',
    ], ['INTEGER PRIMARY KEY AUTOINCREMENT', 'TEXT', '', 'UNIQUE(', ''], $m[1]) ?? '';
    $lines = array_values(array_filter(array_map('rtrim', preg_split('/\R/', $body) ?: []),
        static fn(string $l): bool => trim($l) !== '' && !str_starts_with(trim($l), '--') && !str_starts_with(trim($l), 'INDEX ')));
    if ($lines) $lines[count($lines) - 1] = rtrim($lines[count($lines) - 1], ',');
    return 'CREATE TABLE '.$table.' ('.implode("\n", $lines).')';
}
$tables = ['users', 'login_attempts', 'security_events', 'two_factor_recovery_codes'];
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->sqliteCreateFunction('UTC_TIMESTAMP', static fn(): string => gmdate('Y-m-d H:i:s'), 0);
foreach ($tables as $table) {
    $ddl = sqlite_table($schema, $table);
    $checks["schema.sql defines $table"] = $ddl !== '';
    if ($ddl !== '') $db->exec($ddl);
}
$checks['and no table for codes: they wait in the session'] = sqlite_table($schema, 'two_factor_challenges') === '';
$hash = static fn(string $p): string => password_hash($p, PASSWORD_BCRYPT, ['cost' => 4]);
$addUser = $db->prepare('INSERT INTO users (id, username, password_hash, is_active, role) VALUES (?, ?, ?, ?, ?)');
foreach ([[1, 'alice', 'alice-pass-1234', 1, 'editor'], [2, 'bob', 'bob-pass-12345', 1, 'viewer'],
          [3, 'admin', 'admin-pass-1234', 1, 'admin'], [4, 'carol', 'carol-pass-1234', 1, 'editor'],
          [5, 'dave', 'dave-pass-12345', 1, 'viewer']] as $u) {
    $addUser->execute([$u[0], $u[1], $hash($u[2]), $u[3], $u[4]]);
}

$now = time();
$clock = static function () use (&$now): int { return $now; };
$config = [
    'app_url' => 'https://cloud.example.com', 'app_env' => 'production', 'mail_from_name' => 'CloudHub', 'rate_limit_secret' => 'r',
    'two_factor_code_ttl_seconds' => 300, 'two_factor_max_attempts' => 5, 'two_factor_resend_seconds' => 60,
    'two_factor_email_per_hour' => 5, 'two_factor_email_ip_per_hour' => 20,
    'two_factor_failures_per_hour' => 10, 'two_factor_ip_failures_per_hour' => 30,
    'login_rate_window_seconds' => 900, 'login_rate_user_attempts' => 5, 'login_rate_ip_attempts' => 20,
];
$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
$accounts = new Accounts($db, $clock);
$limiter = new LoginRateLimiter($db, $config, $clock);
$mail = new FakeMailer();
$tf = new TwoFactor($db, $accounts, $limiter, $mail, $config, $clock);
$resetThrottles = static function () use ($db): void { $db->exec('DELETE FROM login_attempts'); };
$signOut = static function (): void { $_SESSION = []; };
$count = static fn(string $sql): int => (int)$db->query($sql)->fetchColumn();
// Everything the database holds, to prove no code is ever in it.
$dump = static function () use ($db, $tables): string {
    $all = [];
    foreach ($tables as $t) $all[$t] = $db->query("SELECT * FROM $t")->fetchAll();
    return (string)json_encode($all);
};
$mentionsCode = static fn(string $text, string $code): bool => $code !== '' && preg_match('/(?<![0-9a-f])'.$code.'(?![0-9a-f])/i', $text) === 1;
// Every address used below, to prove none is ever written down in full.
$addresses = ['alice@example.com', 'alice.new@example.com', 'bob@example.org', 'bob.new@example.org', 'bob.third@example.org',
    'bob.fourth@example.org', 'carol@example.net', 'carol.race@example.net', 'dave@example.com'];

// A scenario that throws must still fail by name: results are printed only at
// the end, so an uncaught exception would otherwise end the run with nothing
// said about which property broke.
try {

// --- codes -------------------------------------------------------------------------

$issued = array_map(static fn(): array => Code::issue('kevin@example.com', 1000, 300), range(1, 400));
$digits = array_column($issued, 1);
$checks['codes are six digits, leading zeros kept'] = count(array_filter($digits, static fn(string $c): bool => preg_match('/^\d{6}$/', $c) === 1)) === 400;
$checks['and do not repeat in a run of 400'] = count(array_unique($digits)) >= 399;
$checks['codes come from the CSPRNG'] = str_contains((string)file_get_contents($root.'/src/Services/TwoFactor/Code.php'), 'random_int(0, 10 ** self::LENGTH - 1)');
[$one, $oneDigits] = $issued[0];
$checks['a code matches its own digits and no others'] = $one->matches($oneDigits) && !$one->matches($oneDigits === '000000' ? '000001' : '000000');
$stored = $one->toArray();
$checks['what is kept is a salted hash, never the digits'] = !str_contains((string)json_encode($stored), '"'.$oneDigits.'"')
    && $stored['hash'] !== hash('sha256', $oneDigits) && strlen($stored['salt']) === 32;
[$same] = Code::issue('kevin@example.com', 1000, 300);
$checks['so two codes never share a stored form'] = $same->toArray()['hash'] !== $stored['hash'];
$checks['it is stored and read back whole'] = Code::fromArray($stored)?->matches($oneDigits) === true && Code::fromArray($stored)->toArray() === $stored;
$checks['anything else reads as no code: nothing, junk, or an older session\'s challenge id'] = Code::fromArray(null) === null
    && Code::fromArray(['challenge' => str_repeat('a', 32)]) === null && Code::fromArray(['sentAt' => '1'] + $stored) === null;
$checks['it expires at its time, not a second later'] = !$one->expired(1299) && $one->expired(1300) && $one->expiresIn(1100) === 200 && $one->expiresIn(2000) === 0;
$checks['and says how long until another may be sent'] = $one->resendIn(1030, 60) === 30 && $one->resendIn(1060, 60) === 0;
$tried = $one->withAttempt();
$checks['an attempt is a new value; the old one is unchanged'] = $tried->attempts === 1 && $one->attempts === 0 && $tried->matches($oneDigits);
$checks['typed with spaces it is read; anything but six digits is not'] = Code::normalize(' 12 34 56 ') === '123456'
    && Code::normalize('12a456') === null && Code::normalize('12345') === null && Code::normalize('1234567') === null;

// --- recovery codes -------------------------------------------------------------------

$recovery = RecoveryCodes::generateOne();
$checks['recovery codes are 16 unambiguous characters'] = preg_match('/^[abcdefghjkmnpqrstuvwxyz23456789]{16}$/', $recovery) === 1;
$batch = RecoveryCodes::generate();
$checks['ten at a time, all different'] = count($batch) === 10 && count(array_unique($batch)) === 10 && array_is_list($batch);
$checks['shown in groups of four'] = preg_match('/^[a-z2-9]{4}-[a-z2-9]{4}-[a-z2-9]{4}-[a-z2-9]{4}$/', RecoveryCodes::format($recovery)) === 1;
$checks['typed in any case, with or without dashes'] = RecoveryCodes::normalize(strtoupper(implode(' ', str_split($recovery, 4)))) === $recovery
    && RecoveryCodes::normalize('not-a-code') === null && RecoveryCodes::normalize(str_repeat('0', 16)) === null;
$checks['stored as a hash bound to its account'] = RecoveryCodes::hash(1, $recovery) !== RecoveryCodes::hash(2, $recovery)
    && strlen(RecoveryCodes::hash(1, $recovery)) === 64;
$checks['exactly as before, so codes already saved keep working'] = RecoveryCodes::hash(7, 'abcdefghjkmnpqrs') === hash('sha256', 'cloudhub-recovery|7|abcdefghjkmnpqrs');

// --- the emails ------------------------------------------------------------------------

$messages = Messages::fromConfig($config);
[$subject, $body] = $messages->code('login', '012345', 300);
$checks['the email says what the code is for, and for how long'] = $subject === 'Your CloudHub sign-in code'
    && str_contains($body, "to finish signing in to CloudHub:\n\n    012345\n") && str_contains($body, 'It expires in 5 minutes');
$checks['the code is in the body only, never the subject a locked screen shows'] = !preg_match('/\d/', $subject)
    && !preg_match('/\d{6}/', $messages->code('new-email', '654321', 300)[0]);
$checks['an account change names itself in the email'] = str_contains($messages->code('disable', '1', 300)[1], 'to turn off two-step verification')
    && str_contains($messages->code('new-email', '1', 300)[1], 'to confirm this address') && str_contains($messages->code('change', '1', 300)[1], 'to another address')
    && str_contains($messages->code('recovery', '1', 300)[1], 'to create new recovery codes');
$checks['one minute is one minute'] = str_contains($messages->code('login', '1', 60)[1], 'It expires in 1 minute and');
$checks['the sender name stands in for CloudHub, with no line breaks'] = Messages::fromConfig(['mail_from_name' => "Tippie\r\nCloud"])->code('login', '1', 300)[0] === 'Your TippieCloud sign-in code'
    && Messages::fromConfig([])->code('login', '1', 300)[0] === 'Your CloudHub sign-in code';
$checks['a notice of a new address shows it masked'] = str_contains($messages->notice('email-changed', 'bob.new@example.org')[1], 'changed to b•••@example.org')
    && !str_contains($messages->notice('email-changed', 'bob.new@example.org')[1], 'bob.new@');
$checks['an unknown kind of email is a programming error'] = (static function () use ($messages): bool {
    try { $messages->code('phone', '1', 300); return false; } catch (InvalidArgumentException) { return true; }
})();

// --- what the database keeps ------------------------------------------------------------

$checks['every account starts with it off'] = $accounts->state(1) === ['enabled' => false, 'email' => null, 'enabledAt' => null]
    && !$accounts->requiredFor(2) && $accounts->state(999) === null && $accounts->schemaReady();
$checks['turning it on reports that it did, once'] = $accounts->enable(1, 'alice.old@example.com') && !$accounts->enable(1, 'alice@example.com')
    && $accounts->state(1)['email'] === 'alice@example.com' && $accounts->state(1)['enabledAt'] === $now
    && $accounts->enabledUserIds() === [1 => true];
$accounts->replaceRecoveryCodes(1, ['h1', 'h2']);
$checks['a recovery code is spent once'] = $accounts->useRecoveryCode(1, 'h1') && !$accounts->useRecoveryCode(1, 'h1') && $accounts->recoveryCodesLeft(1) === 1;
$checks['and only by its own account'] = !$accounts->useRecoveryCode(2, 'h2') && $accounts->recoveryCodesLeft(1) === 1;
$accounts->replaceRecoveryCodes(1, ['h3']);
$checks['replacing them retires the old ones'] = !$accounts->useRecoveryCode(1, 'h2') && $accounts->recoveryCodesLeft(1) === 1;
$accounts->disable(1);
$checks['turning it off takes the address and the codes with it'] = $accounts->state(1)['enabled'] === false && $accounts->state(1)['email'] === null
    && $accounts->recoveryCodesLeft(1) === 0 && $accounts->enabledUserIds() === [];

$bare = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$bare->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, password_hash TEXT, is_active INTEGER, role TEXT)");
$bare->exec("INSERT INTO users VALUES (1, 'legacy', '', 1, 'viewer')");
$legacy = new Accounts($bare);
$checks['a database never migrated reads as off, for everyone'] = $legacy->state(1) === ['enabled' => false, 'email' => null, 'enabledAt' => null]
    && !$legacy->schemaReady() && $legacy->enabledUserIds() === [];
$checks['and so does the session check'] = (new UserRepository($bare))->status(1)['twoFactor'] === false;
// Set up for text-message codes and not yet migrated: the column the codes
// went to is there, the one they go to now is not.
$sms = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$sms->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, password_hash TEXT, is_active INTEGER, role TEXT, two_factor_phone TEXT, two_factor_enabled_at TEXT)");
$sms->exec("INSERT INTO users VALUES (1, 'texted', '', 1, 'viewer', '+31612345678', '2026-10-01 12:00:00'), (2, 'plain', '', 1, 'viewer', NULL, NULL)");
$smsAccounts = new Accounts($sms);
$checks['an account that had text-message codes still needs a second step before the update'] = $smsAccounts->requiredFor(1)
    && $smsAccounts->state(1)['enabled'] === true && $smsAccounts->state(1)['email'] === null && !$smsAccounts->requiredFor(2);
$checks['which is not ready for changes until it is migrated'] = !$smsAccounts->schemaReady()
    && (new UserRepository($sms))->status(1)['twoFactor'] === true;
$checks['and an administrator is told to migrate rather than shown an error'] = refusal(fn() =>
    (new TwoFactor($sms, $smsAccounts, new LoginRateLimiter($sms, $config), $mail, $config))->adminReset(3, 'admin', 'x', 1)) === 'NOT_AVAILABLE';
$down = new class('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        throw new PDOException('SQLSTATE[HY000] [2002] Connection refused');
    }
};
$checks['only a missing schema reads as off: any other database error propagates'] = (function () use ($down): bool {
    try { (new Accounts($down))->state(1); return false; } catch (PDOException) { return true; }
})() && !Accounts::missingSchema(new PDOException('SQLSTATE[HY000] [2002] Connection refused'));

// --- the throttle --------------------------------------------------------------------

$resetThrottles();
$slots = [];
for ($i = 0; $i < 4; $i++) $slots[] = $limiter->claim('email_user', '1', 3, 3600);
$checks['three slots an hour means the fourth is refused'] = $slots[0] !== null && $slots[1] !== null && $slots[2] !== null && $slots[3] === null;
$checks['and says how long until one frees'] = $limiter->retryAfter('email_user', '1', 3, 3600) === 3600;
$checks['a refused claim does not hold a slot'] = $count('SELECT COUNT(*) FROM login_attempts') === 3;
$limiter->release((int)$slots[0]);
$checks['a released slot is free again'] = $limiter->claim('email_user', '1', 3, 3600) !== null;
$now += 3601;
$checks['and all of them once the hour is up'] = $limiter->retryAfter('email_user', '1', 3, 3600) === 0 && $limiter->claim('email_user', '1', 3, 3600) !== null;
$limiter->claim('email_address', 'alice@example.com', 3, 3600);
$checks['keys are HMACs, never the address or the account'] = !str_contains(implode(',', $db->query('SELECT attempt_key FROM login_attempts')->fetchAll(PDO::FETCH_COLUMN)), 'example.com');
$resetThrottles();

// --- signing in ----------------------------------------------------------------------

$signOut();
$plainLogin = Auth::login($db, 'bob', 'bob-pass-12345');
$checks['an account without it signs in with the password, as before'] = $plainLogin && Auth::user()['username'] === 'bob' && Auth::pendingSecondFactor() === null;
$checks['and its session is not marked as having passed a second factor'] = !isset($_SESSION['two_factor_verified_at']);

$accounts->enable(1, 'alice@example.com');
$signOut();
$_SESSION['csrf'] = 'old-token';
$wrong = Auth::login($db, 'alice', 'not-her-password');
$checks['a wrong password for a two-step account is refused, with nothing pending'] = !$wrong && Auth::pendingSecondFactor() === null && Auth::user() === null;
$beforeId = session_id();
$waiting = Auth::login($db, 'alice', 'alice-pass-1234');
$pending = Auth::pendingSecondFactor();
$checks['the right password alone does not sign in'] = $waiting === false && Auth::user() === null && !isset($_SESSION['user_id']);
$checks['it leaves the session waiting for this account\'s code'] = ($pending['user'] ?? null) === 1 && ($pending['username'] ?? null) === 'alice';
$checks['with a new session id and a new CSRF token'] = session_id() !== $beforeId && ($_SESSION['csrf'] ?? '') !== 'old-token';
$info = $tf->beginSignIn();
$checks['nothing is emailed until the client asks'] = $mail->sent === [] && $info === ['method' => 'email', 'emailHint' => 'a•••@example.com',
    'codeLength' => 6, 'emailAvailable' => true, 'codeSent' => false, 'resendIn' => 0, 'expiresIn' => null];
$sendInfo = $tf->sendSignInCode();
$code = $mail->lastCode();
$checks['asking emails a code to the account\'s address'] = count($mail->sent) === 1 && $mail->sent[0]['to'] === 'alice@example.com' && $code !== ''
    && $sendInfo === ['sent' => true, 'emailHint' => 'a•••@example.com', 'expiresIn' => 300, 'resendIn' => 60, 'codeLength' => 6];
$checks['the session keeps the code, as a salted hash only'] = Code::fromArray($_SESSION['two_factor_login']['code'] ?? null)?->matches($code) === true
    && !str_contains((string)json_encode($_SESSION), '"'.$code.'"');
$checks['and the database never sees it'] = !$mentionsCode($dump(), $code);
$status = $tf->signInStatus();
$checks['status, after a reload, says a code is waiting'] = $status['codeSent'] === true && $status['resendIn'] === 60 && $status['expiresIn'] === 300;
$checks['asking again within a minute is refused, with the wait'] = refused(fn() => $tf->sendSignInCode())?->retryAfter === 60 && count($mail->sent) === 1;
$checks['a malformed code is refused without spending an attempt'] = refusal(fn() => $tf->verifySignIn('12a456', null)) === 'VALIDATION_FAILED'
    && $_SESSION['two_factor_login']['code']['attempts'] === 0;
$wrongCode = $code === '000000' ? '000001' : '000000';
$wrongError = refused(fn() => $tf->verifySignIn($wrongCode, null));
$checks['a wrong code is refused and says how many tries are left'] = $wrongError?->errorCode === 'TWO_FACTOR_CODE_INVALID' && ($wrongError->details['attemptsLeft'] ?? null) === 4
    && $wrongError->getCode() === 422;
$checks['and the session is still not signed in'] = Auth::user() === null && Auth::pendingSecondFactor() !== null;
// As a request leaves it: the waiting session is on disk, code and all.
$pendingId = session_id();
session_write_close();
session_start();
$oldFile = $scratch.'/sessions/sess_'.$pendingId;
$checks['the waiting session is on disk with its code'] = str_contains((string)@file_get_contents($oldFile), 'two_factor_login');
$signedIn = $tf->verifySignIn(" $code ", null);
$checks['the right code signs the session in'] = ($signedIn['user']['username'] ?? '') === 'alice' && Auth::user()['id'] === 1 && Auth::pendingSecondFactor() === null
    && $signedIn['method'] === 'email' && $signedIn['recoveryCodesLeft'] === null;
$checks['with yet another session id, marked as having passed the second factor'] = session_id() !== $pendingId && ($_SESSION['two_factor_verified_at'] ?? null) === $now;
$checks['the old id is left holding nothing, so a request queued on it finds no code to use again'] = is_file($oldFile) && (string)file_get_contents($oldFile) === '';
$checks['the code is gone once used'] = !isset($_SESSION['two_factor_login']);
$checks['a right code takes no slot from the failure limit; the wrong one did'] = $count("SELECT COUNT(*) FROM login_attempts WHERE scope = 'verify_user'") === 1;
$checks['a used code cannot be replayed'] = refusal(fn() => $tf->verifySignIn($code, null)) === 'TWO_FACTOR_EXPIRED';

// Expiry, exhaustion, replacement
$signOut(); $resetThrottles(); $mail->sent = [];
Auth::login($db, 'alice', 'alice-pass-1234'); $tf->beginSignIn(); $tf->sendSignInCode(); $code = $mail->lastCode();
$now += 300;
$checks['a code past its five minutes is refused'] = refusal(fn() => $tf->verifySignIn($code, null)) === 'TWO_FACTOR_CODE_EXPIRED' && Auth::user() === null;
$tf->sendSignInCode(); $fresh = $mail->lastCode();
$checks['a new code replaces it, and the old one stays dead'] = $fresh === $code || refusal(fn() => $tf->verifySignIn($code, null)) === 'TWO_FACTOR_CODE_INVALID';
$now += 61;
$tf->sendSignInCode(); $newest = $mail->lastCode();
$checks['a superseded code no longer works'] = $newest === $fresh || refusal(fn() => $tf->verifySignIn($fresh, null)) === 'TWO_FACTOR_CODE_INVALID';
$guesses = [];
for ($i = 0; $i < 6; $i++) $guesses[] = refusal(fn() => $tf->verifySignIn($newest === '999999' ? '999998' : '999999', null));
$checks['five wrong guesses kill the code'] = $guesses[count($guesses) - 1] === 'TWO_FACTOR_CODE_EXHAUSTED';
$checks['after which even the right one is refused'] = refusal(fn() => $tf->verifySignIn($newest, null)) === 'TWO_FACTOR_CODE_EXHAUSTED' && Auth::user() === null;

// Each session has its own code
$signOut(); $resetThrottles(); $mail->sent = [];
Auth::login($db, 'alice', 'alice-pass-1234'); $tf->beginSignIn(); $tf->sendSignInCode(); $codeA = $mail->lastCode();
$sessionA = $_SESSION;
$_SESSION = [];
Auth::login($db, 'alice', 'alice-pass-1234'); $tf->beginSignIn();
$checks['another sign-in has no code of its own yet, and cannot use this one'] = refusal(fn() => $tf->verifySignIn($codeA, null)) === 'TWO_FACTOR_CODE_NOT_SENT'
    && Auth::user() === null;
$_SESSION = $sessionA;
$checks['and leaves this one\'s code working'] = ($tf->verifySignIn($codeA, null)['user']['id'] ?? null) === 1;

// The failure limit across codes, and across sessions
$signOut(); $resetThrottles();
Auth::login($db, 'alice', 'alice-pass-1234'); $tf->beginSignIn();
$locked = null;
for ($round = 0; $round < 4 && $locked === null; $round++) {
    $now += 61;
    $tf->sendSignInCode(); $c = $mail->lastCode();
    for ($i = 0; $i < 5; $i++) {
        $r = refusal(fn() => $tf->verifySignIn($c === '123123' ? '321321' : '123123', null));
        if ($r === 'TWO_FACTOR_LOCKED') { $locked = $round * 5 + $i; break; }
    }
}
$checks['ten wrong codes in an hour lock the account\'s verification, across new codes'] = $locked === 10;
$checks['and the lock holds for the right code too'] = refusal(fn() => $tf->verifySignIn($c, null)) === 'TWO_FACTOR_LOCKED';
$signOut();
Auth::login($db, 'alice', 'alice-pass-1234'); $tf->beginSignIn(); $tf->sendSignInCode();
$checks['and for a new session with a new code: the limit is the account\'s'] = refusal(fn() => $tf->verifySignIn($mail->lastCode(), null)) === 'TWO_FACTOR_LOCKED';
$checks['refusals while locked do not lengthen it'] = $count("SELECT COUNT(*) FROM login_attempts WHERE scope = 'verify_user'") === 10;

// The hourly email limit
$signOut(); $resetThrottles(); $mail->sent = [];
Auth::login($db, 'alice', 'alice-pass-1234'); $tf->beginSignIn();
$sends = [];
for ($i = 0; $i < 6; $i++) { $now += 61; $sends[] = refusal(fn() => $tf->sendSignInCode()); }
$checks['five code emails an hour per account; the sixth is refused'] = $sends === [null, null, null, null, null, 'TWO_FACTOR_EMAIL_LIMIT'] && count($mail->sent) === 5;
$limitError = refused(fn() => $tf->sendSignInCode());
$checks['with how long to wait'] = $limitError !== null && $limitError->retryAfter > 3000 && $limitError->retryAfter <= 3600;
$signOut();
Auth::login($db, 'alice', 'alice-pass-1234'); $tf->beginSignIn();
$checks['and a new session gets no more'] = refusal(fn() => $tf->sendSignInCode()) === 'TWO_FACTOR_EMAIL_LIMIT' && count($mail->sent) === 5;

// Recovery codes at sign-in
$signOut(); $resetThrottles(); $mail->sent = [];
$plainCodes = array_map(static fn(): string => RecoveryCodes::generateOne(), range(1, 3));
$accounts->replaceRecoveryCodes(1, array_map(static fn(string $c): string => RecoveryCodes::hash(1, $c), $plainCodes));
Auth::login($db, 'alice', 'alice-pass-1234'); $tf->beginSignIn();
$checks['a wrong recovery code is refused'] = refusal(fn() => $tf->verifySignIn(null, RecoveryCodes::generateOne())) === 'TWO_FACTOR_RECOVERY_INVALID';
$checks['and one that cannot be a recovery code says what one looks like'] = refused(fn() => $tf->verifySignIn(null, 'abc'))?->getMessage() === 'A recovery code is 16 letters and digits, like abcd-efgh-jkmn-pqrs.';
$viaRecovery = $tf->verifySignIn(null, strtoupper(RecoveryCodes::format($plainCodes[0])));
$checks['a recovery code signs in without any email'] = Auth::user()['id'] === 1 && $mail->sent === [] && $viaRecovery['method'] === 'recovery';
$checks['and says how many are left'] = $viaRecovery['recoveryCodesLeft'] === 2;
$signOut();
Auth::login($db, 'alice', 'alice-pass-1234'); $tf->beginSignIn();
$checks['a recovery code works once'] = refusal(fn() => $tf->verifySignIn(null, $plainCodes[0])) === 'TWO_FACTOR_RECOVERY_INVALID' && Auth::user() === null;

// A sign-in that waits too long, gives up, or loses its account or its address
$_SESSION['two_factor_login']['at'] = time() - Auth::SECOND_FACTOR_WINDOW - 1;
$checks['a password proven too long ago has to be entered again'] = Auth::pendingSecondFactor() === null
    && refusal(fn() => $tf->sendSignInCode()) === 'TWO_FACTOR_EXPIRED' && Auth::finishSecondFactor($db) === null && $tf->signInStatus() === null;
Auth::login($db, 'alice', 'alice-pass-1234'); $tf->beginSignIn(); $resetThrottles(); $tf->sendSignInCode(); $code = $mail->lastCode();
$tf->cancelSignIn();
$checks['cancelling forgets the sign-in and its code'] = Auth::pendingSecondFactor() === null && !isset($_SESSION['two_factor_login'])
    && refusal(fn() => $tf->verifySignIn($code, null)) === 'TWO_FACTOR_EXPIRED';
Auth::login($db, 'alice', 'alice-pass-1234'); $tf->beginSignIn(); $tf->sendSignInCode(); $code = $mail->lastCode();
$db->exec('UPDATE users SET is_active = 0 WHERE id = 1');
$checks['an account disabled while it waits is not signed in, even with the right code'] = refusal(fn() => $tf->verifySignIn($code, null)) === 'TWO_FACTOR_EXPIRED' && Auth::user() === null;
$db->exec('UPDATE users SET is_active = 1 WHERE id = 1');
$checks['finishing with nothing pending signs nobody in'] = Auth::finishSecondFactor($db) === null && Auth::user() === null;
Auth::login($db, 'alice', 'alice-pass-1234'); $tf->beginSignIn(); $now += 61; $tf->sendSignInCode(); $code = $mail->lastCode();
$db->exec("UPDATE users SET two_factor_email = 'alice.new@example.com' WHERE id = 1");
$checks['a code sent to an address the account no longer uses stops working'] = refusal(fn() => $tf->verifySignIn($code, null)) === 'TWO_FACTOR_CODE_EXPIRED'
    && $tf->signInStatus()['codeSent'] === false;
$db->exec("UPDATE users SET two_factor_email = 'alice@example.com' WHERE id = 1");
$accounts->enable(4, 'carol@example.net');
$signOut();
Auth::login($db, 'carol', 'carol-pass-1234'); $tf->beginSignIn(); $tf->sendSignInCode(); $code = $mail->lastCode();
$accounts->disable(4);
$checks['reset by an administrator while it waits, the password is asked for again'] = refusal(fn() => $tf->verifySignIn($code, null)) === 'TWO_FACTOR_EXPIRED'
    && Auth::pendingSecondFactor() === null && Auth::login($db, 'carol', 'carol-pass-1234') && Auth::user()['id'] === 4;

// The mail server is down, refuses, or there is none: never a way round the code
$signOut(); $resetThrottles(); $now += 61;
Auth::login($db, 'alice', 'alice-pass-1234'); $tf->beginSignIn();
$mail->fail = new MailException(MailException::UNAVAILABLE, 'smtp: could not connect to smtp.example.com:587 (110 Connection timed out)');
$outage = refused(fn() => $tf->sendSignInCode());
$checks['an outage is reported, with a wait, and the session stays signed out'] = $outage?->errorCode === 'EMAIL_UNAVAILABLE' && $outage->retryAfter === 60
    && Auth::user() === null;
$checks['an outage keeps its slot: the email may still have gone'] = $count("SELECT COUNT(*) FROM login_attempts WHERE scope = 'email_user'") === 1;
$checks['and the code it kept is checked as usual, not waved through'] = refusal(fn() => $tf->verifySignIn('000000', null)) === 'TWO_FACTOR_CODE_INVALID' && Auth::user() === null;
$now += 61;
$mail->fail = new MailException(MailException::REJECTED, 'smtp: RCPT TO refused (550 5.1.x)');
$rejected = refused(fn() => $tf->sendSignInCode());
$checks['a refused address is reported as such'] = $rejected?->errorCode === 'EMAIL_REJECTED';
$checks['in words for the sign-in screen, where the address cannot be changed'] = str_contains((string)$rejected?->getMessage(), 'Use a recovery code')
    && !str_contains((string)$rejected?->getMessage(), 'Check it');
$checks['and gives its slots back: nothing was sent'] = $count("SELECT COUNT(*) FROM login_attempts WHERE scope = 'email_user'") === 1;
$mail->fail = null;
$none = new TwoFactor($db, $accounts, $limiter, null, $config, $clock);
$checks['with no mail server at all the code cannot be sent'] = refusal(fn() => $none->sendSignInCode()) === 'EMAIL_NOT_CONFIGURED' && Auth::user() === null;
$checks['and the client is told to use a recovery code'] = $none->signInStatus()['emailAvailable'] === false;
$checks['which still works'] = $none->verifySignIn(null, $plainCodes[1])['method'] === 'recovery' && Auth::user()['id'] === 1;

// An account that turned it on when codes went by text message: still on,
// with no address. Only a recovery code -- or an administrator -- gets it in.
$signOut(); $resetThrottles(); $mail->sent = []; $now += 3601;
$db->exec("UPDATE users SET two_factor_enabled_at = '2026-10-01 12:00:00', two_factor_email = NULL WHERE id = 5");
$daveCodes = array_map(static fn(): string => RecoveryCodes::generateOne(), range(1, 3));
$accounts->replaceRecoveryCodes(5, array_map(static fn(string $c): string => RecoveryCodes::hash(5, $c), $daveCodes));
$checks['an account from text-message days still needs its second step'] = Auth::login($db, 'dave', 'dave-pass-12345') === false
    && Auth::user() === null && (Auth::pendingSecondFactor()['user'] ?? null) === 5;
$daveInfo = $tf->beginSignIn();
$checks['the client is told no code can be emailed to it'] = $daveInfo['emailAvailable'] === false && $daveInfo['emailHint'] === null;
$checks['asking for one is refused, and nothing is sent'] = refusal(fn() => $tf->sendSignInCode()) === 'TWO_FACTOR_NO_EMAIL' && $mail->sent === [] && Auth::user() === null;
$tf->verifySignIn(null, $daveCodes[0]);
$checks['a recovery code signs it in'] = Auth::user()['id'] === 5 && ($_SESSION['two_factor_verified_at'] ?? null) === $now;
$daveView = $tf->overview(5);
$checks['and the settings show it on, with no address'] = $daveView['enabled'] === true && $daveView['emailHint'] === null && $daveView['recoveryCodesLeft'] === 2;
$daveStart = $tf->startChange(5, 'dave', 'email', 'dave-pass-12345', 'dave@example.com');
$checks['having just used a recovery code, it adds an address with that address\'s code alone'] = $daveStart['stage'] === 'new' && $daveStart['sent'] === true
    && count($mail->sent) === 1 && $mail->sent[0]['to'] === 'dave@example.com';
$tf->confirmChange(5, $mail->lastCode(), null);
$checks['after which codes go there, its recovery codes untouched'] = $accounts->state(5)['email'] === 'dave@example.com' && $accounts->state(5)['enabled']
    && $accounts->recoveryCodesLeft(5) === 2 && count($mail->sent) === 1;
$db->exec("UPDATE users SET two_factor_email = NULL WHERE id = 5");
$now += TwoFactor::RECENT_SECONDS + 61; $mail->sent = [];
$noAddress = $tf->startChange(5, 'dave', 'disable', 'dave-pass-12345', null);
$checks['later, turning it off with no address asks for a recovery code instead'] = $noAddress['stage'] === 'current' && $noAddress['sent'] === false
    && ($noAddress['error']['code'] ?? '') === 'TWO_FACTOR_NO_EMAIL' && $noAddress['recoveryAllowed'] === true && $mail->sent === [];
$checks['and asking for an email anyway is refused'] = refusal(fn() => $tf->resendChange(5)) === 'TWO_FACTOR_NO_EMAIL' && $mail->sent === [];
$tf->confirmChange(5, null, $daveCodes[1]);
$checks['which then turns it off'] = !$accounts->state(5)['enabled'];

// --- changing it -------------------------------------------------------------------

$accounts->disable(1); $accounts->disable(2);
$signOut(); $resetThrottles(); $mail->sent = []; $now += 3601;
Auth::login($db, 'bob', 'bob-pass-12345');
$checks['changes need the current password'] = refusal(fn() => $tf->startChange(2, 'bob', 'email', 'wrong-password', 'bob@example.org')) === 'FORBIDDEN';
$checks['which counts as a failed sign-in'] = $count("SELECT COUNT(*) FROM login_attempts WHERE scope = 'user'") === 1;
$checks['an address that is not one is refused when turning it on'] = refusal(fn() => $tf->startChange(2, 'bob', 'email', 'bob-pass-12345', 'bob at example.org')) === 'VALIDATION_FAILED'
    && refusal(fn() => $tf->startChange(2, 'bob', 'email', 'bob-pass-12345', null)) === 'VALIDATION_FAILED' && $mail->sent === [];
$checks['turning off what is not on is refused'] = refusal(fn() => $tf->startChange(2, 'bob', 'disable', 'bob-pass-12345', null)) === 'CONFLICT';
$checks['an unknown change is refused'] = refusal(fn() => $tf->startChange(2, 'bob', 'everything', 'bob-pass-12345', null)) === 'VALIDATION_FAILED'
    && refusal(fn() => $tf->startChange(2, 'bob', 'phone', 'bob-pass-12345', '+31612345678')) === 'VALIDATION_FAILED';
$checks['nor can it be turned on when no email can be sent'] = refusal(fn() => $none->startChange(2, 'bob', 'email', 'bob-pass-12345', 'bob@example.org')) === 'EMAIL_NOT_CONFIGURED';
$start = $tf->startChange(2, 'bob', 'email', 'bob-pass-12345', ' Bob@EXAMPLE.org ');
$checks['turning it on emails the new address, and only that'] = $start['stage'] === 'new' && $start['sent'] === true
    && count($mail->sent) === 1 && $mail->sent[0]['to'] === 'Bob@example.org' && $start['recoveryAllowed'] === false
    && $start['emailHint'] === 'B•••@example.org' && str_contains($mail->sent[0]['body'], 'to confirm this address');
$checks['a recovery code cannot stand in for proving a new address'] = refusal(fn() => $tf->confirmChange(2, null, RecoveryCodes::generateOne())) === 'TWO_FACTOR_RECOVERY_NOT_ALLOWED';
$checks['a code is resent no sooner than a minute later'] = refusal(fn() => $tf->resendChange(2)) === 'TWO_FACTOR_RESEND_COOLDOWN' && count($mail->sent) === 1;
$checks['nor does the code reach the database'] = !$mentionsCode($dump(), $mail->lastCode());
$done = $tf->confirmChange(2, $mail->lastCode(), null);
$checks['the code turns it on, with ten recovery codes shown once'] = $done['done'] === true && $done['enabled'] === true
    && count($done['recoveryCodes'] ?? []) === 10 && $accounts->recoveryCodesLeft(2) === 10 && $accounts->state(2)['email'] === 'Bob@example.org';
$checks['this session counts as having passed the second factor'] = ($_SESSION['two_factor_verified_at'] ?? null) === $now;
$checks['the change is over'] = refusal(fn() => $tf->confirmChange(2, $mail->lastCode(), null)) === 'TWO_FACTOR_NO_PENDING_CHANGE';
$bobCodes = $done['recoveryCodes'];
$checks['the same address in another case is the address already in use'] = refusal(fn() => $tf->startChange(2, 'bob', 'email', 'bob-pass-12345', 'bob@example.org')) === 'VALIDATION_FAILED';

// Moving to a new address: just verified, so only the new address's code
$mail->sent = []; $now += 61;
$move = $tf->startChange(2, 'bob', 'email', 'bob-pass-12345', 'bob.new@example.org');
$checks['a session that just proved its address moves with the new one\'s code only'] = $move['stage'] === 'new' && $mail->sent[0]['to'] === 'bob.new@example.org';
$moved = $tf->confirmChange(2, $mail->lastCode(), null);
$checks['moving keeps the recovery codes'] = $moved['done'] && $moved['recoveryCodes'] === null && $accounts->recoveryCodesLeft(2) === 10
    && $accounts->state(2)['email'] === 'bob.new@example.org';
$checks['and tells the old address that it happened, and where to (masked)'] = end($mail->sent)['to'] === 'Bob@example.org'
    && str_contains(end($mail->sent)['body'], 'was just changed to b•••@example.org') && !str_contains(end($mail->sent)['body'], 'bob.new@');

// Later on, the current address has to be proven first
$now += TwoFactor::RECENT_SECONDS + 61; $mail->sent = [];
$later = $tf->startChange(2, 'bob', 'email', 'bob-pass-12345', 'bob.third@example.org');
$checks['without a recent proof, the current address is asked for first'] = $later['stage'] === 'current' && $mail->sent[0]['to'] === 'bob.new@example.org'
    && str_contains($mail->sent[0]['body'], 'to send your CloudHub sign-in codes to another address') && $later['recoveryAllowed'] === true;
$checks['and another code for it waits a minute, as at sign-in'] = refusal(fn() => $tf->resendChange(2)) === 'TWO_FACTOR_RESEND_COOLDOWN';
$next = $tf->confirmChange(2, $mail->lastCode(), null);
$checks['then the new address\'s code'] = $next['done'] === false && $next['stage'] === 'new' && $next['sent'] === true
    && end($mail->sent)['to'] === 'bob.third@example.org' && $next['recoveryAllowed'] === false;
$currentCode = preg_match('/^    (\d{6})$/m', $mail->sent[0]['body'], $m) ? $m[1] : '';
$checks['the current address\'s code does not prove the new one'] = $currentCode !== ''
    && ($currentCode === $mail->lastCode() || refusal(fn() => $tf->confirmChange(2, $currentCode, null)) === 'TWO_FACTOR_CODE_INVALID');
$tf->confirmChange(2, $mail->lastCode(), null);
$checks['and only then does the address change'] = $accounts->state(2)['email'] === 'bob.third@example.org';

// Turning it off: always the current address, or a recovery code
$now += 61; $mail->sent = [];
$off = $tf->startChange(2, 'bob', 'disable', 'bob-pass-12345', null, 'recovery');
$checks['a recovery code can answer for a mailbox out of reach, and nothing is emailed'] = $off['stage'] === 'current' && $off['sent'] === false && $mail->sent === [];
$checks['a wrong recovery code does not turn it off'] = refusal(fn() => $tf->confirmChange(2, null, RecoveryCodes::generateOne())) === 'TWO_FACTOR_RECOVERY_INVALID'
    && $accounts->state(2)['enabled'];
$offDone = $tf->confirmChange(2, null, $bobCodes[0]);
$checks['a right one does, and takes the address and codes with it'] = $offDone === ['done' => true, 'enabled' => false] && $accounts->state(2)['enabled'] === false
    && $accounts->recoveryCodesLeft(2) === 0 && $accounts->state(2)['email'] === null;
$checks['the address is told'] = end($mail->sent)['to'] === 'bob.third@example.org' && str_contains(end($mail->sent)['body'], 'was turned off');

// New recovery codes need the current address too
$resetThrottles();
$tf->startChange(2, 'bob', 'email', 'bob-pass-12345', 'bob.fourth@example.org');
$tf->confirmChange(2, $mail->lastCode(), null);
$now += 61; $mail->sent = [];
$regen = $tf->startChange(2, 'bob', 'recovery', 'bob-pass-12345', null);
$checks['new recovery codes need a code from the current address'] = $regen['stage'] === 'current' && $regen['sent'] === true
    && $mail->sent[0]['to'] === 'bob.fourth@example.org';
$tries = [];
for ($i = 0; $i < 6; $i++) $tries[] = refusal(fn() => $tf->confirmChange(2, $mail->lastCode() === '424242' ? '242424' : '424242', null));
$checks['a change\'s code dies after five wrong guesses too'] = $tries[4] === 'TWO_FACTOR_CODE_INVALID' && $tries[5] === 'TWO_FACTOR_CODE_EXHAUSTED';
$now += 61;
$tf->resendChange(2);
$fresh = $tf->confirmChange(2, $mail->lastCode(), null);
$checks['and replace all the old ones'] = count($fresh['recoveryCodes']) === 10 && $accounts->recoveryCodesLeft(2) === 10
    && $fresh['recoveryCodes'] === array_values(array_unique($fresh['recoveryCodes']));

// A change waiting too long, or belonging to someone else
$resetThrottles(); $now += 61;
$tf->startChange(2, 'bob', 'disable', 'bob-pass-12345', null);
$now += TwoFactor::CHANGE_WINDOW + 1;
$checks['a change left waiting too long has to be started again'] = refusal(fn() => $tf->confirmChange(2, $mail->lastCode(), null)) === 'TWO_FACTOR_NO_PENDING_CHANGE'
    && !isset($_SESSION['two_factor_action']);
$now += 61;
$tf->startChange(2, 'bob', 'disable', 'bob-pass-12345', null);
$cancelled = $mail->lastCode();
$tf->cancelChange();
$checks['a cancelled change takes its code with it'] = refusal(fn() => $tf->confirmChange(2, $cancelled, null)) === 'TWO_FACTOR_NO_PENDING_CHANGE'
    && $accounts->state(2)['enabled'] && !isset($_SESSION['two_factor_action']);
$now += 61;
$tf->startChange(2, 'bob', 'disable', 'bob-pass-12345', null);
$checks["one account's change cannot be confirmed as another's"] = refusal(fn() => $tf->confirmChange(1, $mail->lastCode(), null)) === 'TWO_FACTOR_NO_PENDING_CHANGE'
    && $accounts->state(2)['enabled'];
$_SESSION['two_factor_action'] = ['user' => 2, 'action' => 'disable', 'stage' => 'current', 'method' => 'email', 'currentProven' => false,
    'at' => $now, 'challenge' => str_repeat('a', 32)];
$checks['a change left by the previous version asks for a code to be sent, rather than failing'] = refusal(fn() => $tf->confirmChange(2, '123456', null)) === 'TWO_FACTOR_CODE_NOT_SENT'
    && ($tf->resendChange(2)['sent'] ?? false) === true;

// Begun while it was off, so no current address was asked for; turned on in
// another session meanwhile; this one must not then move it without that proof.
$signOut(); $resetThrottles(); $now += 3601;
Auth::login($db, 'carol', 'carol-pass-1234');
$begun = $tf->startChange(4, 'carol', 'email', 'carol-pass-1234', 'carol.race@example.net');
$racing = $mail->lastCode();
$accounts->enable(4, 'carol@example.net');
unset($_SESSION['two_factor_verified_at']);
$checks['a change begun while it was off cannot finish once it was turned on elsewhere'] = $begun['stage'] === 'new'
    && refusal(fn() => $tf->confirmChange(4, $racing, null)) === 'TWO_FACTOR_NO_PENDING_CHANGE'
    && $accounts->state(4)['email'] === 'carol@example.net';
$now += 61;
$tf->startChange(4, 'carol', 'disable', 'carol-pass-1234', null);
$carolCode = $mail->lastCode();
$accounts->disable(4);
$checks['nor does one whose account was turned off meanwhile'] = refusal(fn() => $tf->confirmChange(4, $carolCode, null)) === 'TWO_FACTOR_CODE_EXPIRED'
    && !$accounts->state(4)['enabled'];
$signOut();
Auth::login($db, 'bob', 'bob-pass-12345');

// --- an administrator's reset ------------------------------------------------------

$mail->sent = [];
$checks["an administrator's reset needs their own password"] = refusal(fn() => $tf->adminReset(3, 'admin', 'wrong', 2)) === 'FORBIDDEN' && $accounts->state(2)['enabled'];
$reset = $tf->adminReset(3, 'admin', 'admin-pass-1234', 2);
$checks['a reset turns it off and emails the owner'] = !$accounts->state(2)['enabled'] && end($mail->sent)['to'] === 'bob.fourth@example.org'
    && str_contains(end($mail->sent)['body'], 'An administrator turned off') && $reset['emailHint'] === 'b•••@example.org';
$checks['resetting what is off is refused'] = refusal(fn() => $tf->adminReset(3, 'admin', 'admin-pass-1234', 2)) === 'CONFLICT';
$checks['and an account that does not exist is a 404'] = refusal(fn() => $tf->adminReset(3, 'admin', 'admin-pass-1234', 999)) === 'HTTP404';
$signOut();
$checks['after a reset the password alone signs in again'] = Auth::login($db, 'bob', 'bob-pass-12345') && Auth::user()['id'] === 2;

// --- one code, end to end through the SMTP client ------------------------------------

$signOut(); $resetThrottles(); $now += 3601;
$wire = new ScriptedSmtp(['220 x', '250-x', '250-STARTTLS', '250 OK', '220 Go', '250-x', '250 AUTH PLAIN', '235 OK',
    '250 2.1.0 OK', '250 2.1.5 OK', '354 Go ahead', '250 2.0.0 Queued as 1234', '221 2.0.0 Bye']);
$smtpConfig = ['smtp_host' => 'smtp.example.com', 'smtp_encryption' => 'tls', 'mail_from_address' => 'codes@example.com',
    'smtp_username' => 'mailer@example.com', 'smtp_password' => 'secret-app-pass'];
$smtpTf = new TwoFactor($db, $accounts, $limiter, Mail::fromConfig($smtpConfig, $wire), $config, $clock);
$accounts->enable(1, 'alice@example.com');
Auth::login($db, 'alice', 'alice-pass-1234'); $smtpTf->beginSignIn(); $smtpTf->sendSignInCode();
$wireCode = preg_match('/\r\n    (\d{6})\r\n/', $wire->data, $m) ? $m[1] : '';
[$wireHeaders] = explode("\r\n\r\n", $wire->data, 2);
$checks['over SMTP, the code arrives in the body, and the subject has none'] = $wireCode !== '' && !str_contains($wireHeaders, $wireCode)
    && str_contains($wireHeaders, "\r\nSubject: Your CloudHub sign-in code\r\n") && in_array('RCPT TO:<alice@example.com>', $wire->commands, true);
$checks['and signs the session in'] = ($smtpTf->verifySignIn($wireCode, null)['user']['id'] ?? null) === 1 && Auth::user()['id'] === 1;

// --- telling an administrator why email is off --------------------------------------

$asAdmin = static function (): void { $_SESSION = ['user_id' => 3, 'username' => 'admin', 'role' => 'admin']; };
$asEditor = static function (): void { $_SESSION = ['user_id' => 2, 'username' => 'bob', 'role' => 'viewer']; };
$asAdmin();
$checks['an administrator is told which setting keeps email off'] = ($none->overview(3)['mailProblem'] ?? null) === 'SMTP_HOST is not set in .env, so email is off.';
$repeatedTf = new TwoFactor($db, $accounts, $limiter, null, ['smtp_host' => '', 'env_repeated' => ['SMTP_HOST']] + $config, $clock);
$checks['including an empty SMTP_HOST that shadows a later one'] = str_contains((string)($repeatedTf->overview(3)['mailProblem'] ?? ''), 'more than once, and the first one is empty');
$checks['nothing is said while email works'] = !array_key_exists('mailProblem', $tf->overview(3));
$refusedAdmin = refused(fn() => $none->startChange(3, 'admin', 'email', 'admin-pass-1234', 'admin@example.com'));
$checks['turning it on without email says why, to an administrator'] = $refusedAdmin?->errorCode === 'EMAIL_NOT_CONFIGURED'
    && str_contains($refusedAdmin->getMessage(), 'Server setting: SMTP_HOST is not set');
$resetThrottles(); $now += 61;
$mail->fail = new MailException(MailException::UNAVAILABLE, 'smtp: AUTH refused (535)');
$failedAdmin = $tf->startChange(3, 'admin', 'email', 'admin-pass-1234', 'admin@example.com');
$checks['and a failed send says where it failed'] = ($failedAdmin['error']['code'] ?? '') === 'EMAIL_UNAVAILABLE'
    && str_contains($failedAdmin['error']['message'], 'Mail server: AUTH refused (535): SMTP_USERNAME and SMTP_PASSWORD were not accepted');
$tf->cancelChange();
$asEditor();
$checks['anyone else is told only that email is off'] = !array_key_exists('mailProblem', $none->overview(2))
    && !str_contains((string)refused(fn() => $none->startChange(2, 'bob', 'email', 'bob-pass-12345', 'bob@example.org'))?->getMessage(), 'Server setting');
$failedEditor = $tf->startChange(2, 'bob', 'email', 'bob-pass-12345', 'bob@example.org');
$checks['and not where a send failed'] = ($failedEditor['error']['code'] ?? '') === 'EMAIL_UNAVAILABLE'
    && !str_contains($failedEditor['error']['message'], 'Mail server');
$tf->cancelChange();
$mail->fail = null;
$signOut();
$checks['nor is a sign-in waiting for its code'] = (function () use ($db, $none): bool {
    Auth::login($db, 'alice', 'alice-pass-1234');
    $e = refused(fn() => $none->sendSignInCode());
    return $e?->errorCode === 'EMAIL_NOT_CONFIGURED' && !str_contains($e->getMessage(), 'Server setting');
})();

// --- what is written down ------------------------------------------------------------

$codesSeen = [];
foreach ($mail->sent as $s) if (preg_match('/^    (\d{6})$/m', $s['body'], $m)) $codesSeen[] = $m[1];
if ($wireCode !== '') $codesSeen[] = $wireCode;
$trail = (string)json_encode($db->query('SELECT event_type, outcome, username, context_json FROM security_events')->fetchAll(), JSON_UNESCAPED_UNICODE);
$checks['the audit trail records the events'] = str_contains($trail, 'two_factor.enable') && str_contains($trail, 'two_factor.disable')
    && str_contains($trail, 'two_factor.email') && str_contains($trail, 'auth.two_factor') && str_contains($trail, 'two_factor.email_change')
    && str_contains($trail, 'two_factor.recovery_codes') && str_contains($trail, 'two_factor.reauth');
$checks['a refusal for a sign-in names the account, which has no session of its own yet'] = (int)$db->query(
    "SELECT COUNT(*) FROM security_events WHERE event_type = 'auth.two_factor' AND outcome = 'failure' AND username = 'alice' AND user_id = 1")->fetchColumn() > 0;
$mentions = static fn(string $text): array => array_filter($addresses, static fn(string $a): bool => stripos($text, $a) !== false);
$checks['with masked addresses at most'] = str_contains($trail, 'a•••@example.com');
$checks['and never a code or an address in full'] = $mentions($trail) === []
    && array_filter($codesSeen, static fn(string $c): bool => str_contains($trail, '"'.$c.'"')) === [];
$checks['and no code anywhere in the database'] = array_filter($codesSeen, static fn(string $c): bool => $mentionsCode($dump(), $c)) === [];
$log = (string)@file_get_contents($errorLog);
$checks['the error log names the mail server\'s failures'] = str_contains($log, 'two-step code not sent: smtp: could not connect')
    && str_contains($log, 'two-step code not sent: smtp: RCPT TO refused (550 5.1.x)');
$checks['without a code or an address'] = $mentions($log) === []
    && array_filter($codesSeen, static fn(string $c): bool => str_contains($log, $c)) === [];

// --- the routes and the rest ---------------------------------------------------------

$index = (string)file_get_contents($root.'/public/index.php');
$auth = (string)file_get_contents($root.'/src/Services/Auth.php');
$migrate = (string)file_get_contents($root.'/database/migrate.php');
$checks['the sign-in step checks CSRF itself, being outside the guard'] =
    (bool)preg_match("#str_starts_with\(\\\$path, '/api/auth/two-factor/'\) && \\\$method === 'POST'\) two_factor_try\(function \(\) use \(\\\$path\) \{\s*Auth::verifyCsrf\(\);#", $index);
$checks['being signed in still means having a user_id, which a waiting session lacks'] =
    str_contains($auth, "public static function user(): ?array {return isset(\$_SESSION['user_id'])?");
$checks['the login answer for a two-step account is a 401 the old clients can read'] = str_contains($index, "'code' => 'TWO_FACTOR_REQUIRED'")
    && str_contains($index, "'csrfToken' => \$_SESSION['csrf']], 401);") && str_contains($index, '$twoFactor = two_factor()->beginSignIn();');
$checks['account routes run behind the guard, which checks CSRF'] =
    strpos($index, "if (str_starts_with(\$path, '/api/users/me/two-factor/') && \$method === 'POST')") > strpos($index, "if (\$isProtectedApi && \$method !== 'OPTIONS') {");
$checks['the start route takes an email address'] = str_contains($index, "\$email = array_key_exists('email', \$b) ? Http::string(\$b, 'email', 1, 254) : null;");
$checks['an administrator cannot reset their own from the Users screen'] =
    str_contains($index, "Turn off your own two-step verification from Security, which asks for the code from your email");
$checks['the sessions of an account that turns it on must have passed it'] =
    str_contains($auth, "if(!empty(\$status['twoFactor'])&&empty(\$_SESSION['two_factor_verified_at'])){");
$checks['finishing a sign-in writes an empty session under the old id rather than deleting it'] =
    str_contains($auth, "\$kept=\$_SESSION;\$_SESSION=[];\n            session_regenerate_id(false);\n            \$_SESSION=\$kept;");
$checks['migrate.php adds everything, and drops no column or table'] = str_contains($migrate, "addColumn(\$pdo, 'users', 'two_factor_email', 'VARCHAR(254) NULL')")
    && str_contains($migrate, "addColumn(\$pdo, 'users', 'two_factor_enabled_at'")
    && str_contains($migrate, 'CREATE TABLE IF NOT EXISTS two_factor_recovery_codes')
    && str_contains($migrate, "'email_address'") && !preg_match('/->exec\(\s*["\'][^"\']*\b(?:DROP\s+(?:TABLE|COLUMN)|TRUNCATE)\b/i', $migrate)
    && !str_contains($migrate, "addColumn(\$pdo, 'users', 'two_factor_phone'");
$checks['and no longer makes a table for codes'] = !str_contains($migrate, 'CREATE TABLE IF NOT EXISTS two_factor_challenges');
$tool = (string)file_get_contents($root.'/tools/reset-two-factor.php');
$checks['the operator\'s reset runs only from the command line'] = str_contains($tool, "if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }");
$checks['and turns it off the same way the web does, on the record'] = str_contains($tool, '$twoFactor->disable($account[\'id\']);')
    && str_contains($tool, "AuditLog::write(\$db, 'two_factor.admin_reset'");
$env = (string)file_get_contents($root.'/.env.example');
$configPhp = (string)file_get_contents($root.'/config/config.php');
$checks['.env.example documents every setting, with no secret in it'] =
    (bool)preg_match('/^SMTP_HOST=$/m', $env) && (bool)preg_match('/^SMTP_PASSWORD=$/m', $env) && (bool)preg_match('/^SMTP_USERNAME=$/m', $env)
    && (bool)preg_match('/^MAIL_FROM_ADDRESS=$/m', $env)
    && str_contains($env, 'TWO_FACTOR_CODE_TTL_SECONDS=300') && str_contains($env, 'TWO_FACTOR_EMAIL_PER_HOUR=5');
$checks['TWO_FACTOR_SECRET is neither asked for nor read'] = !preg_match('/^TWO_FACTOR_SECRET=/m', $env) && !str_contains($configPhp, 'TWO_FACTOR_SECRET');
$sources = '';
foreach (glob($root.'/src/Services/TwoFactor/*.php') ?: [] as $file) $sources .= (string)file_get_contents($file);
$checks['nothing under src/ touches the old table of codes'] = $sources !== '' && !str_contains($sources, 'two_factor_challenges')
    && !str_contains($auth, 'two_factor_challenges');
$checks['the old classes are gone'] = !is_file($root.'/src/Services/TwoFactor.php') && !is_file($root.'/src/Services/TwoFactorError.php')
    && !is_file($root.'/src/Repositories/TwoFactorRepository.php');
$checks['and nothing of text messages is left'] = !preg_match('/^(?:SMS|TWILIO)_/m', $env)
    && !str_contains($configPhp, "'sms_")
    && !is_dir($root.'/src/Services/Sms') && !is_file($root.'/src/Services/PhoneNumber.php')
    && !str_contains((string)file_get_contents($root.'/public/assets/js/app.js'), 'OTPCredential');

} catch (Throwable $e) {
    $checks['the run reached its end, rather than stopping at '.get_class($e).': '.$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().')'] = false;
}

// --- report --------------------------------------------------------------------------

session_write_close();
array_map('unlink', glob($scratch.'/sessions/*') ?: []);
@rmdir($scratch.'/sessions');
@unlink($errorLog); @rmdir($scratch);

$bad = false;
foreach ($checks as $name => $ok) {
    echo ($ok ? '[PASS] ' : '[FAIL] ').$name.PHP_EOL;
    $bad = $bad || !$ok;
}
exit($bad ? 1 : 0);
