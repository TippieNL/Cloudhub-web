<?php
declare(strict_types=1);

/**
 * Sending mail: the SMTP client and the settings that configure it, and the
 * address checks that keep an address from carrying an SMTP command or header.
 *
 * Two-step verification is the only sender today, but nothing here knows
 * about it: tests/phase54_two_factor_test.php drives the codes through a fake
 * sender, and tests/http/two_factor_run.php drives this client over a real
 * network, STARTTLS included. Here the client talks to scripted server
 * conversations -- a refusal, a server that will not encrypt, one that hangs
 * up -- with no network at all.
 */
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CloudHub\\')) return;
    $file = dirname(__DIR__).'/src/'.str_replace('\\', '/', substr($class, 9)).'.php';
    if (is_file($file)) require $file;
});

use CloudHub\Services\EmailAddress;
use CloudHub\Services\Mail\Mail;
use CloudHub\Services\Mail\MailException;
use CloudHub\Services\Mail\SmtpConnection;
use CloudHub\Services\Mail\SmtpMailer;

$scratch = sys_get_temp_dir().'/cloudhub-p57-'.bin2hex(random_bytes(5));
mkdir($scratch, 0775, true);
// A configuration that cannot work is logged once, as "[mail] ...": keep that
// out of the output.
ini_set('error_log', $scratch.'/error.log');
$checks = [];

/** An SMTP server that answers from a script, and remembers what it was told. */
final class ScriptedSmtp implements SmtpConnection
{
    /** @var list<string> */
    public array $log = [];
    public string $data = '';
    public bool $closed = false;
    /** @param list<string> $replies */
    public function __construct(private array $replies) {}
    public function open(string $host, int $port, bool $implicitTls, int $timeoutSeconds): void
    {
        $this->log[] = "[open $host:$port ".($implicitTls ? 'tls' : 'plain')." {$timeoutSeconds}s]";
    }
    public function enableTls(): void { $this->log[] = '[tls]'; }
    public function writeLine(string $line): void { $this->log[] = $line; }
    public function writeRaw(string $data): void { $this->log[] = '[data]'; $this->data .= $data; }
    public function readLine(): string
    {
        if ($this->replies === []) throw new MailException(MailException::UNAVAILABLE, 'smtp: no answer');
        return array_shift($this->replies);
    }
    public function close(): void { $this->closed = true; }
    /** What was sent, without the connection's own bookkeeping. */
    public function commands(): array
    {
        return array_values(array_filter($this->log, static fn(string $l): bool => !str_starts_with($l, '[open')));
    }
}

// --- email addresses -------------------------------------------------------------------

$checks['an address is kept, its domain lower-cased'] = EmailAddress::normalize('  Kevin.T@Example.COM ') === 'Kevin.T@example.com';
$checks['what is not an address is refused'] = EmailAddress::normalize('kevin') === null && EmailAddress::normalize('@example.com') === null
    && EmailAddress::normalize('kevin@') === null && EmailAddress::normalize('') === null && EmailAddress::normalize('a b@example.com') === null;
$checks['an address cannot carry a second SMTP line or header'] = EmailAddress::normalize("kevin@example.com\r\nRCPT TO:<x@example.net>") === null
    && EmailAddress::normalize("kevin@example.com\nBcc: x@example.net") === null && EmailAddress::normalize('<kevin@example.com>') === null
    && EmailAddress::normalize("kevin\0@example.com") === null;
$checks['nor be longer than SMTP allows'] = EmailAddress::normalize(str_repeat('a', 65).'@example.com') === null
    && EmailAddress::normalize('a@'.str_repeat('b', 250).'.com') === null;
$checks['a masked address shows its first letter and its domain only'] = EmailAddress::mask('kevin@example.com') === 'k•••@example.com';

// --- the SMTP client -------------------------------------------------------------------

$smtp = static function (array $replies, string $encryption = 'tls', string $user = 'mailer@example.com', string $pass = 'app-pass-word'): array {
    $connection = new ScriptedSmtp($replies);
    $port = ['tls' => 587, 'ssl' => 465, 'none' => 25][$encryption];
    return [new SmtpMailer('smtp.example.com', $port, $encryption, $user, $pass, 'codes@example.com', 'CloudHub', $connection, 7), $connection];
};
$smtpKind = static function (SmtpMailer $mailer, string $to = 'kevin@example.org'): string {
    try { $mailer->send($to, 'Subject', 'Body'); return 'sent'; }
    catch (MailException $e) { return $e->kind.': '.$e->getMessage(); }
};
$tail = ['250 2.1.0 OK', '250 2.1.5 OK', '354 Go ahead', '250 2.0.0 Queued as 1234', '221 2.0.0 Bye'];
$starttls = array_merge(['220 smtp.example.com ESMTP', '250-smtp.example.com greets you', '250-SIZE 35882577', '250-STARTTLS', '250 8BITMIME',
    '220 2.0.0 Ready to start TLS', '250-smtp.example.com', '250-AUTH LOGIN PLAIN XOAUTH2', '250 8BITMIME', '235 2.7.0 Accepted'], $tail);

[$mailer, $c] = $smtp($starttls);
$id = $mailer->send('kevin@example.org', 'Your CloudHub sign-in code', "Your code to finish signing in:\n\n    123456\n\n.a line that starts with a dot\nLast line");
$checks['SMTP: connects to the configured host and port, within the timeout'] = $c->log[0] === '[open smtp.example.com:587 plain 7s]';
$checks['SMTP: STARTTLS before anything else, then EHLO again, then the credentials'] = $c->commands() === [
    'EHLO example.com', 'STARTTLS', '[tls]', 'EHLO example.com', 'AUTH PLAIN '.base64_encode("\0mailer@example.com\0app-pass-word"),
    'MAIL FROM:<codes@example.com>', 'RCPT TO:<kevin@example.org>', 'DATA', '[data]', 'QUIT'];
$checks['SMTP: an accepted message returns its Message-ID, and the connection is closed'] = preg_match('/^[0-9a-f]{32}@example\.com$/', $id) === 1 && $c->closed;
[$headers, $text] = explode("\r\n\r\n", $c->data, 2) + ['', ''];
$checks['SMTP: plain text, UTF-8, quoted-printable, marked as automatic'] = str_contains($headers, "\r\nContent-Type: text/plain; charset=UTF-8\r\n")
    && str_contains($headers, "\r\nContent-Transfer-Encoding: quoted-printable\r\n") && str_contains($headers, "\r\nAuto-Submitted: auto-generated");
$checks['SMTP: sender, recipient, subject and Message-ID headers'] = str_contains($headers, "\r\nFrom: \"CloudHub\" <codes@example.com>\r\n")
    && str_contains($headers, "\r\nTo: <kevin@example.org>\r\n") && str_contains($headers, "\r\nSubject: Your CloudHub sign-in code\r\n")
    && str_contains($headers, "\r\nMessage-ID: <$id>\r\n") && str_starts_with($headers, 'Date: ');
$checks['SMTP: the code is in the body, untouched, and not in a header'] = str_contains($text, "\r\n    123456\r\n") && !str_contains($headers, '123456');
$checks['SMTP: a line starting with a dot is doubled, and the message ends with a lone dot'] = str_contains($text, "\r\n..a line that starts with a dot\r\n")
    && str_ends_with($c->data, "\r\nLast line\r\n.\r\n");

[$mailer, $c] = $smtp(['220 smtp.example.com ESMTP', '250-smtp.example.com', '250-AUTH PLAIN LOGIN', '250 8BITMIME']);
$checks['SMTP: a server that does not offer STARTTLS gets nothing'] = str_starts_with($smtpKind($mailer), 'unavailable: smtp: smtp.example.com does not offer STARTTLS')
    && $c->commands() === ['EHLO example.com'] && $c->closed;
[$mailer, $c] = $smtp(array_merge(['220 x', '250-x', '250-STARTTLS', '250 OK', '220 Go', '250-x', '250 AUTH LOGIN',
    '334 VXNlcm5hbWU6', '334 UGFzc3dvcmQ6', '235 OK'], $tail));
$checks['SMTP: AUTH LOGIN where it is all there is'] = $smtpKind($mailer) === 'sent'
    && array_slice($c->commands(), 4, 3) === ['AUTH LOGIN', base64_encode('mailer@example.com'), base64_encode('app-pass-word')];
[$mailer, $c] = $smtp(['220 x', '250-x', '250-STARTTLS', '250 OK', '220 Go', '250-x', '250 AUTH CRAM-MD5']);
$checks['SMTP: and no credentials at all when neither is offered'] = str_contains($smtpKind($mailer), 'neither AUTH PLAIN nor AUTH LOGIN')
    && !preg_grep('/^AUTH|^MAIL/', $c->commands());
[$mailer, $c] = $smtp(['220 x', '250-x', '250-STARTTLS', '250 OK', '220 Go', '250-x', '250 AUTH PLAIN', '535 5.7.8 Username and Password not accepted']);
$checks['SMTP: refused credentials are an outage, not the address\'s fault'] = $smtpKind($mailer) === 'unavailable: smtp: AUTH refused (535)';
[$mailer, $c] = $smtp(array_merge(['220 x', '250-x', '250 AUTH PLAIN', '235 OK'], $tail), 'ssl');
$checks['SMTP: port 465 is TLS from the first byte, with no STARTTLS'] = $smtpKind($mailer) === 'sent'
    && $c->log[0] === '[open smtp.example.com:465 tls 7s]' && !in_array('STARTTLS', $c->commands(), true);
[$mailer, $c] = $smtp(array_merge(['220 x', '250-x', '250 AUTH PLAIN'], $tail), 'none', '', '');
$checks['SMTP: a local relay without credentials is spoken to plainly'] = $smtpKind($mailer) === 'sent'
    && $c->commands() === ['EHLO example.com', 'MAIL FROM:<codes@example.com>', 'RCPT TO:<kevin@example.org>', 'DATA', '[data]', 'QUIT'];
$rcpt = static function (string $reply) use ($smtp, $smtpKind): string {
    [$mailer] = $smtp(['220 x', '250-x', '250 AUTH PLAIN', '235 OK', '250 OK', $reply], 'ssl');
    return $smtpKind($mailer);
};
$checks['SMTP: an unknown mailbox is a refused address'] = str_starts_with($rcpt('550 5.1.1 <kevin@example.org>: Recipient address rejected: User unknown'), 'rejected:')
    && str_starts_with($rcpt('553 Mailbox name not allowed'), 'rejected:');
$checks['SMTP: and the server\'s text, which quotes the address, is not passed on'] = !str_contains($rcpt('550 5.1.1 <kevin@example.org>: User unknown'), 'kevin');
$checks['SMTP: relaying denied is this server\'s configuration, so an outage'] = str_starts_with($rcpt('550 5.7.1 Relaying denied'), 'unavailable:')
    && str_starts_with($rcpt('451 4.3.0 Try again later'), 'unavailable:');
[$mailer, $c] = $smtp(['HTTP/1.1 400 Bad Request']);
$checks['SMTP: something that is not an SMTP server is an outage'] = $smtpKind($mailer) === 'unavailable: smtp: an answer that is not SMTP' && $c->closed;
[$mailer, $c] = $smtp([]);
$checks['SMTP: so is silence'] = str_starts_with($smtpKind($mailer), 'unavailable:') && $c->closed;
[$mailer, $c] = $smtp($starttls);
$checks['SMTP: an address carrying a line break never reaches the server'] = str_starts_with($smtpKind($mailer, "kevin@example.org\r\nRCPT TO:<x@example.net>"), 'rejected:')
    && $c->log === [];
[$mailer, $c] = $smtp($starttls);
$mailer->send('kevin@example.org', "Hello\r\nBcc: someone@example.net", 'Body');
$checks['SMTP: a subject cannot add a header'] = !preg_match('/^Bcc:/mi', $c->data) && str_contains($c->data, "\r\nSubject: Hello  Bcc: someone@example.net\r\n");
[$mailer, $c] = $smtp($starttls);
$mailer->send('kevin@example.org', 'Código de acceso', "Één regel\nTwo");
$checks['SMTP: a non-ASCII subject is an encoded word, the body quoted-printable'] = str_contains($c->data, "\r\nSubject: =?UTF-8?B?".base64_encode('Código de acceso')."?=\r\n")
    && str_contains($c->data, "\r\n=C3=89=C3=A9n regel\r\nTwo\r\n");
$c = new ScriptedSmtp(array_merge(['220 x', '250-x', '250-STARTTLS', '250 OK', '220 Go', '250-x', '250 AUTH PLAIN', '235 OK'], $tail));
(new SmtpMailer('smtp.example.com', 587, 'tls', 'u', 'p', 'codes@example.com', 'Clöud "Hub"', $c))->send('kevin@example.org', 'S', 'B');
$checks['SMTP: a sender name is quoted, or encoded when it is not ASCII'] = str_contains($c->data, "\r\nFrom: =?UTF-8?B?".base64_encode('Clöud "Hub"')."?= <codes@example.com>\r\n");

// --- configuration ---------------------------------------------------------------------

$base = ['smtp_host' => 'smtp.example.com', 'smtp_encryption' => 'tls', 'mail_from_address' => 'codes@example.com',
    'smtp_username' => 'mailer@example.com', 'smtp_password' => 'secret-app-pass'];
$problems = [];
$problem = static function (array $over) use ($base, &$problems): string {
    $p = (string)Mail::problem($over + $base);
    $problems[] = $p;
    return $p;
};
$checks['no SMTP_HOST: no email, and nothing to complain about'] = Mail::fromConfig([]) === null && Mail::problem([]) === null
    && Mail::problem(['smtp_host' => '  ', 'mail_from_address' => '']) === null;
$checks['a complete configuration gives the SMTP sender'] = Mail::problem($base) === null && Mail::fromConfig($base) instanceof SmtpMailer;
$checks['MAIL_FROM_ADDRESS has to be an address'] = str_contains($problem(['mail_from_address' => '']), 'MAIL_FROM_ADDRESS')
    && str_contains($problem(['mail_from_address' => 'CloudHub']), 'MAIL_FROM_ADDRESS') && Mail::fromConfig(['mail_from_address' => 'x'] + $base) === null;
$checks['SMTP_HOST is a host: no scheme, port or user'] = str_contains($problem(['smtp_host' => 'smtps://smtp.example.com']), 'SMTP_HOST')
    && str_contains($problem(['smtp_host' => 'smtp.example.com:587']), 'SMTP_HOST') && str_contains($problem(['smtp_host' => 'me@smtp.example.com']), 'SMTP_HOST')
    && $problem(['smtp_host' => '[2001:db8::25]']) === '';
$checks['the two ports with a fixed meaning cannot be swapped'] = str_contains($problem(['smtp_port' => 465, 'smtp_encryption' => 'tls']), 'SMTP_PORT=465')
    && str_contains($problem(['smtp_port' => 587, 'smtp_encryption' => 'ssl']), 'SMTP_PORT=587') && str_contains($problem(['smtp_port' => 70000]), 'SMTP_PORT');
$checks['an encryption that is not tls, ssl or none is refused'] = str_contains($problem(['smtp_encryption' => 'starttls']), 'SMTP_ENCRYPTION');
$checks['unencrypted SMTP to the internet is refused'] = str_contains($problem(['smtp_encryption' => 'none', 'smtp_port' => 25]), 'SMTP_ENCRYPTION=none');
$checks['but allowed to this machine or the local network'] = $problem(['smtp_encryption' => 'none', 'smtp_host' => '127.0.0.1', 'smtp_port' => 1025]) === ''
    && $problem(['smtp_encryption' => 'none', 'smtp_host' => 'localhost']) === '' && $problem(['smtp_encryption' => 'none', 'smtp_host' => '192.168.1.10']) === ''
    && $problem(['smtp_encryption' => 'none', 'smtp_host' => '10.0.0.5']) === '' && $problem(['smtp_encryption' => 'none', 'smtp_host' => '::1']) === '';
$checks['a username goes with a password'] = str_contains($problem(['smtp_password' => '']), 'SMTP_USERNAME and SMTP_PASSWORD')
    && str_contains($problem(['smtp_username' => '']), 'SMTP_USERNAME and SMTP_PASSWORD') && $problem(['smtp_username' => '', 'smtp_password' => '']) === '';
$checks['a CA bundle that cannot be read is refused'] = str_contains($problem(['smtp_ca_file' => $scratch.'/no-such-ca.pem']), 'SMTP_CA_FILE');
$checks['problems name settings, never their values'] = array_filter($problems, static fn(string $p): bool =>
    str_contains($p, 'secret-app-pass') || str_contains($p, 'smtp.example.com') || str_contains($p, 'codes@example.com') || str_contains($p, 'no-such-ca')) === [];
$port = static function (array $over) use ($base): string {
    $c = new ScriptedSmtp([]);
    try { Mail::fromConfig($over + $base, $c)?->send('kevin@example.org', 'S', 'B'); } catch (MailException) {}
    return $c->log[0] ?? '';
};
$checks['without SMTP_PORT the encryption picks the port'] = $port([]) === '[open smtp.example.com:587 plain 10s]'
    && $port(['smtp_encryption' => 'ssl']) === '[open smtp.example.com:465 tls 10s]'
    && $port(['smtp_encryption' => 'none', 'smtp_host' => '127.0.0.1']) === '[open 127.0.0.1:25 plain 10s]'
    && $port(['smtp_port' => 2525, 'smtp_timeout_seconds' => 999]) === '[open smtp.example.com:2525 plain 60s]';

// --- telling an administrator why email is off ---------------------------------------

$checks['with mail set up there is nothing to say'] = Mail::diagnose($base) === null;
$checks['no SMTP_HOST says so'] = Mail::diagnose([]) === 'SMTP_HOST is not set in .env, so email is off.';
$checks['an empty SMTP_HOST written twice says that only the first line counts'] =
    str_contains((string)Mail::diagnose(['smtp_host' => ''], ['SMTP_HOST', 'APP_ENV']), 'SMTP_HOST is in .env more than once, and the first one is empty')
    && !str_contains((string)Mail::diagnose(['smtp_host' => ''], ['SMTP_HOST', 'APP_ENV']), 'APP_ENV');
$missingCa = (string)Mail::diagnose(['smtp_ca_file' => $scratch.'/no-such-ca.pem'] + $base);
$checks['a CA bundle that cannot be read is named, with what to check'] = str_starts_with($missingCa, 'SMTP_CA_FILE is set but cannot be read; email is off.')
    && str_contains($missingCa, 'at exactly that path') && !str_contains($missingCa, 'no-such-ca');
$checks['a refused setting is named, and a repeated one noted'] = (string)Mail::diagnose(['smtp_encryption' => 'none', 'smtp_port' => 25] + $base, ['SMTP_PORT'])
    === 'SMTP_ENCRYPTION=none is allowed only for a mail server on this machine or the local network; email is off. SMTP_PORT is in .env more than once, and only the first line counts.';
$diagnosed = [Mail::diagnose(['smtp_password' => ''] + $base), Mail::diagnose(['mail_from_address' => 'nobody'] + $base), $missingCa];
$checks['a diagnosis names settings, never their values'] = array_filter($diagnosed, static fn(?string $d): bool => $d === null
    || str_contains($d, 'secret-app-pass') || str_contains($d, 'smtp.example.com') || str_contains($d, 'mailer@example.com') || str_contains($d, 'nobody')) === [];
$checks['refused credentials say what to check'] = Mail::explain(new MailException(MailException::UNAVAILABLE, 'smtp: AUTH refused (535)'))
    === 'AUTH refused (535): SMTP_USERNAME and SMTP_PASSWORD were not accepted (Gmail needs an app password there)'
    && str_contains(Mail::explain(new MailException(MailException::UNAVAILABLE, 'smtp: AUTH refused (534)')), 'app password');
$checks['other failures say the step and status as the log does'] =
    Mail::explain(new MailException(MailException::UNAVAILABLE, 'smtp: could not connect to smtp.example.com:587 (110 Connection timed out)'))
    === 'could not connect to smtp.example.com:587 (110 Connection timed out)';

@unlink($scratch.'/error.log');
@rmdir($scratch);

$bad = false;
foreach ($checks as $name => $ok) {
    echo ($ok ? '[PASS] ' : '[FAIL] ').$name.PHP_EOL;
    $bad = $bad || !$ok;
}
exit($bad ? 1 : 0);
