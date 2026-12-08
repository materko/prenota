<?php

/**
 * - Test A2: registrácia firiem, skúšobná doba, stavy firmy, správa platformy a účty firmy v samostatnej app (F10b).
 * - Beží v kontajneri prenota-app-web (dev/app/setup.sh) v jednom režime úložiska; spúšťa ho dev/tests/a2-app-signup.sh.
 * - Zmaže konfiguráciu a údaje režimu, spustí setup a firmu acme založí príkazom tenant:create.
 * - Registrácia: chyby polí, rezervovaná a obsadená adresa, skryté pole, limit pokusov a e-mail s odkazom.
 * - Overenie: zlý, starý a použitý odkaz, firma v stave trial s dátumom konca, prihlásenie vlastníka a pruh skúšky.
 * - Čas sa posúva dátumami v registri: upozornenia 7, 1 a 0 dní, expired len na čítanie, limit e-mailov a past_due.
 * - Pozastavenie bez prihlásenia, zmazanie len jednej firmy (najprv dry-run) a čistenie čakajúcich registrácií.
 * - Správa platformy (prihlásenie, zoznam, filter, aktivácia, pozastavenie, obnovenie) a účty firmy (pracovník).
 * - Na konci overí, že log neobsahuje heslá ani upozornenia PHP, a vypíše „N OK, M FAIL“.
 */

declare(strict_types=1);

use Prenota\App\App;
use Prenota\App\Config;
use Prenota\App\Signups;
use Prenota\App\Slug;
use Prenota\App\Tenant;
use Prenota\App\TenantKernel;
use Prenota\Core\Kernel;

const A2_PORT   = 8095;
const A2_DOMAIN = 'prenota.localhost';
const A2_ADMIN  = 'admin.prenota.localhost';
const A2_SRV    = '/srv/prenota';
const A2_MAIL   = '/srv/prenota/mail';
const A2_PASS   = 'a2-Heslo-Test-123';
const A2_PASS2  = 'a2-Nove-Heslo-456';
const A2_API    = '/api/rzv/v1';
const A2_DSN    = 'mysql:host=127.0.0.1;dbname=prenota_app;charset=utf8mb4';
const A2_NEW    = 'novy-salon';
const A2_OWNER  = 'eva@novy.test';
const A2_TZ     = 'Europe/Bratislava';

require '/app/app/src/bootstrap.php';
require '/app/dev/standalone/seed.php';

$mode = $argv[1] ?? '';
if (!in_array($mode, ['sqlite', 'mysql'], true)) {
    fwrite(STDERR, "usage: php a2-app-signup.php sqlite|mysql\n");
    exit(2);
}
$dir     = A2_SRV . '/' . $mode;
$cfgFile = $dir . '/app.php';
$data    = $dir . '/data';
$dbPw    = trim((string) file_get_contents(A2_SRV . '/secrets/db.secret'));
putenv('PRENOTA_APP_CONFIG=' . $cfgFile);

$ok      = 0;
$fail    = 0;
$jars    = [];
$outputs = [];
$secrets = [$dbPw, A2_PASS, A2_PASS2];

function a2_mask(string $text): string
{
    global $secrets;
    foreach ($secrets as $s) {
        if ('' !== $s) {
            $text = str_replace($s, '***', $text);
        }
    }
    return $text;
}

function a2_check(string $name, bool $cond, string $info = ''): void
{
    global $ok, $fail, $mode;
    if ($cond) {
        $ok++;
        echo "OK   $mode.$name\n";
    } else {
        $fail++;
        echo "FAIL $mode.$name" . ('' !== $info ? ' – ' . a2_mask(substr($info, 0, 600)) : '') . "\n";
    }
}

/**
 * @param list<string>         $args
 * @param array<string,string> $env
 * @return array{0:string,1:int}
 */
function a2_cli(array $args, array $env = []): array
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
    $rc        = proc_close($proc);
    $outputs[] = $out . $err;
    return [trim($out . $err), $rc];
}

/**
 * Požiadavka HTTP s hlavičkou Host; klient $who má vlastné cookies (jeden klient = jeden hostiteľ).
 *
 * @param array<string,mixed>|string|null $body
 * @param list<string>                    $headers
 * @return array{0:int,1:string,2:array<string,string>}
 */
function a2_http(string $method, string $host, string $path, string $who = '', array|string|null $body = null, array $headers = []): array
{
    global $jars;
    $h = array_merge(['Host: ' . $host . ':' . A2_PORT], $headers);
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
    $ch   = curl_init('http://127.0.0.1:' . A2_PORT . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => $h,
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
    return [$code, is_string($res) ? $res : '', $out];
}

/**
 * @param array<string,mixed>|null $json
 * @return array{0:int,1:mixed}
 */
function a2_api(string $method, string $slug, string $route, string $who = '', ?array $json = null, string $token = ''): array
{
    $h = '' !== $token ? ['X-WP-Nonce: ' . $token] : [];
    [$code, $body] = a2_http($method, a2_host($slug), A2_API . $route, $who, $json, $h);
    return [$code, json_decode($body, true)];
}

function a2_host(string $slug): string
{
    return $slug . '.' . A2_DOMAIN;
}

function a2_base(string $host): string
{
    return 'http://' . $host . ':' . A2_PORT;
}

function a2_app(): App
{
    global $cfgFile;
    Kernel::reset();
    $cfg = Config::load($cfgFile);
    if (null === $cfg) {
        throw new RuntimeException('no config');
    }
    return App::create($cfg);
}

function a2_kernel(string $slug): Kernel
{
    $app    = a2_app();
    $tenant = $app->registry()->get($slug);
    if (null === $tenant) {
        throw new RuntimeException('no tenant ' . $slug);
    }
    return TenantKernel::open($app, $tenant)->kernel;
}

function a2_tenant(string $slug): ?Tenant
{
    return a2_app()->registry()->get($slug);
}

/**
 * @param array<string,string|list<string>|null> $changes
 */
function a2_set(string $slug, array $changes): void
{
    a2_app()->registry()->update($slug, $changes);
}

/**
 * Dátum registra (UTC) z času v sekundách.
 */
function a2_utc(int $ts): string
{
    return gmdate('Y-m-d H:i:s', $ts);
}

/**
 * Čas v sekundách pre miestny dátum + dni a hodinu (pásmo firmy).
 */
function a2_local(int $days, string $time): int
{
    return (new DateTimeImmutable('today ' . $time, new DateTimeZone(A2_TZ)))->modify('+' . $days . ' days')->getTimestamp();
}

/**
 * @return list<string>
 */
function a2_mails(): array
{
    $files = glob(A2_MAIL . '/*.eml') ?: [];
    sort($files);
    return $files;
}

/**
 * @return array{subject:string,to:string,from:string,rcpt:string,body:string}
 */
function a2_mail(string $file): array
{
    $raw   = str_replace("\r\n", "\n", (string) file_get_contents($file));
    $parts = explode("\n\n", $raw, 2);
    $head  = preg_replace("/\n[ \t]+/", ' ', $parts[0]) ?? '';
    $get   = static function (string $name) use ($head): string {
        return preg_match('/^' . $name . ':[ \t]*(.*)$/mi', $head, $m) ? trim($m[1]) : '';
    };
    return [
        'subject' => (string) iconv_mime_decode($get('Subject'), 0, 'UTF-8'),
        'to'      => $get('To'),
        'from'    => (string) iconv_mime_decode($get('From'), 0, 'UTF-8'),
        'rcpt'    => $get('X-Sink-Rcpt'),
        'body'    => quoted_printable_decode($parts[1] ?? ''),
    ];
}

/**
 * @param list<string> $before
 * @return list<array{subject:string,to:string,from:string,rcpt:string,body:string}>
 */
function a2_new_mails(array $before): array
{
    usleep(300000);
    return array_map('a2_mail', array_values(array_diff(a2_mails(), $before)));
}

/**
 * @param list<array<string,string>> $mails
 * @return list<array<string,string>>
 */
function a2_to(array $mails, string $email): array
{
    return array_values(array_filter($mails, static fn (array $m): bool => str_contains($m['rcpt'], $email)));
}

/**
 * @return array<string,mixed>|null
 */
function a2_rzv(string $html): ?array
{
    if (!preg_match('/<script>window\.RZV = (.*?);<\/script>/s', $html, $m)) {
        return null;
    }
    $d = json_decode($m[1], true);
    return is_array($d) ? $d : null;
}

/**
 * @return list<string>
 */
function a2_menu(string $html): array
{
    if (!preg_match('#<nav class="rzv-grav-menu">(.*?)</nav>#s', $html, $m)) {
        return [];
    }
    preg_match_all('#<li[^>]*><a href="[^"]*/admin(?:/([a-z0-9-]+))?"#', $m[1], $all);
    return array_map(static fn (string $s): string => '' === $s ? 'rzv-calendar' : $s, $all[1]);
}

function a2_field(string $html, string $name): string
{
    return preg_match('/name="' . preg_quote($name, '/') . '" value="([^"]*)"/', $html, $m)
        ? html_entity_decode($m[1], ENT_QUOTES) : '';
}

/**
 * Prihlásenie účtu firmy; vráti stav POST.
 */
function a2_login(string $slug, string $who, string $email, string $password): int
{
    [, $html] = a2_http('GET', a2_host($slug), '/login', $who);
    [$st] = a2_http('POST', a2_host($slug), '/login', $who, http_build_query([
        'email' => $email, 'password' => $password, '_wpnonce' => a2_field($html, '_wpnonce'),
    ]));
    return $st;
}

/**
 * Odoslanie formulára registrácie (s tokenom z novej stránky formulára).
 *
 * @param array<string,string> $fields
 * @return array{0:int,1:string}
 */
function a2_signup(array $fields): array
{
    [, $html] = a2_http('GET', A2_DOMAIN, '/', 'signup');
    [$st, $body] = a2_http('POST', A2_DOMAIN, '/signup', 'signup', http_build_query($fields + [
        '_token' => a2_field($html, '_token'),
    ]));
    return [$st, $body];
}

function a2_mysql(): PDO
{
    global $dbPw;
    return new PDO(A2_DSN, 'prenota', $dbPw, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

/**
 * Tabuľky firmy v MySQL, alebo súbor SQLite (počet ≥ 1 = údaje existujú).
 */
function a2_data_count(string $slug): int
{
    global $mode, $data;
    if ('sqlite' === $mode) {
        return is_file($data . '/tenants/' . $slug . '/prenota.sqlite') ? 1 : 0;
    }
    $like = addcslashes(Slug::mysqlPrefix($slug), '_%\\') . '%';
    $st   = a2_mysql()->prepare('SHOW TABLES LIKE ?');
    $st->execute([$like]);
    $own = array_map(static fn (string $t): string => Slug::mysqlPrefix($slug) . $t, Prenota\App\Storage::schemaTables());
    return count(array_intersect($own, $st->fetchAll(PDO::FETCH_COLUMN)));
}

function a2_clear_rate_limits(): void
{
    global $data;
    foreach (glob($data . '/platform/cache/*') ?: [] as $f) {
        @unlink($f);
    }
}

/**
 * Nová rezervácia cez verejné REST; vráti [stav, odpoveď].
 *
 * @return array{0:int,1:mixed}
 */
function a2_book(string $slug, string $email, int $offset = 0): array
{
    [, $cat] = a2_api('GET', $slug, '/catalog');
    $sid = 0;
    foreach ((is_array($cat) ? $cat['services'] ?? [] : []) as $svc) {
        if ('Haircut' === $svc['name']) {
            $sid = (int) $svc['id'];
        }
    }
    [, $days]  = a2_api('GET', $slug, "/days?service=$sid");
    $date      = (string) ($days['days'][0] ?? '');
    [, $times] = a2_api('GET', $slug, "/times?service=$sid&date=$date");
    $time      = (string) ($times['times'][$offset] ?? '');
    return a2_api('POST', $slug, '/bookings', '', [
        'first_name' => 'A2', 'last_name' => 'Hosť', 'email' => $email, 'phone' => '0905111222',
        'service_id' => $sid, 'date' => $date, 'time' => $time, 'terms' => 1,
    ]);
}

// 0. Čisté prostredie režimu.
exec('rm -rf ' . escapeshellarg($dir));
foreach (a2_mails() as $f) {
    unlink($f);
}
$logStart = is_file(A2_SRV . '/web.log') ? (int) filesize(A2_SRV . '/web.log') : 0;
if ('mysql' === $mode) {
    $pdo = null;
    for ($i = 0; $i < 120 && null === $pdo; $i++) {
        try {
            $pdo = a2_mysql();
        } catch (PDOException $e) {
            usleep(500000);
        }
    }
    a2_check('reset.mysql_ready', null !== $pdo);
    if (null !== $pdo) {
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $pdo->exec('DROP TABLE `' . $t . '`');
        }
    }
}
$st = 0;
for ($i = 0; $i < 50 && 0 === $st; $i++) {
    [$st] = a2_http('GET', A2_DOMAIN, '/');
    if (0 === $st) {
        usleep(200000);
    }
}
a2_check('reset.unconfigured_503', 503 === $st, "status $st");

// 1. Setup s menšími limitmi pre test (konfigurácia bez zmeny kódu) a firma acme.
$setup = ['setup', '--no-interaction', '--storage=' . $mode, '--base-domain=' . A2_DOMAIN, '--scheme=http',
    '--port=' . A2_PORT, '--data-dir=' . $data, '--smtp-host=127.0.0.1', '--smtp-port=2525',
    '--smtp-encryption=none', '--smtp-from=noreply@' . A2_DOMAIN, '--smtp-from-name=Prenota',
    '--locale=sk_SK', '--timezone=' . A2_TZ];
$env = [];
if ('mysql' === $mode) {
    $setup = array_merge($setup, ['--dsn=' . A2_DSN, '--db-user=prenota']);
    $env   = ['PRENOTA_DB_PASSWORD' => $dbPw];
}
[$out, $rc] = a2_cli($setup, $env);
a2_check('setup.rc', 0 === $rc, $out);
$values = is_file($cfgFile) ? require $cfgFile : [];
$secrets[] = (string) ($values['secret'] ?? '');
a2_check('setup.lifecycle_defaults', 30 === ($values['lifecycle']['trial_days'] ?? 0)
    && [7, 1, 0] === ($values['lifecycle']['trial_warn_days'] ?? []) && 60 === ($values['lifecycle']['retention_days'] ?? 0)
    && 50 === ($values['lifecycle']['trial_mail_limit'] ?? 0), json_encode($values['lifecycle'] ?? []) ?: '');
$values['lifecycle']['trial_mail_limit'] = 3;
$values['signup']['per_ip_hour']         = 6;
$values['signup']['resend_per_ip_hour']  = 2;
$values['signup']['terms_url']           = 'https://prenota.test/podmienky';
$values['platform']['login_per_ip_hour'] = 3;
$values['platform']['pay_url']           = 'https://prenota.test/platba';
Config::write($cfgFile, $values);
[$out, $rc] = a2_cli(['tenant:create', 'acme', '--name=Salón Acme', '--email=owner@acme.test'], ['PRENOTA_OWNER_PASSWORD' => A2_PASS]);
a2_check('setup.acme', 0 === $rc, $out);
prenota_dev_seed(a2_kernel('acme'));
Kernel::reset();

// 2. Registrácia: formulár na základnej doméne, chyby, rezervované a obsadené adresy, skryté pole, limit.
[$st, $html, $h] = a2_http('GET', A2_DOMAIN, '/', 'signup');
a2_check('signup.form_200', 200 === $st && str_contains($html, 'name="slug"') && str_contains($html, 'name="website"')
    && 64 === strlen(a2_field($html, '_token')), "status $st");
a2_check('signup.headers', 'noindex' === ($h['x-robots-tag'] ?? '') && 'DENY' === ($h['x-frame-options'] ?? '')
    && str_contains($h['content-security-policy'] ?? '', "frame-ancestors 'none'"));
a2_check('signup.terms_link', str_contains($html, 'href="https://prenota.test/podmienky"'));
a2_check('signup.sk', str_contains($html, 'lang="sk-SK"') && str_contains($html, 'Zaregistrujte'), substr($html, 0, 300));
[$st] = a2_http('GET', 'www.' . A2_DOMAIN, '/');
a2_check('signup.www_404', 404 === $st, "status $st");
[$st] = a2_http('GET', A2_DOMAIN, '/admin');
a2_check('signup.other_path_404', 404 === $st, "status $st");
$good = ['business' => 'Nový salón', 'slug' => A2_NEW, 'owner' => 'Eva Nová', 'email' => A2_OWNER,
    'password' => A2_PASS, 'terms' => '1'];
[$st] = a2_http('POST', A2_DOMAIN, '/signup', 'signup', http_build_query($good + ['_token' => 'bad']));
a2_check('signup.bad_token_403', 403 === $st, "status $st");
$before = a2_mails();
[$st, $html] = a2_signup(['business' => '', 'slug' => 'X', 'owner' => '', 'email' => 'zle', 'password' => 'kratke']);
a2_check('signup.errors_422', 422 === $st && 6 === substr_count($html, 'class="field-error"'), "status $st, "
    . substr_count($html, 'class="field-error"') . ' errors');
a2_check('signup.errors_sk', str_contains($html, 'Zadajte názov firmy.') && str_contains($html, 'aspoň 10 znakov'));
a2_check('signup.no_password_echo', !str_contains($html, 'kratke'));
[$st, $html] = a2_signup(['slug' => 'admin'] + $good);
a2_check('signup.reserved', 422 === $st && str_contains($html, 'rezervovaná'), "status $st");
[$st, $html] = a2_signup(['slug' => 'acme'] + $good);
a2_check('signup.duplicate', 422 === $st && str_contains($html, 'obsadená'), "status $st");
[$st, $html] = a2_signup(['website' => 'http://spam.test', 'slug' => 'robot-salon', 'email' => 'robot@spam.test'] + $good);
$mails = a2_new_mails($before);
$app   = a2_app();
$robot = (int) a2_mysql_or_sqlite_count($app, "SELECT COUNT(*) FROM prenota_signups WHERE email = 'robot@spam.test'");
a2_check('signup.honeypot_same_page', 200 === $st && str_contains($html, 'robot@spam.test'), "status $st");
a2_check('signup.honeypot_no_mail_no_row', [] === $mails && 0 === $robot, count($mails) . ' mails, ' . $robot . ' rows');
[$st, $html] = a2_signup($good);
$mails = a2_new_mails($before);
$vm    = a2_to($mails, A2_OWNER);
a2_check('signup.sent_200', 200 === $st && str_contains($html, A2_OWNER), "status $st");
a2_check('signup.mail', 1 === count($mails) && 1 === count($vm), count($mails) . ' mails');
a2_check('signup.mail_from_platform', isset($vm[0]) && str_contains($vm[0]['from'], 'Prenota')
    && str_contains($vm[0]['from'], '<noreply@' . A2_DOMAIN . '>'), (string) ($vm[0]['from'] ?? ''));
$link = preg_match('#' . preg_quote(a2_base(A2_DOMAIN), '#') . '/verify\?token=([a-f0-9]{64})#', (string) ($vm[0]['body'] ?? ''), $m)
    ? $m[1] : '';
a2_check('signup.mail_link', '' !== $link, (string) ($vm[0]['body'] ?? ''));
$row = a2_signup_row($app, A2_OWNER);
a2_check('signup.pending_hashed', null !== $row && hash('sha256', $link) === $row['token_hash']
    && str_starts_with((string) $row['password_hash'], '$') && !str_contains(json_encode($row) ?: '', A2_PASS)
    && !str_contains(json_encode($row) ?: '', $link));
a2_check('signup.no_tenant_yet', null === a2_tenant(A2_NEW));
[$st] = a2_signup(['slug' => 'x'] + $good);
a2_check('signup.before_limit', 422 === $st, "status $st");
[$st, $html] = a2_signup($good);
a2_check('signup.throttle_429', 429 === $st && str_contains($html, 'Príliš veľa pokusov'), "status $st");
a2_clear_rate_limits();

// Nový odkaz: najskôr po minúte, starý odkaz prestane platiť, odpoveď je vždy rovnaká, limit za hodinu.
a2_signup_age($app, A2_OWNER, 120);
$before = a2_mails();
[, $html] = a2_http('GET', A2_DOMAIN, '/', 'signup');
$tok = a2_field($html, '_token');
[$st, $html] = a2_http('POST', A2_DOMAIN, '/signup/resend', 'signup', http_build_query(['email' => A2_OWNER, '_token' => $tok]));
$mails = a2_to(a2_new_mails($before), A2_OWNER);
$link2 = preg_match('#/verify\?token=([a-f0-9]{64})#', (string) ($mails[0]['body'] ?? ''), $m) ? $m[1] : '';
a2_check('resend.mail', 200 === $st && 1 === count($mails) && '' !== $link2 && $link2 !== $link, "status $st");
[$st, $html2] = a2_http('POST', A2_DOMAIN, '/signup/resend', 'signup', http_build_query(['email' => 'nikto@x.test', '_token' => $tok]));
a2_check('resend.same_answer', 200 === $st && str_contains($html2, 'poslali sme nový odkaz')
    && str_contains($html, 'poslali sme nový odkaz'), "status $st");
[$st] = a2_http('POST', A2_DOMAIN, '/signup/resend', 'signup', http_build_query(['email' => A2_OWNER, '_token' => $tok]));
a2_check('resend.throttle_429', 429 === $st, "status $st");
a2_clear_rate_limits();

// 3. Overenie: zlý, starý a platný odkaz; firma trial s dátumami; použitý odkaz; prihlásenie vlastníka.
[$st] = a2_http('GET', A2_DOMAIN, '/verify?token=' . str_repeat('0', 64), 'signup');
a2_check('verify.invalid_400', 400 === $st, "status $st");
[$st] = a2_http('GET', A2_DOMAIN, '/verify?token=' . $link, 'signup');
a2_check('verify.replaced_link_400', 400 === $st, "status $st");
$oldTok = $app->signups()->start('stary-salon', 'Starý', 'Ján', 'jan@stary.test', password_hash('x', PASSWORD_DEFAULT));
a2_signup_expire($app, 'jan@stary.test');
[$st, $html] = a2_http('GET', A2_DOMAIN, '/verify?token=' . $oldTok, 'signup');
a2_check('verify.expired_410', 410 === $st && str_contains($html, '/signup/resend'), "status $st");
[$st, $html] = a2_http('GET', A2_DOMAIN, '/verify?token=' . $link2, 'signup');
a2_check('verify.confirm_page', 200 === $st && str_contains($html, a2_base(a2_host(A2_NEW))) && null === a2_tenant(A2_NEW),
    "status $st");
[$st] = a2_http('POST', A2_DOMAIN, '/verify', 'signup', http_build_query(['token' => $link2, '_token' => 'bad']));
a2_check('verify.bad_token_403', 403 === $st && null === a2_tenant(A2_NEW), "status $st");
$t0 = time();
[$st, , $h] = a2_http('POST', A2_DOMAIN, '/verify', 'signup', http_build_query(['token' => $link2,
    '_token' => a2_field($html, '_token')]));
$loc = $h['location'] ?? '';
a2_check('verify.redirect_welcome', 303 === $st && str_starts_with($loc, a2_base(a2_host(A2_NEW)) . '/welcome?token='), "status $st $loc");
$t = a2_tenant(A2_NEW);
a2_check('verify.tenant_trial', null !== $t && Tenant::TRIAL === $t->status && 'Nový salón' === $t->name
    && A2_OWNER === $t->ownerEmail, json_encode($t) ?: '');
$end = null !== $t ? (int) Tenant::ts($t->trialEndsAt) : 0;
a2_check('verify.trial_30_days', abs($end - ($t0 + 30 * 86400)) < 120, (string) ($t->trialEndsAt ?? ''));
$row = a2_signup_row($app, A2_OWNER);
a2_check('verify.password_hash_removed', null !== $row && '' === (string) $row['password_hash']);
[$st] = a2_http('GET', A2_DOMAIN, '/verify?token=' . $link2, 'signup');
a2_check('verify.reused_409', 409 === $st, "status $st");
[$st] = a2_http('POST', A2_DOMAIN, '/verify', 'signup', http_build_query(['token' => $link2, '_token' => a2_field($html, '_token')]));
a2_check('verify.reused_post_409', 409 === $st && 1 === count(array_filter(a2_app()->registry()->all(), static fn (Tenant $x): bool => A2_NEW === $x->slug)), "status $st");
$welcome = (string) parse_url($loc, PHP_URL_PATH) . '?' . (string) parse_url($loc, PHP_URL_QUERY);
[$st, , $h] = a2_http('GET', a2_host(A2_NEW), $welcome, 'owner');
a2_check('welcome.login_redirect', 303 === $st && a2_base(a2_host(A2_NEW)) . '/admin' === ($h['location'] ?? ''), "status $st");
[$st, $page] = a2_http('GET', a2_host(A2_NEW), '/admin', 'owner');
$rzv   = a2_rzv($page) ?? [];
$otok  = (string) ($rzv['nonce'] ?? '');
$sk    = (new DateTimeImmutable('@' . $end))->setTimezone(new DateTimeZone(A2_TZ))->format('j. n. Y');
a2_check('welcome.admin_200', 200 === $st && '' !== $otok, "status $st");
a2_check('welcome.banner_trial', str_contains($page, 'data-status="trial"') && str_contains($page, 'Skúška do ' . $sk), $sk);
a2_check('welcome.menu_users', in_array('rzv-users', a2_menu($page), true), implode(',', a2_menu($page)));
[$st, , $h] = a2_http('GET', a2_host(A2_NEW), $welcome, 'other');
a2_check('welcome.token_once', 303 === $st && str_ends_with($h['location'] ?? '', '/login'), "status $st");
a2_check('welcome.owner_password_login', 303 === a2_login(A2_NEW, 'owner2', A2_OWNER, A2_PASS));
[$st, $html, $h] = a2_http('GET', a2_host(A2_NEW), '/');
a2_check('public.trial_noindex', 200 === $st && 'noindex' === ($h['x-robots-tag'] ?? '')
    && str_contains($html, '<meta name="robots" content="noindex">'), "status $st");
[$st, $html, $h] = a2_http('GET', a2_host('acme'), '/');
a2_check('public.active_indexed', 200 === $st && !isset($h['x-robots-tag']) && !str_contains($html, 'noindex'), "status $st");

// 4. Účty firmy: rola settings spravuje účty, pracovník s prepojením vidí len svoj kalendár, vypnutý účet sa neprihlási.
prenota_dev_seed(a2_kernel(A2_NEW));
$k    = a2_kernel(A2_NEW);
$anna = (int) $k->db()->value('SELECT id FROM ' . $k->db()->table('workers') . " WHERE name = 'Anna'");
Kernel::reset();
[$st, $page] = a2_http('GET', a2_host(A2_NEW), '/admin/rzv-users', 'owner');
$utok = a2_field($page, '_wpnonce');
a2_check('users.page', 200 === $st && str_contains($page, A2_OWNER) && '' !== $utok, "status $st");
$before = a2_mails();
[$st, $page] = a2_http('POST', a2_host(A2_NEW), '/admin/rzv-users', 'owner', http_build_query(['_wpnonce' => 'bad',
    'do' => 'create', 'email' => 'anna@novy.test', 'role' => 'worker', 'worker' => $anna]));
a2_check('users.bad_nonce_403', 403 === $st, "status $st");
[$st, $page] = a2_http('POST', a2_host(A2_NEW), '/admin/rzv-users', 'owner', http_build_query(['_wpnonce' => $utok,
    'do' => 'create', 'email' => 'anna@novy.test', 'name' => 'Anna', 'role' => 'worker', 'worker' => $anna]));
$inv  = a2_to(a2_new_mails($before), 'anna@novy.test');
a2_check('users.created', 200 === $st && str_contains($page, 'anna@novy.test'), "status $st");
$set  = preg_match('#' . preg_quote(a2_base(a2_host(A2_NEW)), '#') . '(/password-reset\?u=\d+&token=[a-f0-9]{64})#', (string) ($inv[0]['body'] ?? ''), $m)
    ? $m[1] : '';
a2_check('users.invitation_mail', 1 === count($inv) && '' !== $set, (string) ($inv[0]['body'] ?? ''));
[$st, $html] = a2_http('GET', a2_host(A2_NEW), $set, 'worker');
parse_str((string) parse_url($set, PHP_URL_QUERY), $q);
[$st] = a2_http('POST', a2_host(A2_NEW), '/password-reset', 'worker', http_build_query(['u' => $q['u'] ?? '',
    'token' => $q['token'] ?? '', 'password' => A2_PASS2, '_wpnonce' => a2_field($html, '_wpnonce')]));
a2_check('users.set_password', 303 === $st, "status $st");
a2_check('users.worker_login', 303 === a2_login(A2_NEW, 'worker', 'anna@novy.test', A2_PASS2));
[$st, $page] = a2_http('GET', a2_host(A2_NEW), '/admin', 'worker');
$wtok = (string) ((a2_rzv($page) ?? [])['nonce'] ?? '');
a2_check('users.worker_menu', ['rzv-calendar'] === a2_menu($page), implode(',', a2_menu($page)));
$from = (new DateTimeImmutable('monday this week', new DateTimeZone(A2_TZ)))->format('Y-m-d');
$to   = (new DateTimeImmutable('sunday next week', new DateTimeZone(A2_TZ)))->format('Y-m-d');
[$st, $wcal] = a2_api('GET', A2_NEW, "/admin/calendar?from=$from&to=$to", 'worker', null, $wtok);
[$st2, $ocal] = a2_api('GET', A2_NEW, "/admin/calendar?from=$from&to=$to", 'owner', null, $otok);
$wids = array_values(array_unique(array_map('intval', array_column($wcal['bookings'] ?? [], 'worker_id'))));
$oids = array_unique(array_map('intval', array_column($ocal['bookings'] ?? [], 'worker_id')));
a2_check('users.worker_own_calendar', 200 === $st && [$anna] === $wids && count($oids) >= 2, json_encode([$wids, $oids]) ?: '');
[$st] = a2_http('GET', a2_host(A2_NEW), '/admin/rzv-users', 'worker');
a2_check('users.worker_no_users_page', 403 === $st, "status $st");
$wid = (int) ($q['u'] ?? 0);
[$st, $page] = a2_http('POST', a2_host(A2_NEW), '/admin/rzv-users', 'owner', http_build_query(['_wpnonce' => $utok,
    'do' => 'deactivate', 'id' => $wid]));
a2_check('users.deactivated', 200 === $st && str_contains($page, 'Neaktívny'), "status $st");
[$st] = a2_http('GET', a2_host(A2_NEW), '/admin', 'worker');
a2_check('users.deactivated_session_out', 302 === $st, "status $st");
a2_check('users.deactivated_login_401', 401 === a2_login(A2_NEW, 'worker2', 'anna@novy.test', A2_PASS2));
$ownerId = (int) ((a2_kernel(A2_NEW)->get(Prenota\Core\Auth\Accounts::class)->findByEmail(A2_OWNER) ?? [])['id'] ?? 0);
Kernel::reset();
[$st] = a2_http('POST', a2_host(A2_NEW), '/admin/rzv-users', 'owner', http_build_query(['_wpnonce' => $utok,
    'do' => 'deactivate', 'id' => $ownerId]));
a2_check('users.not_self', 400 === $st, "status $st");

// 5. Denný limit e-mailov v skúšobnej dobe (3 v teste): tretí e-mail dňa ide, štvrtý nie.
$k = a2_kernel(A2_NEW);
$k->options()->set(Prenota\App\MailGuard::OPTION, '');
Kernel::reset();
$before = a2_mails();
[$st1] = a2_book(A2_NEW, 'host1@novy.test', 0);
[$st2] = a2_book(A2_NEW, 'host2@novy.test', 1);
$mails = a2_new_mails($before);
a2_check('limit.bookings_ok', 200 === $st1 && 200 === $st2, "status $st1 $st2");
a2_check('limit.three_mails', 3 === count($mails), count($mails) . ' mails');
clearstatcache();
$log = is_file(A2_SRV . '/web.log') ? (string) file_get_contents(A2_SRV . '/web.log', false, null, $logStart) : '';
a2_check('limit.logged', str_contains($log, '[' . A2_NEW . '] mail not sent: the daily mail limit'));

// 6. Upozornenia pred koncom skúšky (7, 1, 0 dní) z príkazu cron, každé raz.
$warn = static function (string $label, int $end) use ($mode): void {
    a2_set(A2_NEW, ['trial_ends_at' => a2_utc($end)]);
    $before = a2_mails();
    [$out, $rc] = a2_cli(['cron']);
    $m = a2_to(a2_new_mails($before), A2_OWNER);
    a2_check("warn.$label", 0 === $rc && 1 === count($m) && str_contains($out, 'send the trial warning'), $out);
    [$out] = a2_cli(['cron']);
    $m2 = a2_to(a2_new_mails($before), A2_OWNER);
    a2_check("warn.$label.once", 1 === count($m2) && !str_contains($out, 'trial warning'), $out);
};
$warn('7_days', a2_local(7, '12:00'));
$warn('1_day', a2_local(1, '12:00'));
$warn('0_days', min(time() + 3600, a2_local(1, '00:00') - 60));
$t = a2_tenant(A2_NEW);
a2_check('warn.notices', null !== $t && ['trial-7', 'trial-1', 'trial-0'] === $t->notices, json_encode($t->notices ?? []) ?: '');

// 7. Koniec skúšky: zápis cez REST 402, administrácia len na čítanie, formulár nedostupný, odkaz na rezerváciu ide.
[$st, $b] = a2_book(A2_NEW, 'host3@novy.test', 2);
$manage = (string) ($b['token'] ?? '');
a2_check('expired.prepare_booking', 200 === $st && '' !== $manage, "status $st");
a2_set(A2_NEW, ['trial_ends_at' => a2_utc(time() - 60)]);
[$st, $e] = a2_book(A2_NEW, 'host4@novy.test', 3);
a2_check('expired.rest_booking_402', 402 === $st && 'rzv_tenant_expired' === ($e['code'] ?? ''), "status $st " . json_encode($e));
[$st, $e] = a2_api('POST', A2_NEW, '/admin/settings', 'owner', ['business_name' => 'X'], $otok);
a2_check('expired.rest_admin_402', 402 === $st && 'rzv_tenant_expired' === ($e['code'] ?? ''), "status $st");
[$st] = a2_api('GET', A2_NEW, '/admin/bootstrap', 'owner', null, $otok);
a2_check('expired.rest_read_200', 200 === $st, "status $st");
[$st, $page] = a2_http('GET', a2_host(A2_NEW), '/admin', 'owner');
a2_check('expired.admin_banner', 200 === $st && str_contains($page, 'data-status="expired"')
    && str_contains($page, 'href="https://prenota.test/platba"') && str_contains($page, 'len na čítanie'), "status $st");
[$st, $page] = a2_http('POST', a2_host(A2_NEW), '/admin/rzv-users', 'owner', http_build_query(['_wpnonce' => $utok,
    'do' => 'create', 'email' => 'x@novy.test', 'role' => 'manager']));
a2_check('expired.users_write_402', 402 === $st, "status $st");
[$st, $html] = a2_http('GET', a2_host(A2_NEW), '/');
a2_check('expired.public_unavailable', 200 === $st && str_contains($html, 'rzv-unavailable')
    && !str_contains($html, 'id="rzv-booking"'), "status $st");
[$st, $html] = a2_http('GET', a2_host(A2_NEW), '/?rzv_manage=' . $manage);
a2_check('expired.manage_page', 200 === $st && !str_contains($html, 'rzv-unavailable'), "status $st");
[$st] = a2_api('GET', A2_NEW, '/manage/' . $manage);
a2_check('expired.manage_rest_200', 200 === $st, "status $st");
[$st, $e] = a2_api('POST', A2_NEW, '/manage/' . $manage . '/cancel', '', []);
a2_check('expired.manage_cancel_402', 402 === $st, "status $st");
$before = a2_mails();
[$out, $rc] = a2_cli(['cron']);
$t = a2_tenant(A2_NEW);
$em = a2_to(a2_new_mails($before), A2_OWNER);
a2_check('expired.cron_status', 0 === $rc && str_contains($out, A2_NEW . ': change status trial -> expired')
    && null !== $t && Tenant::EXPIRED === $t->status, $out);
a2_check('expired.delete_at_60_days', null !== $t && abs((int) Tenant::ts($t->deleteAt) - (time() + 60 * 86400)) < 300,
    (string) ($t->deleteAt ?? ''));
a2_check('expired.mail', 1 === count($em), count($em) . ' mails');
a2_check('expired.cron_skips_tenant', str_contains($out, A2_NEW . ': skipped (expired)'), $out);

// 8. Správa platformy: účet z príkazu, prihlásenie s limitom, zoznam, filter, aktivácia, pozastavenie, obnovenie.
[$out, $rc] = a2_cli(['platform:user-create', '--email=admin@prenota.test'], ['PRENOTA_PLATFORM_PASSWORD' => A2_PASS]);
a2_check('platform.user_create', 0 === $rc && !str_contains($out, A2_PASS), $out);
[$st, , $h] = a2_http('GET', A2_ADMIN, '/', 'padmin');
a2_check('platform.redirect_login', 302 === $st && str_ends_with($h['location'] ?? '', '/login'), "status $st");
$plogin = static function (string $password): int {
    [, $html] = a2_http('GET', A2_ADMIN, '/login', 'padmin');
    [$st] = a2_http('POST', A2_ADMIN, '/login', 'padmin', http_build_query(['email' => 'admin@prenota.test',
        'password' => $password, '_token' => a2_field($html, '_token')]));
    return $st;
};
a2_check('platform.bad_password_401', 401 === $plogin('zle heslo 123'));
$plogin('zle heslo 123');
$plogin('zle heslo 123');
a2_check('platform.throttle_429', 429 === $plogin(A2_PASS));
a2_clear_rate_limits();
[$st] = a2_http('POST', A2_ADMIN, '/login', 'padmin', http_build_query(['email' => 'admin@prenota.test',
    'password' => A2_PASS, '_token' => 'bad']));
a2_check('platform.bad_token_403', 403 === $st, "status $st");
a2_check('platform.login_303', 303 === $plogin(A2_PASS));
[$st, $html] = a2_http('GET', A2_ADMIN, '/', 'padmin');
a2_check('platform.list', 200 === $st && str_contains($html, '>acme<') && str_contains($html, '>' . A2_NEW . '<'), "status $st");
[$st, $html] = a2_http('GET', A2_ADMIN, '/?status=expired', 'padmin');
a2_check('platform.filter', 200 === $st && str_contains($html, '>' . A2_NEW . '<') && !str_contains($html, '>acme<'));
[$st, $html] = a2_http('GET', A2_ADMIN, '/?q=owner%40acme', 'padmin');
a2_check('platform.search', 200 === $st && str_contains($html, '>acme<') && !str_contains($html, '>' . A2_NEW . '<'));
[$st, $html] = a2_http('GET', A2_ADMIN, '/tenant?slug=' . A2_NEW, 'padmin');
$ptok = a2_field($html, '_token');
a2_check('platform.detail', 200 === $st && str_contains($html, 'value="activate"') && '' !== $ptok, "status $st");
[$st] = a2_http('POST', A2_ADMIN, '/tenant/action', 'padmin', http_build_query(['_token' => 'bad', 'slug' => A2_NEW,
    'action' => 'suspend']));
a2_check('platform.action_bad_token_403', 403 === $st && Tenant::EXPIRED === (a2_tenant(A2_NEW)->status ?? ''), "status $st");
$until = gmdate('Y-m-d', time() + 30 * 86400);
[$st] = a2_http('POST', A2_ADMIN, '/tenant/action', 'padmin', http_build_query(['_token' => $ptok, 'slug' => A2_NEW,
    'action' => 'activate', 'until' => $until, 'plan' => 'basic']));
$t = a2_tenant(A2_NEW);
a2_check('platform.activate', 303 === $st && null !== $t && Tenant::ACTIVE === $t->status && $until . ' 23:59:59' === $t->paidUntil
    && 'basic' === $t->plan && null === $t->deleteAt, "status $st " . json_encode($t));
[$st, $e] = a2_api('POST', A2_NEW, '/admin/settings', 'owner', ['business_name' => 'Nový salón'], $otok);
a2_check('platform.activate_restores_writes', 403 !== $st && 402 !== $st && 'rzv_tenant_expired' !== ($e['code'] ?? ''), "status $st " . json_encode($e));
[$st] = a2_book(A2_NEW, 'host5@novy.test', 3);
a2_check('platform.activate_booking_200', 200 === $st, "status $st");
[$st, $page] = a2_http('GET', a2_host(A2_NEW), '/admin', 'owner');
a2_check('platform.activate_no_banner', 200 === $st && !str_contains($page, 'rzv-tenant-banner'), "status $st");
[$st] = a2_http('POST', A2_ADMIN, '/tenant/action', 'padmin', http_build_query(['_token' => $ptok, 'slug' => A2_NEW,
    'action' => 'suspend']));
a2_check('platform.suspend', 303 === $st && Tenant::SUSPENDED === (a2_tenant(A2_NEW)->status ?? ''), "status $st");
[$st] = a2_http('GET', a2_host(A2_NEW), '/admin', 'owner');
a2_check('suspended.session_out', 302 === $st, "status $st");
[$st, $html] = a2_http('GET', a2_host(A2_NEW), '/login', 'owner3');
a2_check('suspended.login_403', 403 === $st && str_contains($html, 'pozastavený'), "status $st");
[$st, $e] = a2_book(A2_NEW, 'host6@novy.test', 4);
a2_check('suspended.rest_403', 403 === $st && 'rzv_tenant_suspended' === ($e['code'] ?? ''), "status $st");
[$st] = a2_http('POST', A2_ADMIN, '/tenant/action', 'padmin', http_build_query(['_token' => $ptok, 'slug' => A2_NEW,
    'action' => 'resume']));
a2_check('platform.resume', 303 === $st && Tenant::ACTIVE === (a2_tenant(A2_NEW)->status ?? ''), "status $st");
a2_check('platform.resume_login', 303 === a2_login(A2_NEW, 'owner4', A2_OWNER, A2_PASS));
[$st, $html] = a2_http('POST', A2_ADMIN, '/tenant/action', 'padmin', http_build_query(['_token' => $ptok, 'slug' => 'acme',
    'action' => 'delete', 'confirm' => 'acm']));
a2_check('platform.delete_needs_confirm', 400 === $st && Tenant::ACTIVE === (a2_tenant('acme')->status ?? ''), "status $st");
$audit = (string) @file_get_contents($data . '/audit.log');
a2_check('platform.audit', str_contains($audit, '"actor":"platform:admin@prenota.test","action":"activate","tenant":"' . A2_NEW . '"')
    && str_contains($audit, '"action":"suspend"') && !str_contains($audit, A2_PASS));
[$st, $html] = a2_http('GET', A2_ADMIN, '/', 'padmin');
[$st] = a2_http('POST', A2_ADMIN, '/logout', 'padmin', http_build_query(['_token' => a2_field($html, '_token')]));
[$st2] = a2_http('GET', A2_ADMIN, '/', 'padmin');
a2_check('platform.logout', 303 === $st && 302 === $st2, "status $st $st2");
[$st] = a2_http('GET', A2_ADMIN, '/', 'owner');
a2_check('platform.tenant_session_no_access', 302 === $st, "status $st");

// 9. past_due: pruh po splatnosti a zápis počas lehoty, po lehote 14 dní len na čítanie a cron zapíše expired.
a2_set(A2_NEW, ['paid_until' => a2_utc(time() - 86400)]);
[$st, $page] = a2_http('GET', a2_host(A2_NEW), '/admin', 'owner');
a2_check('past_due.banner', 200 === $st && str_contains($page, 'data-status="past_due"') && str_contains($page, 'po splatnosti'), "status $st");
[$st] = a2_book(A2_NEW, 'host7@novy.test', 4);
a2_check('past_due.writes_200', 200 === $st, "status $st");
[$out] = a2_cli(['cron']);
a2_check('past_due.cron_status', str_contains($out, A2_NEW . ': change status active -> past_due')
    && Tenant::PAST_DUE === (a2_tenant(A2_NEW)->status ?? ''), $out);
a2_set(A2_NEW, ['paid_until' => a2_utc(time() - 15 * 86400)]);
[$st, $e] = a2_book(A2_NEW, 'host8@novy.test', 5);
a2_check('past_due.grace_over_402', 402 === $st && 'rzv_tenant_expired' === ($e['code'] ?? ''), "status $st");
[$out] = a2_cli(['cron']);
a2_check('past_due.cron_expired', str_contains($out, A2_NEW . ': change status past_due -> expired')
    && Tenant::EXPIRED === (a2_tenant(A2_NEW)->status ?? ''), $out);

// 10. Zmazanie po lehote: upozornenie 7 dní vopred, najprv dry-run, potom zmaže len jednu firmu.
foreach (['zmazat', 'zmazat-rzv'] as $s) {
    [$out, $rc] = a2_cli(['tenant:create', $s, '--name=Firma ' . $s, '--email=owner@' . $s . '.test', '--status=trial'],
        ['PRENOTA_OWNER_PASSWORD' => A2_PASS]);
    a2_check("delete.create_$s", 0 === $rc, $out);
}
a2_set('zmazat', ['status' => Tenant::EXPIRED, 'delete_at' => a2_utc(time() + 6 * 86400)]);
$before = a2_mails();
[$out] = a2_cli(['cron']);
$dw = a2_to(a2_new_mails($before), 'owner@zmazat.test');
a2_check('delete.warning_mail', 1 === count($dw) && str_contains($out, 'zmazat: send the deletion warning'), $out);
[$out] = a2_cli(['cron']);
a2_check('delete.warning_once', !str_contains($out, 'deletion warning'), $out);
a2_set('zmazat', ['delete_at' => a2_utc(time() - 60)]);
$countA = a2_data_count('zmazat');
$countB = a2_data_count('zmazat-rzv');
a2_check('delete.data_before', $countA > 0 && $countA === $countB, "$countA $countB");
[$out, $rc] = a2_cli(['cron', '--dry-run']);
a2_check('delete.dry_run', 0 === $rc && str_contains($out, 'zmazat: would delete data') && null !== a2_tenant('zmazat')
    && $countA === a2_data_count('zmazat'), $out);
[$out, $rc] = a2_cli(['cron']);
a2_check('delete.cron', 0 === $rc && str_contains($out, 'zmazat: delete data: ' . ('mysql' === $mode ? $countA : 0) . ' table(s)'), $out);
a2_check('delete.registry_row_gone', null === a2_tenant('zmazat'));
a2_check('delete.data_gone', 0 === a2_data_count('zmazat') && !is_dir($data . '/tenants/zmazat'));
a2_check('delete.other_tenant_intact', $countB === a2_data_count('zmazat-rzv') && null !== a2_tenant('zmazat-rzv'));
[$st] = a2_api('GET', 'zmazat-rzv', '/catalog');
[$st2] = a2_api('GET', 'acme', '/catalog');
[$st3] = a2_http('GET', a2_host('zmazat'), '/');
a2_check('delete.http', 200 === $st && 200 === $st2 && 404 === $st3, "$st $st2 $st3");
a2_check('delete.audit', str_contains((string) @file_get_contents($data . '/audit.log'), '"actor":"cron","action":"delete","tenant":"zmazat"'));

// 11. Čakajúce registrácie po platnosti zmaže cron (platná registrácia ostane).
$app = a2_app();
a2_check('purge.expired_link_purged_earlier', null === a2_signup_row($app, 'jan@stary.test'));
$app->signups()->start('cakajuci', 'Čakajúci', 'Ján', 'jan@cakajuci.test', password_hash('x', PASSWORD_DEFAULT));
$app->signups()->start('stary-dva', 'Starý 2', 'Ján', 'jan@stary2.test', password_hash('x', PASSWORD_DEFAULT));
a2_signup_expire($app, 'jan@stary2.test');
[$out] = a2_cli(['cron', '--dry-run']);
a2_check('purge.dry_run', str_contains($out, 'would purge 1 pending signup(s)') && null !== a2_signup_row($app, 'jan@stary2.test'), $out);
[$out] = a2_cli(['cron']);
a2_check('purge.cron', str_contains($out, 'purged 1 pending signup(s)') && null === a2_signup_row(a2_app(), 'jan@stary2.test')
    && null !== a2_signup_row(a2_app(), 'jan@cakajuci.test'), $out);

// 12. Log bez hesiel, bez chýb PHP a bez upozornenia PHP 8.5 o sqliteCreateCollation.
clearstatcache();
$log  = is_file(A2_SRV . '/web.log') ? (string) file_get_contents(A2_SRV . '/web.log', false, null, $logStart) : '';
$all  = $log . implode("\n", $outputs);
$leak = array_filter($secrets, static fn (string $s): bool => '' !== $s && str_contains($all, $s));
a2_check('log.no_secrets', [] === $leak, count($leak) . ' secret(s) found');
a2_check('log.no_tokens', '' !== $link2 && !str_contains($all, $link2));
a2_check('log.no_php_errors', 0 === preg_match('/PHP (Fatal|Warning|Parse|Notice|Deprecated)|Uncaught/', $all),
    implode("\n", array_slice(preg_grep('/PHP |Uncaught/', explode("\n", $all)) ?: [], 0, 5)));
a2_check('log.no_collation_deprecation', !str_contains($all, 'sqliteCreateCollation'));
Kernel::reset();

echo "$mode: $ok OK, $fail FAIL\n";
exit($fail > 0 ? 1 : 0);

/**
 * Hodnota SQL z databázy registra.
 */
function a2_mysql_or_sqlite_count(App $app, string $sql): string
{
    return (string) a2_registry_db($app)->value($sql);
}

function a2_registry_db(App $app): Prenota\Core\Storage\PdoConnection
{
    return $app->storage()->registryConnection();
}

/**
 * Posledná registrácia e-mailu, alebo null.
 *
 * @return array<string,mixed>|null
 */
function a2_signup_row(App $app, string $email): ?array
{
    return a2_registry_db($app)->row(
        'SELECT * FROM prenota_' . Signups::TABLE . ' WHERE email = ? ORDER BY id DESC LIMIT 1',
        [$email]
    );
}

/**
 * Posunie čas posledného odkazu registrácie o $seconds do minulosti.
 */
function a2_signup_age(App $app, string $email, int $seconds): void
{
    a2_registry_db($app)->execute(
        'UPDATE prenota_' . Signups::TABLE . ' SET last_sent_at = ? WHERE email = ?',
        [gmdate('Y-m-d H:i:s', time() - $seconds), $email]
    );
}

/**
 * Registrácia e-mailu po platnosti odkazu.
 */
function a2_signup_expire(App $app, string $email): void
{
    a2_registry_db($app)->execute(
        'UPDATE prenota_' . Signups::TABLE . ' SET expires_at = ? WHERE email = ?',
        [gmdate('Y-m-d H:i:s', time() - 60), $email]
    );
}
