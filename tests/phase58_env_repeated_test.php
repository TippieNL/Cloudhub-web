<?php
declare(strict_types=1);

/**
 * A setting written twice in .env: the first line counts, and the server says
 * so to an administrator rather than leaving email off with no reason shown.
 *
 * The usual way in is pasting a filled-in section below the one it was meant
 * to replace: the old, empty SMTP_HOST then stays in charge. The real
 * config/bootstrap.php runs here, in a project of its own under the system
 * temp directory, with a .env written for each case.
 */
$root = dirname(__DIR__);
$work = sys_get_temp_dir().'/cloudhub-p58-'.bin2hex(random_bytes(4));
mkdir($work.'/config', 0775, true);
foreach (glob($root.'/config/*.php') ?: [] as $file) copy($file, $work.'/config/'.basename($file));
symlink($root.'/src', $work.'/src');
symlink($root.'/vendor', $work.'/vendor');
file_put_contents($work.'/probe.php', <<<'PHP'
<?php
require __DIR__.'/config/bootstrap.php';
echo json_encode(['host' => $config['smtp_host'], 'repeated' => $config['env_repeated'],
    'mail' => CloudHub\Services\Mail\Mail::fromConfig($config) !== null,
    'why' => CloudHub\Services\Mail\Mail::diagnose($config, $config['env_repeated'])]);
PHP);

/** Boot with this .env, in a clean environment; what the server made of it. */
$boot = static function (string $env) use ($work): array {
    file_put_contents($work.'/.env', $env);
    $out = shell_exec('env -i PATH='.escapeshellarg((string)getenv('PATH')).' '.escapeshellarg(PHP_BINARY).' '.escapeshellarg($work.'/probe.php').' 2>&1');
    return json_decode((string)$out, true) ?: ['error' => (string)$out];
};
$filled = "SMTP_HOST=smtp.gmail.com\nSMTP_PORT=587\nSMTP_ENCRYPTION=tls\nSMTP_USERNAME=someone@gmail.com\n"
    ."SMTP_PASSWORD=abcdefghijklmnop\nMAIL_FROM_ADDRESS=someone@gmail.com\n";
$checks = [];

$pasted = $boot("APP_ENV=production\n# the section as shipped\nSMTP_HOST=\nSMTP_PORT=587\n\n# pasted in below it\n".$filled);
$checks['pasted below the old section, the old empty SMTP_HOST still counts'] = ($pasted['host'] ?? null) === '' && ($pasted['mail'] ?? null) === false;
$checks['and the settings written twice are noted'] = ($pasted['repeated'] ?? null) === ['SMTP_HOST', 'SMTP_PORT'];
$checks['so the reason given is the repeat, not a missing setting'] = str_contains((string)($pasted['why'] ?? ''), 'SMTP_HOST is in .env more than once, and the first one is empty');

$once = $boot("APP_ENV=production\n".$filled);
$checks['written once, it is read, nothing is noted, and nothing is wrong'] = ($once['host'] ?? null) === 'smtp.gmail.com'
    && ($once['repeated'] ?? null) === [] && ($once['mail'] ?? null) === true && array_key_exists('why', $once) && $once['why'] === null;

$comments = $boot("# SMTP_HOST=commented.example\n#SMTP_HOST=\n".$filled);
$checks['commented-out lines are not repeats'] = ($comments['repeated'] ?? null) === [] && ($comments['host'] ?? null) === 'smtp.gmail.com';

array_map('unlink', array_merge(glob($work.'/config/*') ?: [], glob($work.'/logs/*') ?: [], glob($work.'/storage/files/*') ?: []));
foreach ([$work.'/storage/files', $work.'/storage', $work.'/logs', $work.'/config'] as $dir) @rmdir($dir);
foreach (['src', 'vendor'] as $link) @unlink($work.'/'.$link);
@unlink($work.'/.env'); @unlink($work.'/probe.php'); @rmdir($work);

$bad = false;
foreach ($checks as $name => $ok) { echo ($ok ? '[PASS] ' : '[FAIL] ').$name.PHP_EOL; $bad = $bad || !$ok; }
if ($bad) echo json_encode(['pasted' => $pasted, 'once' => $once, 'comments' => $comments], JSON_PRETTY_PRINT).PHP_EOL;
exit($bad ? 1 : 0);
