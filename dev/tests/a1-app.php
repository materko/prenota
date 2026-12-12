<?php

/**
 * - Test A1: samostatná app (app/) v jednom režime úložiska, sqlite alebo mysql (argument skriptu).
 * - Beží v kontajneri prenota-app-web (dev/app/setup.sh), spúšťa ho dev/tests/a1-app.sh pre oba režimy.
 * - Zmaže konfiguráciu a údaje režimu, spustí setup a založí dve firmy príkazom tenant:create.
 * - Overí register (stav trial a active, filter), oddelenie firiem, chybné skratky a neznámych hostiteľov.
 * - Overí verejnú rezerváciu cez REST s e-mailom a .ics v zachytávači SMTP (dev/app/smtp-sink.py).
 * - Overí prihlásenie (zlé heslo, blokovanie, dobré heslo), obnovu hesla, odhlásenie a token relácie ako v Grave.
 * - Overí obrazovky administrácie podľa roly a kalendár pracovníka len s vlastnými rezerváciami.
 * - Overí stránky jadra (poukážka, QR platba, hodnotenie, odber .ics) a pripomienku z príkazu cron pre každú firmu.
 * - Na konci overí, že log servera a výstupy príkazov neobsahujú heslá ani kľúč, a vypíše „N OK, M FAIL“.
 */

declare(strict_types=1);

use Prenota\App\App;
use Prenota\App\Config;
use Prenota\App\Slug;
use Prenota\App\TenantKernel;
use Prenota\Core\Calendar\Sync\Manager;
use Prenota\Core\Kernel;
use Prenota\Core\Page\LoginPage;

const A1_PORT   = 8095;
const A1_DOMAIN = 'prenota.localhost';
const A1_SRV    = '/srv/prenota';
const A1_MAIL   = '/srv/prenota/mail';
const A1_PASS   = 'a1-Heslo-Test-123';
const A1_PASS2  = 'a1-Nove-Heslo-456';
const A1_API    = '/api/rzv/v1';
const A1_ACME   = 'acme';
const A1_BETA   = 'beta-studio';
const A1_DSN    = 'mysql:host=127.0.0.1;dbname=prenota_app;charset=utf8mb4';

require '/app/app/src/bootstrap.php';
require '/app/dev/standalone/seed.php';

$mode = $argv[1] ?? '';
if (!in_array($mode, ['sqlite', 'mysql'], true)) {
    fwrite(STDERR, "usage: php a1-app.php sqlite|mysql\n");
    exit(2);
}
$dir     = A1_SRV . '/' . $mode;
$cfgFile = $dir . '/app.php';
$data    = $dir . '/data';
$dbPw    = trim((string) file_get_contents(A1_SRV . '/secrets/db.secret'));
$smtpPw  = trim((string) file_get_contents(A1_SRV . '/secrets/smtp.secret'));
putenv('PRENOTA_APP_CONFIG=' . $cfgFile);

$ok      = 0;
$fail    = 0;
$jars    = [];
$outputs = [];
$secrets = [$dbPw, $smtpPw, A1_PASS, A1_PASS2];

/**
 * Text bez známych hesiel (výpis pri chybe).
 */
function a1_mask(string $text): string
{
    global $secrets;
    foreach ($secrets as $s) {
        if ('' !== $s) {
            $text = str_replace($s, '***', $text);
        }
    }
    return $text;
}

function a1_check(string $name, bool $cond, string $info = ''): void
{
    global $ok, $fail, $mode;
    if ($cond) {
        $ok++;
        echo "OK   $mode.$name\n";
    } else {
        $fail++;
        echo "FAIL $mode.$name" . ('' !== $info ? ' – ' . a1_mask(substr($info, 0, 600)) : '') . "\n";
    }
}

/**
 * Príkaz php app/bin/prenota s premennými prostredia; vráti výstup a návratový kód.
 *
 * @param list<string>          $args
 * @param array<string,string>  $env
 * @return array{0:string,1:int}
 */
function a1_cli(array $args, array $env = []): array
{
    global $outputs;
    $env  = array_merge(getenv(), ['PRENOTA_APP_CONFIG' => (string) getenv('PRENOTA_APP_CONFIG')], $env);
    $cmd  = array_merge(['php', '-d', 'display_errors=stderr', '/app/app/bin/prenota'], $args);
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, '/app', $env);
    if (!is_resource($proc)) {
        return ['proc_open failed', 255];
    }
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $rc = proc_close($proc);
    // Upozornenia PHP 8.5 o sqliteCreateCollation (jadro) nie sú výstup príkazu.
    $err = (string) preg_replace('/^(PHP )?Deprecated: .*sqliteCreateCollation.*\n?/m', '', $err);
    $outputs[] = $out . $err;
    return [trim($out . $err), $rc];
}

/**
 * Požiadavka HTTP na server app s hlavičkou Host firmy; klient $who má vlastné cookies.
 *
 * @param array<string,mixed>|string|null $body Pole = JSON, reťazec = formulár.
 * @param list<string>                    $headers
 * @return array{0:int,1:string,2:array<string,string>,3:list<string>}
 */
function a1_http(string $method, string $host, string $path, string $who = '', array|string|null $body = null, array $headers = []): array
{
    global $jars;
    $h = array_merge(['Host: ' . $host . ':' . A1_PORT], $headers);
    if ('' !== $who && !empty($jars[$who])) {
        $pairs = [];
        foreach ($jars[$who] as $k => $v) {
            $pairs[] = $k . '=' . $v;
        }
        $h[] = 'Cookie: ' . implode('; ', $pairs);
    }
    if (is_array($body)) {
        $body = (string) json_encode($body);
        $h[]  = 'Content-Type: application/json';
    } elseif (is_string($body)) {
        $h[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    $out  = [];
    $sets = [];
    $ch   = curl_init('http://127.0.0.1:' . A1_PORT . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => $h,
        CURLOPT_NOBODY         => 'HEAD' === $method,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$out, &$sets): int {
            $p = explode(':', $line, 2);
            if (2 === count($p)) {
                $name = strtolower(trim($p[0]));
                if ('set-cookie' === $name) {
                    $sets[] = trim($p[1]);
                }
                $out[$name] = trim($p[1]);
            }
            return strlen($line);
        },
    ]);
    if (null !== $body) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $res  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ('' !== $who) {
        foreach ($sets as $c) {
            [$pair] = explode(';', $c, 2);
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            if ('' === $v || 'deleted' === $v || 1 === preg_match('/max-age=0|expires=Thu, 01[- ]Jan[- ]1970/i', $c)) {
                unset($jars[$who][trim($k)]);
            } else {
                $jars[$who][trim($k)] = $v;
            }
        }
    }
    return [$code, is_string($res) ? $res : '', $out, $sets];
}

/**
 * REST jadra firmy; token relácie v X-WP-Nonce.
 *
 * @param array<string,mixed>|null $json
 * @return array{0:int,1:mixed}
 */
function a1_api(string $method, string $host, string $route, string $who = '', ?array $json = null, string $token = ''): array
{
    $h = '' !== $token ? ['X-WP-Nonce: ' . $token] : [];
    [$code, $body] = a1_http($method, $host, A1_API . $route, $who, $json, $h);
    return [$code, json_decode($body, true)];
}

function a1_host(string $slug): string
{
    return $slug . '.' . A1_DOMAIN;
}

function a1_base(string $slug): string
{
    return 'http://' . a1_host($slug) . ':' . A1_PORT;
}

/**
 * Cesta z celej adresy firmy.
 */
function a1_path(string $url, string $slug): string
{
    return str_starts_with($url, a1_base($slug)) ? substr($url, strlen(a1_base($slug))) : $url;
}

/**
 * Jadro firmy v tomto procese (rovnaké úložisko ako server).
 */
function a1_kernel(string $slug): Kernel
{
    global $cfgFile;
    Kernel::reset();
    $cfg = Config::load($cfgFile);
    if (null === $cfg) {
        throw new RuntimeException('no config');
    }
    $app    = App::create($cfg);
    $tenant = $app->registry()->get($slug);
    if (null === $tenant) {
        throw new RuntimeException('no tenant ' . $slug);
    }
    return TenantKernel::open($app, $tenant)->kernel;
}

/**
 * Zmení nastavenia firmy (ako uloženie v administrácii).
 *
 * @param array<string,mixed> $changes
 */
function a1_settings(string $slug, array $changes): void
{
    $k = a1_kernel($slug);
    $k->config()->save(array_replace($k->config()->all(), $changes));
}

/**
 * @return list<string>
 */
function a1_mails(): array
{
    $files = glob(A1_MAIL . '/*.eml') ?: [];
    sort($files);
    return $files;
}

/**
 * Rozloží súbor .eml.
 *
 * @return array{subject:string,to:string,from:string,reply:string,auth:string,rcpt:string,body:string,ics:list<string>}
 */
function a1_mail(string $file): array
{
    $raw   = str_replace("\r\n", "\n", (string) file_get_contents($file));
    $parts = explode("\n\n", $raw, 2);
    $head  = preg_replace("/\n[ \t]+/", ' ', $parts[0]) ?? '';
    $get   = static function (string $name) use ($head): string {
        return preg_match('/^' . $name . ':[ \t]*(.*)$/mi', $head, $m) ? trim($m[1]) : '';
    };
    $ics = [];
    if (preg_match_all('#Content-Type: text/calendar.*?\n\n(.*?)\n--#s', $raw, $m)) {
        foreach ($m[1] as $b64) {
            $ics[] = (string) base64_decode(preg_replace('/\s+/', '', $b64) ?? '');
        }
    }
    return [
        'subject' => (string) iconv_mime_decode($get('Subject'), 0, 'UTF-8'),
        'to'      => $get('To'),
        'from'    => (string) iconv_mime_decode($get('From'), 0, 'UTF-8'),
        'reply'   => $get('Reply-To'),
        'auth'    => $get('X-Sink-Auth'),
        'rcpt'    => $get('X-Sink-Rcpt'),
        'body'    => quoted_printable_decode($parts[1] ?? ''),
        'ics'     => $ics,
    ];
}

/**
 * Nové e-maily po akcii.
 *
 * @param list<string> $before
 * @return list<array{subject:string,to:string,from:string,reply:string,auth:string,rcpt:string,body:string,ics:list<string>}>
 */
function a1_new_mails(array $before): array
{
    usleep(300000);
    return array_map('a1_mail', array_values(array_diff(a1_mails(), $before)));
}

/**
 * E-maily pre jedného príjemcu.
 *
 * @param list<array<string,mixed>> $mails
 * @return list<array<string,mixed>>
 */
function a1_to(array $mails, string $email): array
{
    return array_values(array_filter($mails, static fn (array $m): bool => str_contains((string) $m['rcpt'], $email)));
}

/**
 * Objekt window.RZV zo stránky administrácie.
 *
 * @return array<string,mixed>|null
 */
function a1_rzv(string $html): ?array
{
    if (!preg_match('/<script>window\.RZV = (.*?);<\/script>/s', $html, $m)) {
        return null;
    }
    $data = json_decode($m[1], true);
    return is_array($data) ? $data : null;
}

/**
 * Slugy položiek menu administrácie v poradí.
 *
 * @return list<string>
 */
function a1_menu(string $html): array
{
    if (!preg_match('#<nav class="rzv-grav-menu">(.*?)</nav>#s', $html, $m)) {
        return [];
    }
    preg_match_all('#<li[^>]*><a href="[^"]*/admin(?:/([a-z0-9-]+))?"#', $m[1], $all);
    return array_map(static fn (string $s): string => '' === $s ? 'rzv-calendar' : $s, $all[1]);
}

/**
 * Skryté pole formulára.
 */
function a1_field(string $html, string $name): string
{
    return preg_match('/name="' . preg_quote($name, '/') . '" value="([^"]*)"/', $html, $m)
        ? html_entity_decode($m[1], ENT_QUOTES) : '';
}

/**
 * Prihlásenie klienta $who; vráti stav odpovede na POST.
 *
 * @return array{0:int,1:string,2:array<string,string>,3:list<string>}
 */
function a1_login(string $slug, string $who, string $email, string $password, string $path = '/login'): array
{
    [, $html] = a1_http('GET', a1_host($slug), $path, $who);
    return a1_http('POST', a1_host($slug), $path, $who, http_build_query([
        'email' => $email, 'password' => $password, '_wpnonce' => a1_field($html, '_wpnonce'),
    ]));
}

function a1_mysql(): PDO
{
    global $dbPw;
    $pdo = new PDO(A1_DSN, 'prenota', $dbPw, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    return $pdo;
}

// 0. Čisté prostredie režimu: bez konfigurácie, údajov a tabuliek; server odpovie 503.
exec('rm -rf ' . escapeshellarg($dir), $_, $rc);
foreach (a1_mails() as $f) {
    unlink($f);
}
$logStart = is_file(A1_SRV . '/web.log') ? (int) filesize(A1_SRV . '/web.log') : 0;
if ('mysql' === $mode) {
    $pdo = null;
    for ($i = 0; $i < 120 && null === $pdo; $i++) {
        try {
            $pdo = a1_mysql();
        } catch (PDOException $e) {
            usleep(500000);
        }
    }
    a1_check('reset.mysql_ready', null !== $pdo);
    if (null !== $pdo) {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $pdo->exec('DROP TABLE `' . $t . '`');
        }
    }
}
$st = 0;
for ($i = 0; $i < 50 && 0 === $st; $i++) {
    [$st] = a1_http('GET', a1_host(A1_ACME), '/');
    if (0 === $st) {
        usleep(200000);
    }
}
a1_check('reset.unconfigured_503', 503 === $st, "status $st");

// 1. Setup: konfigurácia s právami 600, kľúč sa nevypíše, údaje mimo webového koreňa.
$setup = ['setup', '--no-interaction', '--storage=' . $mode, '--base-domain=' . A1_DOMAIN, '--scheme=http',
    '--port=' . A1_PORT, '--data-dir=' . $data, '--smtp-host=127.0.0.1', '--smtp-port=2525',
    '--smtp-encryption=none', '--smtp-from=noreply@' . A1_DOMAIN, '--smtp-from-name=Prenota',
    '--locale=sk_SK', '--timezone=Europe/Bratislava'];
$env = [];
if ('mysql' === $mode) {
    $setup = array_merge($setup, ['--dsn=' . A1_DSN, '--db-user=prenota', '--smtp-user=a1-smtp']);
    $env   = ['PRENOTA_DB_PASSWORD' => $dbPw, 'PRENOTA_SMTP_PASSWORD' => $smtpPw];
}
[$out, $rc] = a1_cli($setup, $env);
a1_check('setup.rc', 0 === $rc, $out);
$values = is_file($cfgFile) ? require $cfgFile : [];
$secret = (string) ($values['secret'] ?? '');
$secrets[] = $secret;
a1_check('setup.config_600', is_file($cfgFile) && 0600 === (fileperms($cfgFile) & 0777));
a1_check('setup.secret_64', 1 === preg_match('/^[0-9a-f]{64}$/D', $secret));
a1_check('setup.secret_not_printed', '' !== $secret && !str_contains($out, $secret) && !str_contains($out, $dbPw)
    && !str_contains($out, $smtpPw));
a1_check('setup.data_700', is_dir($data) && 0700 === (fileperms($data) & 0777));
a1_check('setup.mode', $mode === ($values['storage']['mode'] ?? ''));
if ('sqlite' === $mode) {
    a1_check('setup.registry_sqlite', is_file($data . '/registry.sqlite'));
} else {
    $tables = a1_mysql()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    a1_check('setup.registry_mysql', in_array('prenota_tenants', $tables, true), implode(',', $tables));
    a1_check('setup.smtp_password_in_config', $smtpPw === ($values['smtp']['password'] ?? ''));
}
[$out, $rc] = a1_cli($setup, $env);
a1_check('setup.no_overwrite', 0 !== $rc && str_contains($out, '--force'), $out);
[$st] = a1_http('GET', a1_host(A1_ACME), '/');
a1_check('setup.unknown_tenant_404', 404 === $st, "status $st");

// 2. Dve firmy príkazom tenant:create: acme (active) a beta-studio (trial 14 dní).
$owner = ['PRENOTA_OWNER_PASSWORD' => A1_PASS];
[$out, $rc] = a1_cli(['tenant:create', A1_ACME, '--name=Salón Acme', '--email=owner@acme.test'], $owner);
a1_check('tenant.create_acme', 0 === $rc && str_contains($out, 'Tenant created: acme (active)'), $out);
[$out, $rc] = a1_cli(['tenant:create', A1_BETA, '--name=Beta Studio', '--email=owner@beta.test', '--status=trial',
    '--trial-days=14', '--plan=start'], $owner);
a1_check('tenant.create_beta_trial', 0 === $rc && str_contains($out, 'Tenant created: beta-studio (trial, trial until '), $out);
$bad = [
    'traversal' => [['tenant:create', '../etc', '--name=X', '--email=x@x.test'], 'Invalid tenant slug'],
    'dot'       => [['tenant:create', 'a.b', '--name=X', '--email=x@x.test'], 'Invalid tenant slug'],
    'upper'     => [['tenant:create', 'Acme2', '--name=X', '--email=x@x.test'], 'Invalid tenant slug'],
    'reserved'  => [['tenant:create', 'www', '--name=X', '--email=x@x.test'], 'Invalid tenant slug'],
    'long'      => [['tenant:create', str_repeat('a', 32), '--name=X', '--email=x@x.test'], 'Invalid tenant slug'],
    'duplicate' => [['tenant:create', A1_ACME, '--name=X', '--email=x@x.test'], 'already exists'],
    'status'    => [['tenant:create', 'gamma', '--name=X', '--email=x@x.test', '--status=gold'], 'Unknown status'],
    'email'     => [['tenant:create', 'gamma', '--name=X', '--email=nie'], 'e-mail'],
];
foreach ($bad as $name => [$args, $msg]) {
    [$out, $rc] = a1_cli($args, $owner);
    a1_check("tenant.reject_$name", 0 !== $rc && str_contains($out, $msg), $out);
}
[$out, $rc] = a1_cli(['tenant:create', 'gamma', '--name=X', '--email=x@x.test'], ['PRENOTA_OWNER_PASSWORD' => 'short']);
a1_check('tenant.reject_short_password', 0 !== $rc, $out);
a1_check('tenant.no_traversal_dirs', !file_exists($dir . '/etc') && !file_exists($data . '/etc')
    && !file_exists($data . '/tenants/gamma') && !file_exists('/srv/etc'));
[$out, $rc] = a1_cli(['tenant:list']);
a1_check('tenant.list', 0 === $rc && str_contains($out, '2 tenant(s)') && 1 === preg_match('/^acme\s+active\s/m', $out)
    && 1 === preg_match('/^beta-studio\s+trial\s+start\s+\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\s+-\s/m', $out), $out);
[$out, $rc] = a1_cli(['tenant:list', '--status=trial']);
a1_check('tenant.list_trial', 0 === $rc && str_contains($out, '1 tenant(s)') && str_contains($out, 'beta-studio')
    && 0 === preg_match('/^acme\s/m', $out), $out);
[$out, $rc] = a1_cli(['tenant:list', '--status=active']);
a1_check('tenant.list_active', 0 === $rc && str_contains($out, '1 tenant(s)') && 1 === preg_match('/^acme\s/m', $out), $out);
[$out, $rc] = a1_cli(['tenant:list', '--status=nope']);
a1_check('tenant.list_bad_status', 0 !== $rc, $out);
$app  = App::create(Config::load($cfgFile) ?? throw new RuntimeException('no config'));
$beta = $app->registry()->get(A1_BETA);
$acme = $app->registry()->get(A1_ACME);
a1_check('registry.trial_dates', null !== $beta && null !== $beta->trialEndsAt
    && 14 * 86400 === strtotime($beta->trialEndsAt . ' UTC') - strtotime($beta->createdAt . ' UTC')
    && null === $beta->paidUntil && 'start' === $beta->plan);
a1_check('registry.active_no_trial', null !== $acme && null === $acme->trialEndsAt && 'active' === $acme->status);
if ('sqlite' === $mode) {
    foreach ([A1_ACME, A1_BETA] as $s) {
        a1_check("storage.sqlite_file.$s", is_file("$data/tenants/$s/prenota.sqlite"));
    }
    a1_check('storage.sqlite_dir_700', 0700 === (fileperms("$data/tenants/acme") & 0777));
} else {
    $tables = a1_mysql()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['t_acme_rzv_bookings', 't_acme_rzv_app_users', 't_beta_studio_rzv_bookings', 't_beta_studio_rzv_app_options']
        as $t) {
        a1_check("storage.mysql_table.$t", in_array($t, $tables, true));
    }
    a1_check('storage.mysql_names_64', [] === array_filter($tables, static fn (string $t): bool => strlen($t) > 64));
    a1_check('storage.mysql_prefix', Slug::mysqlPrefix(A1_BETA) === 't_beta_studio_rzv_');
}
// Zmena stavu trial → active mení len register, údaje ostanú na mieste.
$k     = a1_kernel(A1_BETA);
$users = (int) $k->db()->value('SELECT COUNT(*) FROM ' . $k->db()->table('app_users'));
$app->registry()->setStatus(A1_BETA, 'active', '2027-12-31 00:00:00', 'pro');
$k     = a1_kernel(A1_BETA);
$after = $app->registry()->get(A1_BETA);
a1_check('registry.trial_to_active_keeps_data', 1 === $users && null !== $after && 'active' === $after->status
    && '2027-12-31 00:00:00' === $after->paidUntil
    && 1 === (int) $k->db()->value('SELECT COUNT(*) FROM ' . $k->db()->table('app_users')));
$app->registry()->setStatus(A1_BETA, 'trial');
$k     = a1_kernel(A1_ACME);
$ownerRow = $k->db()->row('SELECT * FROM ' . $k->db()->table('app_users') . ' WHERE email = ?', ['owner@acme.test']) ?? [];
a1_check('account.owner_settings', 'settings' === ($ownerRow['role'] ?? '')
    && password_verify(A1_PASS, (string) ($ownerRow['password_hash'] ?? '')));

// 3. Ukážkové dáta v oboch firmách; beta má inú službu a iný e-mail prevádzky.
foreach ([A1_ACME, A1_BETA] as $s) {
    $k = a1_kernel($s);
    prenota_dev_seed($k);
}
$k = a1_kernel(A1_BETA);
$k->db()->update('services', ['name' => 'Beta Massage'], ['name' => 'Haircut']);
a1_settings(A1_ACME, ['business_email' => 'salon@acme.test', 'qr_enabled' => 1, 'iban' => 'SK0011000000000000000000',
    'bic' => 'TESTSKBX', 'beneficiary' => 'Salón Acme', 'ratings_enabled' => 1, 'ratings_mode' => 'internal']);
a1_settings(A1_BETA, ['business_email' => 'salon@beta.test']);
$k    = a1_kernel(A1_ACME);
$anna = (int) $k->db()->value('SELECT id FROM ' . $k->db()->table('workers') . " WHERE name = 'Anna'");
[$out, $rc] = a1_cli(['user:create', A1_ACME, '--email=anna@acme.test', '--role=worker', '--name=Anna',
    '--worker=' . $anna], ['PRENOTA_USER_PASSWORD' => A1_PASS]);
a1_check('user.create_worker', 0 === $rc && str_contains($out, 'linked to worker ' . $anna), $out);
[$out, $rc] = a1_cli(['user:create', A1_ACME, '--email=manager@acme.test', '--role=manager', '--name=Manažér'],
    ['PRENOTA_USER_PASSWORD' => A1_PASS]);
a1_check('user.create_manager', 0 === $rc, $out);
[$out, $rc] = a1_cli(['user:create', A1_ACME, '--email=manager@acme.test', '--role=manager'],
    ['PRENOTA_USER_PASSWORD' => A1_PASS]);
a1_check('user.reject_duplicate', 0 !== $rc, $out);
[$out, $rc] = a1_cli(['user:list', A1_ACME]);
a1_check('user.list', 0 === $rc && 3 === preg_match_all('/^\d+\s+(settings|manager|worker)\s+\S+@acme\.test$/m', $out)
    && !str_contains($out, '$2y$') && !str_contains($out, '$argon'), $out);

// 4. Hostitelia a súbory: neznáma firma, cudzia doména a nebezpečné mená dajú 404; základná doména má registráciu (F10b).
[$st, $page] = a1_http('GET', A1_DOMAIN, '/');
a1_check('host.base_signup', 200 === $st && str_contains($page, 'name="slug"'), "status $st");
foreach (['nope.' . A1_DOMAIN, 'evil.test', 'acme.evil.test', 'www.' . A1_DOMAIN, '..%2fetc.' . A1_DOMAIN,
    '../etc.' . A1_DOMAIN, 'a.acme.' . A1_DOMAIN, 'acme.' . A1_DOMAIN . '.evil.test'] as $host) {
    [$st] = a1_http('GET', $host, '/');
    a1_check("host.404 $host", 404 === $st, "status $st");
}
[$st, $page] = a1_http('GET', 'ACME.' . A1_DOMAIN, '/');
a1_check('host.case_insensitive', 200 === $st, "status $st");
[$st, $page, $h] = a1_http('GET', a1_host(A1_ACME), '/');
a1_check('public.booking_page', 200 === $st && str_contains($page, 'Salón Acme') && str_contains($page, 'data-config=')
    && str_contains($page, a1_base(A1_ACME) . '/assets/widget.js?ver='), "status $st");
a1_check('public.nosniff', 'nosniff' === ($h['x-content-type-options'] ?? ''));
[$st, $page] = a1_http('GET', a1_host(A1_ACME), '/vouchers');
a1_check('public.vouchers_page', 200 === $st && str_contains($page, 'data-config='), "status $st");
[$st, $js, $h] = a1_http('GET', a1_host(A1_ACME), '/assets/widget.js');
a1_check('asset.widget_js', 200 === $st && str_starts_with($h['content-type'] ?? '', 'application/javascript') && '' !== $js);
[$st] = a1_http('GET', a1_host(A1_ACME), '/admin-ui/shell.css');
a1_check('asset.shell_css', 200 === $st, "status $st");
foreach (['/admin-ui/../app/config/app.php', '/assets/../../app/config/app.php', '/assets/nope.js',
    '/admin-ui/%2e%2e/x.js', '/config/app.php', '/app.php', '/data/registry.sqlite', '/nope'] as $p) {
    [$st, $body] = a1_http('GET', a1_host(A1_ACME), $p);
    a1_check("asset.404 $p", 404 === $st && !str_contains($body, '<?php'), "status $st");
}

// 5. Verejná rezervácia cez REST a e-maily s .ics; firmy sa navzájom nevidia.
[$st, $cat] = a1_api('GET', a1_host(A1_ACME), '/catalog');
$names = array_column(is_array($cat) ? ($cat['services'] ?? []) : [], 'name');
a1_check('rest.catalog_acme', 200 === $st && 'Salón Acme' === ($cat['business'] ?? '') && in_array('Haircut', $names, true)
    && !in_array('Beta Massage', $names, true), json_encode($cat) ?: '');
[$st, $cb] = a1_api('GET', a1_host(A1_BETA), '/catalog');
$bnames = array_column(is_array($cb) ? ($cb['services'] ?? []) : [], 'name');
a1_check('rest.catalog_beta', 200 === $st && 'Beta Studio' === ($cb['business'] ?? '') && in_array('Beta Massage', $bnames, true)
    && !in_array('Haircut', $bnames, true));
$sid = 0;
foreach ($cat['services'] ?? [] as $svc) {
    if ('Haircut' === $svc['name']) {
        $sid = (int) $svc['id'];
    }
}
[$st, $days] = a1_api('GET', a1_host(A1_ACME), "/days?service=$sid");
$date = (string) ($days['days'][0] ?? '');
[$st, $times] = a1_api('GET', a1_host(A1_ACME), "/times?service=$sid&date=$date");
$time = (string) ($times['times'][0] ?? '');
a1_check('rest.slots', '' !== $date && '' !== $time, json_encode([$days, $times]) ?: '');
[$st, $e] = a1_api('GET', a1_host(A1_ACME), '/times?service=' . $sid . '&date=bad');
a1_check('rest.400_sk', 400 === $st && 'rzv_input' === ($e['code'] ?? '') && 'Neplatná požiadavka.' === ($e['message'] ?? ''));
[$st, $e] = a1_api('GET', a1_host(A1_ACME), '/nope');
a1_check('rest.404_shape', 404 === $st && 'rest_no_route' === ($e['code'] ?? ''));
$guest  = 'guest@acme.test';
$person = ['first_name' => 'A1', 'last_name' => 'Hosť', 'email' => $guest, 'phone' => '0905111222'];
$before = a1_mails();
[$st, $b] = a1_api('POST', a1_host(A1_ACME), '/bookings', '', $person + ['service_id' => $sid, 'date' => $date,
    'time' => $time, 'terms' => 1]);
$token = (string) ($b['token'] ?? '');
a1_check('booking.created', 200 === $st && true === ($b['ok'] ?? null) && '' !== $token, "status $st " . json_encode($b));
$mails = a1_new_mails($before);
$gm    = a1_to($mails, $guest);
$sm    = a1_to($mails, 'salon@acme.test');
a1_check('mail.guest', 1 === count($gm), count($mails) . ' mails');
a1_check('mail.guest_subject', isset($gm[0]) && str_contains($gm[0]['subject'], 'Haircut')
    && str_contains($gm[0]['subject'], 'Rezervácia'), (string) ($gm[0]['subject'] ?? ''));
$ics = (string) ($gm[0]['ics'][0] ?? '');
a1_check('mail.guest_ics', str_contains($ics, 'BEGIN:VCALENDAR') && str_contains($ics, 'DTSTART:') && str_contains($ics, 'END:VEVENT'));
a1_check('mail.from_platform', isset($gm[0]) && str_contains($gm[0]['from'], '<noreply@' . A1_DOMAIN . '>')
    && str_contains($gm[0]['from'], 'Salón Acme'), (string) ($gm[0]['from'] ?? ''));
a1_check('mail.reply_to_business', isset($gm[0]) && str_contains($gm[0]['reply'], 'salon@acme.test'), (string) ($gm[0]['reply'] ?? ''));
a1_check('mail.manage_link', isset($gm[0]) && str_contains($gm[0]['body'], a1_base(A1_ACME) . '/?rzv_manage=' . $token));
a1_check('mail.salon', 1 === count($sm) && str_contains((string) $sm[0]['subject'], 'Haircut'), count($sm) . ' salon mails');
a1_check('mail.smtp_auth', isset($gm[0]) && ('mysql' === $mode ? 'a1-smtp' : '') === $gm[0]['auth'], (string) ($gm[0]['auth'] ?? ''));
[$st] = a1_api('GET', a1_host(A1_ACME), '/manage/' . $token);
a1_check('isolation.manage_own_200', 200 === $st, "status $st");
[$st] = a1_api('GET', a1_host(A1_BETA), '/manage/' . $token);
a1_check('isolation.manage_other_404', 404 === $st, "status $st");
$k = a1_kernel(A1_BETA);
a1_check('isolation.booking_not_in_beta', 0 === (int) $k->db()->value('SELECT COUNT(*) FROM ' . $k->db()->table('bookings')
    . ' WHERE token = ?', [$token]));

// 6. Prihlásenie: cookie relácie, zlý token, zlé heslo, dobré heslo s novým ID relácie.
[$st, , $h] = a1_http('GET', a1_host(A1_ACME), '/admin', 'owner');
a1_check('login.admin_redirect', 302 === $st && a1_base(A1_ACME) . '/login?redirect=%2Fadmin' === ($h['location'] ?? ''),
    $h['location'] ?? '');
[$st, , $h] = a1_http('GET', a1_host(A1_ACME), '/admin/rzv-services', 'owner');
a1_check('login.admin_redirect_back', str_contains($h['location'] ?? '', 'redirect=%2Fadmin%2Frzv-services'));
[$st, $html, $h, $sets] = a1_http('GET', a1_host(A1_ACME), '/login', 'owner');
$cookie = (string) ($sets[0] ?? '');
a1_check('login.form', 200 === $st && str_contains($html, '<html lang="sk-SK"') && '' !== a1_field($html, '_wpnonce'), "status $st");
a1_check('login.cookie_flags', str_starts_with($cookie, 'prenota_sid=') && 1 === preg_match('/;\s*HttpOnly/i', $cookie)
    && 1 === preg_match('/;\s*SameSite=Lax/i', $cookie) && 0 === preg_match('/;\s*Secure/i', $cookie)
    && 0 === preg_match('/;\s*domain=/i', $cookie), $cookie);
a1_check('login.frame_headers', 'SAMEORIGIN' === ($h['x-frame-options'] ?? '') && str_contains($h['cache-control'] ?? '', 'no-store'));
$guestSid = (string) ($jars['owner']['prenota_sid'] ?? '');
[$st] = a1_http('POST', a1_host(A1_ACME), '/login', 'owner', http_build_query([
    'email' => 'owner@acme.test', 'password' => A1_PASS, '_wpnonce' => 'bad',
]));
a1_check('login.bad_token_403', 403 === $st, "status $st");
$k       = a1_kernel(A1_ACME);
$invalid = $k->get(LoginPage::class)->invalid();
[$st, $html] = a1_login(A1_ACME, 'owner', 'owner@acme.test', 'wrong-password-1');
a1_check('login.bad_password_401', 401 === $st && str_contains($html, htmlspecialchars($invalid, ENT_QUOTES)), "status $st");
a1_check('login.invalid_sk', 'Invalid email or password.' !== $invalid, $invalid);
[$st, $html] = a1_login(A1_ACME, 'owner', 'nobody@acme.test', A1_PASS);
a1_check('login.unknown_email_401', 401 === $st, "status $st");
[$st, , $h] = a1_login(A1_ACME, 'owner', 'OWNER@acme.test', A1_PASS);
a1_check('login.good_303', 303 === $st && a1_base(A1_ACME) . '/admin' === ($h['location'] ?? ''), "status $st " . ($h['location'] ?? ''));
$sid = (string) ($jars['owner']['prenota_sid'] ?? '');
a1_check('login.session_rotated', '' !== $guestSid && '' !== $sid && $guestSid !== $sid);
[$st, $html] = a1_http('GET', a1_host(A1_ACME), '/admin', 'owner');
a1_check('login.admin_200', 200 === $st, "status $st");
[$st, , $h] = a1_http('GET', a1_host(A1_ACME), '/login', 'owner');
a1_check('login.logged_in_redirect', 302 === $st && str_ends_with($h['location'] ?? '', '/admin'));
[$st, , $h] = a1_login(A1_ACME, 'back', 'manager@acme.test', A1_PASS, '/login?redirect=%2Fadmin%2Frzv-services');
a1_check('login.redirect_back', 303 === $st && a1_base(A1_ACME) . '/admin/rzv-services' === ($h['location'] ?? ''),
    "status $st " . ($h['location'] ?? ''));
[$st, , $h] = a1_login(A1_ACME, 'evil', 'manager@acme.test', A1_PASS, '/login?redirect=' . rawurlencode('//evil.test/admin'));
a1_check('login.redirect_only_admin', 303 === $st && a1_base(A1_ACME) . '/admin' === ($h['location'] ?? ''),
    "status $st " . ($h['location'] ?? ''));

// Blokovanie po 10 neúspešných pokusoch platí len pre jednu firmu.
$codes = [];
for ($i = 0; $i < 10; $i++) {
    [$codes[]] = a1_login(A1_BETA, 'beta', 'owner@beta.test', 'wrong-password-' . $i);
}
a1_check('throttle.first_10_401', [401] === array_values(array_unique($codes)), implode(',', $codes));
[$st, $html] = a1_login(A1_BETA, 'beta', 'owner@beta.test', 'wrong-password-x');
a1_check('throttle.blocked_429', 429 === $st, "status $st");
[$st] = a1_login(A1_BETA, 'beta', 'owner@beta.test', A1_PASS);
a1_check('throttle.good_password_still_429', 429 === $st, "status $st");
[$st] = a1_login(A1_ACME, 'manager', 'manager@acme.test', A1_PASS);
a1_check('throttle.other_tenant_ok', 303 === $st, "status $st");

// 7. Token relácie (CSRF) ako v Grave a WordPresse.
$rzv   = a1_rzv($html = a1_http('GET', a1_host(A1_ACME), '/admin', 'owner')[1]) ?? [];
$tok   = (string) ($rzv['nonce'] ?? '');
$mrzv  = a1_rzv(a1_http('GET', a1_host(A1_ACME), '/admin', 'manager')[1]) ?? [];
$mtok  = (string) ($mrzv['nonce'] ?? '');
$cookieErr = static fn ($e): bool => is_array($e) && 'rest_cookie_invalid_nonce' === ($e['code'] ?? '')
    && 403 === ($e['data']['status'] ?? 0);
a1_check('token.page', 32 === strlen($tok) && 32 === strlen($mtok) && $tok !== $mtok, $tok);
[$st, $e] = a1_api('GET', a1_host(A1_ACME), '/admin/bootstrap', 'owner');
a1_check('token.missing_403', 403 === $st && $cookieErr($e), "status $st");
[$st, $e] = a1_api('POST', a1_host(A1_ACME), '/admin/settings', 'owner', ['x' => 1]);
a1_check('token.missing_post_403', 403 === $st && $cookieErr($e), "status $st");
[$st, $e] = a1_api('GET', a1_host(A1_ACME), '/admin/bootstrap', 'owner', null, 'bad');
a1_check('token.bad_403', 403 === $st && $cookieErr($e), "status $st");
[$st, $e] = a1_api('GET', a1_host(A1_ACME), '/admin/bootstrap', 'owner', null, $mtok);
a1_check('token.other_session_403', 403 === $st && $cookieErr($e), "status $st");
[$st, $e] = a1_api('GET', a1_host(A1_ACME), '/catalog', 'owner', null, 'bad');
a1_check('token.public_bad_403', 403 === $st && $cookieErr($e), "status $st");
[$st] = a1_api('GET', a1_host(A1_ACME), '/catalog', 'owner');
a1_check('token.public_missing_200', 200 === $st, "status $st");
[$st] = a1_api('GET', a1_host(A1_ACME), '/admin/bootstrap', 'owner', null, $tok);
a1_check('token.header_200', 200 === $st, "status $st");
[$st] = a1_http('GET', a1_host(A1_ACME), A1_API . '/admin/bootstrap?_wpnonce=' . $tok, 'owner');
a1_check('token.param_200', 200 === $st, "status $st");
[$st, $e] = a1_api('GET', a1_host(A1_ACME), '/admin/bootstrap', '', null, $tok);
a1_check('token.without_cookie_401', 401 === $st && 'rest_forbidden' === ($e['code'] ?? ''), "status $st");
// Cookie relácie acme na hostiteľovi beta: relácia patrí inej firme.
$jars['cross'] = $jars['owner'];
[$st, , $h] = a1_http('GET', a1_host(A1_BETA), '/admin', 'cross');
a1_check('isolation.session_other_tenant', 302 === $st && str_contains($h['location'] ?? '', '/login'), "status $st");
[$st] = a1_api('GET', a1_host(A1_BETA), '/admin/bootstrap', 'cross', null, $tok);
a1_check('isolation.rest_other_tenant_401', 401 === $st, "status $st");

// 8. Administrácia podľa roly (menu a poradie ako v Grave a WordPresse).
$expected = ['rzv-calendar', 'rzv-bookings', 'rzv-catalog', 'rzv-services', 'rzv-categories', 'rzv-addons', 'rzv-fields',
    'rzv-rentals', 'rzv-workers', 'rzv-blocked', 'rzv-resources', 'rzv-customers', 'rzv-tags', 'rzv-ratings',
    'rzv-payments', 'rzv-coupons', 'rzv-voucher-types', 'rzv-vouchers', 'rzv-stats', 'rzv-health'];
$menu = a1_menu($html);
a1_check('admin.owner_menu', array_merge($expected, ['rzv-sync', 'rzv-settings', 'rzv-users']) === $menu, implode(',', $menu));
a1_check('admin.sk_labels', str_contains($html, '>Zoznam rezervácií</a>') && str_contains($html, '>Nastavenia</a>'));
a1_check('admin.menu_groups', 7 === substr_count($html, 'class="rzv-grav-menu__group"')
    && str_contains($html, '<li class="off" data-slug="rzv-waitlist" aria-disabled="true"><span title="Vypnuté v nastaveniach">Čakacia listina</span>'));
a1_check('admin.logout_link', str_contains($html, a1_base(A1_ACME) . '/logout?_wpnonce=' . $tok));
a1_check('admin.calendar_script', str_contains($html, '/admin-ui/calendar.js'));
a1_check('admin.account', str_contains($html, 'owner@acme.test'));
[$st, $page] = a1_http('GET', a1_host(A1_ACME), '/admin/rzv-settings', 'owner');
a1_check('admin.owner_settings_200', 200 === $st, "status $st");
[$st] = a1_api('GET', a1_host(A1_ACME), '/admin/settings', 'owner', null, $tok);
a1_check('admin.owner_rest_settings_200', 200 === $st, "status $st");
[$st, $page] = a1_http('GET', a1_host(A1_ACME), '/admin', 'manager');
a1_check('admin.manager_menu', $expected === a1_menu($page), implode(',', a1_menu($page)));
[$st] = a1_http('GET', a1_host(A1_ACME), '/admin/rzv-settings', 'manager');
a1_check('admin.manager_settings_403', 403 === $st, "status $st");
[$st] = a1_api('GET', a1_host(A1_ACME), '/admin/settings', 'manager', null, $mtok);
a1_check('admin.manager_rest_settings_403', 403 === $st, "status $st");
[$st] = a1_http('GET', a1_host(A1_ACME), '/admin/BAD..slug', 'manager');
a1_check('admin.bad_slug_404', 404 === $st, "status $st");
[$st] = a1_login(A1_ACME, 'worker', 'anna@acme.test', A1_PASS);
a1_check('admin.worker_login', 303 === $st, "status $st");
[$st, $page] = a1_http('GET', a1_host(A1_ACME), '/admin', 'worker');
$wrzv = a1_rzv($page) ?? [];
$wtok = (string) ($wrzv['nonce'] ?? '');
a1_check('admin.worker_menu', ['rzv-calendar'] === a1_menu($page) && str_contains($page, '>Môj kalendár</a>'), implode(',', a1_menu($page)));
a1_check('admin.worker_me', $anna === (int) ($wrzv['me'] ?? 0), json_encode($wrzv['me'] ?? null) ?: '');
foreach (['rzv-bookings', 'rzv-settings', 'rzv-customers'] as $p) {
    [$st] = a1_http('GET', a1_host(A1_ACME), '/admin/' . $p, 'worker');
    a1_check("admin.worker_$p.403", 403 === $st, "status $st");
}
[$st] = a1_api('GET', a1_host(A1_ACME), '/admin/bootstrap', 'worker', null, $wtok);
a1_check('admin.worker_bootstrap_200', 200 === $st, "status $st");
[$st] = a1_api('GET', a1_host(A1_ACME), '/admin/crud/rzv-customers', 'worker', null, $wtok);
a1_check('admin.worker_crud_403', 403 === $st, "status $st");
$from = (new DateTimeImmutable('monday this week', new DateTimeZone('Europe/Bratislava')))->format('Y-m-d');
$to   = (new DateTimeImmutable('sunday next week', new DateTimeZone('Europe/Bratislava')))->format('Y-m-d');
[$st, $wcal] = a1_api('GET', a1_host(A1_ACME), "/admin/calendar?from=$from&to=$to", 'worker', null, $wtok);
[$st2, $mcal] = a1_api('GET', a1_host(A1_ACME), "/admin/calendar?from=$from&to=$to", 'manager', null, $mtok);
$wids = array_unique(array_map('intval', array_column($wcal['bookings'] ?? [], 'worker_id')));
$mids = array_unique(array_map('intval', array_column($mcal['bookings'] ?? [], 'worker_id')));
a1_check('admin.worker_own_calendar', 200 === $st && [$anna] === array_values($wids), "status $st " . json_encode($wids));
a1_check('admin.manager_all_calendar', 200 === $st2 && count($mids) >= 2, "status $st2 " . json_encode($mids));
[$st, $csv, $h] = a1_http('GET', a1_host(A1_ACME), '/admin/rzv-export?what=customers&_wpnonce=' . $tok, 'owner');
a1_check('admin.export_csv', 200 === $st && str_contains($h['content-disposition'] ?? '', 'attachment'), "status $st");
[$st] = a1_http('GET', a1_host(A1_ACME), '/admin/rzv-export?what=customers&_wpnonce=bad', 'owner');
a1_check('admin.export_bad_token_403', 403 === $st, "status $st");

// 9. Obnova hesla: rovnaká odpoveď pre neznámy e-mail, odkaz raz a hodinu, nové heslo.
[, $html] = a1_http('GET', a1_host(A1_ACME), '/password-reset', 'reset');
$before = a1_mails();
[$st, $html] = a1_http('POST', a1_host(A1_ACME), '/password-reset', 'reset', http_build_query([
    'email' => 'nobody@acme.test', '_wpnonce' => a1_field($html, '_wpnonce'),
]));
$unknownPage = $html;
a1_check('reset.unknown_200_no_mail', 200 === $st && [] === a1_new_mails($before), "status $st");
[$st, $html] = a1_http('POST', a1_host(A1_ACME), '/password-reset', 'reset', http_build_query([
    'email' => 'manager@acme.test', '_wpnonce' => a1_field($html, '_wpnonce'),
]));
$rm   = a1_to(a1_new_mails($before), 'manager@acme.test');
$link = isset($rm[0]) && preg_match('#' . preg_quote(a1_base(A1_ACME), '#') . '(/password-reset\?u=\d+&token=[A-Za-z0-9]+)#', $rm[0]['body'], $m)
    ? $m[1] : '';
a1_check('reset.same_answer', 200 === $st && str_contains($html, 'notice-success') && str_contains($unknownPage, 'notice-success'));
a1_check('reset.mail_link', '' !== $link, (string) ($rm[0]['body'] ?? 'no mail'));
[$st, $html] = a1_http('GET', a1_host(A1_ACME), $link, 'reset');
a1_check('reset.form_200', 200 === $st && str_contains($html, 'name="password"'), "status $st");
[$st, $html2] = a1_http('POST', a1_host(A1_ACME), $link, 'reset', http_build_query([
    'password' => 'short', '_wpnonce' => a1_field($html, '_wpnonce'),
]));
a1_check('reset.short_400', 400 === $st, "status $st");
[$st, , $h] = a1_http('POST', a1_host(A1_ACME), $link, 'reset', http_build_query([
    'password' => A1_PASS2, '_wpnonce' => a1_field($html, '_wpnonce'),
]));
a1_check('reset.done_303', 303 === $st && str_ends_with($h['location'] ?? '', '/login?changed=1'), "status $st");
[$st] = a1_http('GET', a1_host(A1_ACME), $link, 'reset');
a1_check('reset.link_once_400', 400 === $st, "status $st");
[$st] = a1_login(A1_ACME, 'reset2', 'manager@acme.test', A1_PASS);
a1_check('reset.old_password_401', 401 === $st, "status $st");
[$st] = a1_login(A1_ACME, 'reset2', 'manager@acme.test', A1_PASS2);
a1_check('reset.new_password_303', 303 === $st, "status $st");

// 10. Stránky jadra: poukážka, QR platba, hodnotenie a odber .ics (adresy z TenantUrls).
$k = a1_kernel(A1_ACME);
$typeId = $k->db()->insert('voucher_types', ['name' => 'A1 Poukážka', 'kind' => 'value', 'value' => 25, 'price' => 25,
    'sell_online' => 1, 'active' => 1]);
$before = a1_mails();
[$st, $order] = a1_api('POST', a1_host(A1_ACME), '/vouchers/order', '', ['type_id' => $typeId, 'buyer_name' => 'A1 Kupujúci',
    'buyer_email' => 'buyer@acme.test', 'recipient' => 'Žofia', 'terms' => 1]);
$vurl = (string) ($order['url'] ?? '');
a1_check('voucher.order', 200 === $st && 1 === preg_match('#^' . preg_quote(a1_base(A1_ACME), '#') . '/\?rzv_voucher=[a-zA-Z0-9]{20,64}$#D', $vurl),
    "status $st " . json_encode($order));
$r = a1_http('GET', a1_host(A1_ACME), a1_path($vurl, A1_ACME));
a1_check('voucher.page', 200 === $r[0] && str_contains($r[1], 'Žofia') && 'noindex' === ($r[2]['x-robots-tag'] ?? '')
    && 'Wed, 11 Jan 1984 05:00:00 GMT' === ($r[2]['expires'] ?? ''), "status $r[0]");
[$st, $body] = a1_http('GET', a1_host(A1_ACME), '/?rzv_voucher=' . str_repeat('x', 32));
a1_check('voucher.unknown_normal_page', 200 === $st && str_contains($body, 'data-config='), "status $st");
$qr = '';
foreach (a1_to(a1_new_mails($before), 'buyer@acme.test') as $mm) {
    if (preg_match('#' . preg_quote(a1_base(A1_ACME) . A1_API, '#') . '/qr/\d+\?k=[a-f0-9]+#', $mm['body'], $m)) {
        $qr = $m[0];
    }
}
a1_check('qr.mail_link', '' !== $qr);
$r = a1_http('GET', a1_host(A1_ACME), a1_path($qr, A1_ACME));
a1_check('qr.page', 200 === $r[0] && str_contains($r[1], 'data-qr="') && str_contains($r[1], a1_base(A1_ACME) . '/assets/vendor/qrcode.js'),
    "status $r[0]");
$past = new DateTimeImmutable('-2 days', new DateTimeZone('Europe/Bratislava'));
$k    = a1_kernel(A1_ACME);
$k->db()->update('bookings', ['status' => 'completed', 'start_at' => $past->format('Y-m-d 09:00:00'),
    'end_at' => $past->format('Y-m-d 10:00:00')], ['token' => $token]);
$r = a1_http('GET', a1_host(A1_ACME), '/?rzv_rate=' . $token);
a1_check('rating.form', 200 === $r[0] && str_contains($r[1], 'name="stars"'), "status $r[0]");
$r = a1_http('POST', a1_host(A1_ACME), '/?rzv_rate=' . $token, '', http_build_query(['stars' => 5, 'comment' => 'Výborné']));
$k     = a1_kernel(A1_ACME);
$stars = (int) $k->db()->value('SELECT r.stars FROM ' . $k->db()->table('ratings') . ' r JOIN ' . $k->db()->table('bookings')
    . ' b ON b.id = r.booking_id WHERE b.token = ?', [$token]);
a1_check('rating.saved', 200 === $r[0] && 5 === $stars && str_contains($r[1], '★★★★★'), "status $r[0] stars $stars");
$feed = $k->get(Manager::class)->feedUrl(0);
a1_check('ical.url', str_starts_with($feed, a1_base(A1_ACME) . '/?rzv_ical=0-'), $feed);
$r = a1_http('GET', a1_host(A1_ACME), a1_path($feed, A1_ACME));
a1_check('ical.feed', 200 === $r[0] && str_starts_with($r[1], 'BEGIN:VCALENDAR') && str_contains($r[1], 'END:VEVENT')
    && 'text/calendar; charset=utf-8' === ($r[2]['content-type'] ?? ''), "status $r[0]");
$r = a1_http('GET', a1_host(A1_BETA), a1_path($feed, A1_ACME));
a1_check('ical.other_tenant_404', 404 === $r[0], "status $r[0]");
$r = a1_http('GET', a1_host(A1_ACME), '/?rzv_ical=bad');
a1_check('ical.bad_404', 404 === $r[0] && '' === $r[1], "status $r[0]");

// 11. Cron: pripomienka pre každú firmu jedným príkazom (systémový cron každú minútu).
$remind = [];
foreach ([A1_ACME, A1_BETA] as $s) {
    $k   = a1_kernel($s);
    $db  = $k->db();
    $now = $k->clock()->now();
    $svc = (int) $db->value('SELECT id FROM ' . $db->table('services') . ' ORDER BY id LIMIT 1');
    $wid = (int) $db->value('SELECT id FROM ' . $db->table('workers') . ' ORDER BY id LIMIT 1');
    $cid = $db->insert('customers', ['first_name' => 'Pripomienka', 'last_name' => $s, 'email' => "remind@$s.test",
        'created_at' => $k->localTime($now - 86400)]);
    $remind[$s] = $db->insert('bookings', ['token' => bin2hex(random_bytes(16)), 'customer_id' => $cid,
        'service_id' => $svc, 'worker_id' => $wid, 'start_at' => $k->localTime($now + 6 * 3600),
        'end_at' => $k->localTime($now + 7 * 3600), 'status' => 'confirmed', 'price' => 10,
        'created_at' => $k->localTime($now - 2 * 86400), 'updated_at' => $k->localTime($now - 2 * 86400)]);
}
Kernel::reset();
$before = a1_mails();
[$out, $rc] = a1_cli(['cron', '--force']);
a1_check('cron.rc', 0 === $rc && 1 === preg_match('/^acme: tick/m', $out) && 1 === preg_match('/^beta-studio: tick/m', $out), $out);
$mails = a1_new_mails($before);
foreach ([A1_ACME, A1_BETA] as $s) {
    $k = a1_kernel($s);
    $flag = (int) $k->db()->value('SELECT reminder_sent FROM ' . $k->db()->table('bookings') . ' WHERE id = ?', [$remind[$s]]);
    $rem  = a1_to($mails, "remind@$s.test");
    a1_check("cron.reminder.$s", $flag > 0 && 1 === count($rem), "flag $flag, " . count($rem) . ' mails');
    a1_check("cron.reminder_from.$s", isset($rem[0]) && str_contains($rem[0]['from'], 'acme' === $s ? 'Salón Acme' : 'Beta Studio'));
}
[$out, $rc] = a1_cli(['cron']);
a1_check('cron.not_due_again', 0 === $rc && 2 === preg_match_all('/: no tick due/', $out), $out);
[$out, $rc] = a1_cli(['cron', '--tenant=../etc']);
a1_check('cron.bad_tenant', 0 !== $rc, $out);
[$out, $rc] = a1_cli(['tenant:migrate']);
a1_check('cli.migrate', 0 === $rc && str_contains($out, 'acme: migrated') && str_contains($out, 'beta-studio: migrated'), $out);

// 12. Odhlásenie a čistota logov.
[$st] = a1_http('GET', a1_host(A1_ACME), '/logout', 'owner');
a1_check('logout.without_token_403', 403 === $st, "status $st");
[$st, , $h] = a1_http('GET', a1_host(A1_ACME), '/logout?_wpnonce=' . $tok, 'owner');
a1_check('logout.303', 303 === $st && str_ends_with($h['location'] ?? '', '/login'), "status $st");
[$st] = a1_http('GET', a1_host(A1_ACME), '/admin', 'owner');
a1_check('logout.admin_redirect', 302 === $st, "status $st");
[$st] = a1_api('GET', a1_host(A1_ACME), '/admin/bootstrap', 'owner', null, $tok);
a1_check('logout.rest_401', 401 === $st, "status $st");
clearstatcache();
$log = is_file(A1_SRV . '/web.log') ? (string) file_get_contents(A1_SRV . '/web.log', false, null, $logStart) : '';
$all = $log . implode("\n", $outputs);
$leak = array_filter($secrets, static fn (string $s): bool => '' !== $s && str_contains($all, $s));
a1_check('log.no_secrets', [] === $leak, count($leak) . ' secret(s) found');
$logLines = array_filter(explode("\n", $log), static fn (string $l): bool => '' !== trim($l)
    && !str_contains($l, 'sqliteCreateCollation'));
a1_check('log.no_php_errors', 0 === preg_match('/PHP (Fatal|Warning|Parse|Notice)|Uncaught/', implode("\n", $logLines)),
    implode("\n", array_slice($logLines, 0, 5)));
Kernel::reset();

echo "$mode: $ok OK, $fail FAIL\n";
exit($fail > 0 ? 1 : 0);
