<?php

/**
 * - Test G1: plugin Prenota v testovacom Grave (kontajner prenota-grav, dev/grav/setup.sh).
 * - Beží v kontajneri ako používateľ abc, spúšťa ho dev/tests/g1-grav.sh.
 * - Zmaže údaje pluginu v user/data/prenota a overí, že prvá požiadavka založí schému SQLite, nastavenia a kľúč.
 * - Potom nahrá ukážkové dáta a overí REST (katalóg, dni, časy, rezervácia, chyby, trasy administrácie).
 * - E-maily overuje v zachytávači /config/mailcatch (predmet, príjemca, príloha .ics).
 * - Overí úlohy Grav Scheduler a jeden beh prenota-cron s pripomienkou.
 * - Overí stránku so shortcodom [prenota] v režime local a stránku v režime remote.
 * - Na konci vypíše „N OK, M FAIL“.
 */

declare(strict_types=1);

const G1_HTTP   = 'http://localhost';
const G1_API    = '/api/rzv/v1';
const G1_DATA   = '/config/www/user/data/prenota';
const G1_MAIL   = '/config/mailcatch';
const G1_GRAV   = '/app/www/public';
const G1_SEED   = '/tmp/prenota-dev';
const G1_PLUGIN = '/config/www/user/plugins/prenota';
const G1_GUEST  = 'g1-guest@example.test';
const G1_SALON  = 'salon@example.test';

$ok   = 0;
$fail = 0;

/**
 * Zapíše výsledok jednej kontroly.
 */
function g1_check(string $name, bool $cond, string $info = ''): void
{
    global $ok, $fail;
    if ($cond) {
        $ok++;
        echo "OK   $name\n";
    } else {
        $fail++;
        echo "FAIL $name" . ('' !== $info ? " – $info" : '') . "\n";
    }
}

/**
 * Požiadavka HTTP na Grav v kontajneri.
 *
 * @param array<string,mixed>|null $json Telo JSON.
 * @return array{0:int,1:string,2:array<string,string>}
 */
function g1_http(string $method, string $path, ?array $json = null): array
{
    $ch = curl_init(G1_HTTP . $path);
    $headers = [];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
            $p = explode(':', $line, 2);
            if (2 === count($p)) {
                $headers[strtolower(trim($p[0]))] = trim($p[1]);
            }
            return strlen($line);
        },
    ]);
    if (null !== $json) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, (string) json_encode($json));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    }
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, is_string($body) ? $body : '', $headers];
}

/**
 * Požiadavka na REST pluginu, odpoveď ako pole.
 *
 * @param array<string,mixed>|null $json Telo JSON.
 * @return array{0:int,1:mixed}
 */
function g1_api(string $method, string $route, ?array $json = null): array
{
    [$code, $body] = g1_http($method, G1_API . $route, $json);
    return [$code, json_decode($body, true)];
}

/**
 * Súbory .eml v zachytávači.
 *
 * @return list<string>
 */
function g1_mails(): array
{
    $files = glob(G1_MAIL . '/*.eml') ?: [];
    sort($files);
    return $files;
}

/**
 * Rozloží súbor .eml na predmet, príjemcu a prílohy .ics.
 *
 * @return array{subject:string,to:string,ics:list<string>}
 */
function g1_mail(string $file): array
{
    $raw   = str_replace("\r\n", "\n", (string) file_get_contents($file));
    $parts = explode("\n\n", $raw, 2);
    $head  = preg_replace("/\n[ \t]+/", ' ', $parts[0]) ?? '';
    $get   = static function (string $name) use ($head): string {
        return preg_match('/^' . $name . ':\s*(.*)$/mi', $head, $m) ? trim($m[1]) : '';
    };
    $ics = [];
    if (preg_match_all('#Content-Type: text/calendar.*?\n\n(.*?)\n--#s', $raw, $m)) {
        foreach ($m[1] as $b64) {
            $ics[] = (string) base64_decode(preg_replace('/\s+/', '', $b64) ?? '');
        }
    }
    return ['subject' => (string) iconv_mime_decode($get('Subject'), 0, 'UTF-8'), 'to' => $get('To'), 'ics' => $ics];
}

/**
 * Nové e-maily po akcii (zachytávač zapisuje synchrónne, krátke čakanie stačí).
 *
 * @param list<string> $before Súbory pred akciou.
 * @return list<array{subject:string,to:string,ics:list<string>}>
 */
function g1_new_mails(array $before): array
{
    usleep(300000);
    return array_map('g1_mail', array_values(array_diff(g1_mails(), $before)));
}

/**
 * Spojenie s databázou pluginu.
 */
function g1_db(): PDO
{
    $pdo = new PDO('sqlite:' . G1_DATA . '/prenota.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA busy_timeout = 10000');
    return $pdo;
}

/**
 * Spustí príkaz bin/grav a vráti výstup a návratový kód.
 *
 * @return array{0:string,1:int}
 */
function g1_grav(string $args): array
{
    exec('cd ' . G1_GRAV . ' && php bin/grav ' . $args . ' 2>&1', $out, $rc);
    return [implode("\n", $out), $rc];
}

// 1. Prvé spustenie: schéma, nastavenia a kľúč vznikajú pri prvej požiadavke.
exec('rm -rf ' . escapeshellarg(G1_DATA), $_, $rc);
g1_check('reset.data_removed', 0 === $rc && !is_dir(G1_DATA));
[$st, $cat] = g1_api('GET', '/catalog');
g1_check('fresh.catalog_200', 200 === $st && is_array($cat) && isset($cat['services']), "status $st");
g1_check('fresh.sqlite_created', is_file(G1_DATA . '/prenota.sqlite'));
$tables = is_file(G1_DATA . '/prenota.sqlite')
    ? g1_db()->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'rzv_%'")->fetchAll(PDO::FETCH_COLUMN)
    : [];
foreach (['rzv_bookings', 'rzv_services', 'rzv_workers', 'rzv_customers', 'rzv_payments', 'rzv_vouchers'] as $t) {
    g1_check("fresh.table.$t", in_array($t, $tables, true));
}
$opts = json_decode((string) @file_get_contents(G1_DATA . '/options.json'), true);
g1_check('fresh.options_db_version', is_array($opts) && !empty($opts['rzv_db_version']));
$secret = (string) @file_get_contents(G1_DATA . '/secret.key');
g1_check('fresh.secret_key', 1 === preg_match('/^[0-9a-f]{64}$/', $secret));
g1_check('fresh.secret_mode_600', is_file(G1_DATA . '/secret.key') && 0600 === (fileperms(G1_DATA . '/secret.key') & 0777));
[$st] = g1_http('GET', '/user/data/prenota/secret.key');
g1_check('fresh.secret_not_served', in_array($st, [403, 404], true), "status $st");
[$st] = g1_http('GET', '/user/data/prenota/prenota.sqlite');
g1_check('fresh.sqlite_not_served', in_array($st, [403, 404], true), "status $st");

// 2. Ukážkové dáta (dev/standalone/seed.php).
exec('php ' . G1_SEED . '/seed.php ' . G1_PLUGIN . ' ' . G1_DATA . ' ' . G1_SEED . '/standalone-seed.php 2>&1', $out, $rc);
g1_check('seed.run', 0 === $rc && in_array('seeded', $out, true), implode(' | ', $out));

// 3. Verejné REST.
[$st, $cat] = g1_api('GET', '/catalog');
$services = is_array($cat) ? ($cat['services'] ?? []) : [];
g1_check('rest.catalog', 200 === $st && count($services) >= 3, "status $st");
g1_check('rest.catalog_business', is_array($cat) && 'Grav' === ($cat['business'] ?? '')); // Predvolené: site.title.
g1_check('rest.catalog_no_secret', '' !== $secret && !str_contains(json_encode($cat) ?: '', $secret));
$sid = (int) ($services[0]['id'] ?? 0);
[$st, $days] = g1_api('GET', "/days?service=$sid");
$dayList = is_array($days) ? ($days['days'] ?? []) : [];
g1_check('rest.days', 200 === $st && count($dayList) > 0, "status $st");
$date = (string) ($dayList[0] ?? '');
[$st, $times] = g1_api('GET', "/times?service=$sid&date=$date");
$timeList = is_array($times) ? ($times['times'] ?? []) : [];
g1_check('rest.times', 200 === $st && count($timeList) > 0, "status $st");
[$st, $r, ] = g1_http('HEAD', G1_API . '/catalog');
g1_check('rest.head', 200 === $st);
[$st, , $h] = g1_http('GET', G1_API . '/catalog');
g1_check('rest.no_store', str_contains($h['cache-control'] ?? '', 'no-store') && 'application/json' === explode(';', $h['content-type'] ?? '')[0]);
[$st, $e] = g1_api('GET', '/nope');
g1_check('rest.404_shape', 404 === $st && 'rest_no_route' === ($e['code'] ?? '') && 404 === ($e['data']['status'] ?? 0));
[$st, $e] = g1_api('GET', '/times?service=' . $sid . '&date=bad');
g1_check('rest.400_shape', 400 === $st && 'rzv_input' === ($e['code'] ?? '') && is_string($e['message'] ?? null));
g1_check('rest.400_sk', is_array($e) && 'Neplatná požiadavka.' === ($e['message'] ?? ''), (string) ($e['message'] ?? ''));

// 4. Administrácia bez prihlásenia.
foreach (['GET /admin/bootstrap', 'GET /admin/bookings', 'POST /admin/bookings', 'GET /admin/settings'] as $call) {
    [$m, $route] = explode(' ', $call);
    [$st, $e] = g1_api($m, $route, 'POST' === $m ? ['x' => 1] : null);
    g1_check("admin.anon $call", in_array($st, [401, 403], true) && 'rest_forbidden' === ($e['code'] ?? ''), "status $st");
}

// 5. Rezervácia a potvrdzovací e-mail.
$person = ['first_name' => 'G1', 'last_name' => 'Guest', 'email' => G1_GUEST, 'phone' => '0905111222'];
$slot   = ['service_id' => $sid, 'date' => $date, 'time' => (string) ($timeList[0] ?? '')];
[$st, $e] = g1_api('POST', '/bookings', $person + $slot);
g1_check('booking.terms_required', 400 === $st && 'rzv_input' === ($e['code'] ?? ''));
$before = g1_mails();
[$st, $b] = g1_api('POST', '/bookings', $person + $slot + ['terms' => 1]);
g1_check('booking.created', 200 === $st && true === ($b['ok'] ?? null) && '' !== ($b['token'] ?? ''), "status $st");
$token = (string) ($b['token'] ?? '');
$row   = g1_db()->prepare('SELECT id, status, reminder_sent FROM rzv_bookings WHERE token = ?');
$row->execute([$token]);
$row = $row->fetch(PDO::FETCH_ASSOC) ?: [];
g1_check('booking.row', isset($row['id']) && in_array($row['status'], ['confirmed', 'pending'], true));
$mails = g1_new_mails($before);
$guest = array_values(array_filter($mails, static fn (array $m): bool => G1_GUEST === $m['to']));
$salon = array_values(array_filter($mails, static fn (array $m): bool => G1_SALON === $m['to']));
g1_check('mail.guest', 1 === count($guest), count($mails) . ' mails');
$svc = (string) ($services[0]['name'] ?? '');
g1_check('mail.guest_subject', isset($guest[0]) && str_contains($guest[0]['subject'], $svc) && str_contains($guest[0]['subject'], 'Rezervácia'), $guest[0]['subject'] ?? '');
$ics = $guest[0]['ics'][0] ?? '';
g1_check('mail.guest_ics', str_contains($ics, 'BEGIN:VCALENDAR') && str_contains($ics, 'DTSTART:') && str_contains($ics, 'END:VEVENT'));
g1_check('mail.salon', 1 === count($salon) && str_contains($salon[0]['subject'], $svc));
$manage = array_filter(g1_mails(), static fn (string $f): bool => G1_GUEST === g1_mail($f)['to']);
$body   = (string) quoted_printable_decode((string) file_get_contents((string) end($manage)));
g1_check('mail.manage_link', str_contains($body,'http://localhost:8793/rezervacia?rzv_manage=' . $token));

// 6. Grav Scheduler: úlohy a jeden beh prenota-cron s pripomienkou.
[$jobs, $rc] = g1_grav('scheduler -j');
g1_check('scheduler.jobs', 0 === $rc && 1 === preg_match('/prenota-cron\s.*\*\/15 \* \* \* \*/', $jobs) && str_contains($jobs, 'prenota-queue'));
file_put_contents(G1_DATA . '/settings.json', (string) json_encode(['reminder_hours' => 24 * 7]));
$past = (new DateTimeImmutable('-2 hours', new DateTimeZone('Europe/Bratislava')))->format('Y-m-d H:i:s');
g1_db()->prepare('UPDATE rzv_bookings SET created_at = ?, reminder_sent = 0 WHERE token = ?')->execute([$past, $token]);
$before = g1_mails();
[$out, $rc] = g1_grav('scheduler --run prenota-cron');
g1_check('scheduler.run_rc', 0 === $rc, $out);
$sent = g1_db()->prepare('SELECT reminder_sent FROM rzv_bookings WHERE token = ?');
$sent->execute([$token]);
g1_check('scheduler.reminder_flag', (int) $sent->fetchColumn() > 0);
$rem = array_values(array_filter(g1_new_mails($before), static fn (array $m): bool => G1_GUEST === $m['to']));
// Systémový cron kontajnera môže pripomienku poslať skôr; potom je v staršom súbore.
if (!$rem) {
    $rem = array_values(array_filter(array_map('g1_mail', g1_mails()), static fn (array $m): bool => G1_GUEST === $m['to'] && str_contains($m['subject'], 'Pripomienka')));
}
g1_check('scheduler.reminder_mail', isset($rem[0]) && str_contains($rem[0]['subject'], $svc), $rem[0]['subject'] ?? 'none');
@unlink(G1_DATA . '/settings.json');

// 7. Stránka so shortcodom [prenota] v režime local.
[$st, $html] = g1_http('GET', '/rezervacia');
g1_check('page.local_200', 200 === $st, "status $st");
g1_check('page.local_form', substr_count($html, 'data-config="') >= 2 && str_contains($html, '<noscript>'));
g1_check('page.local_vouchers', str_contains($html, 'rzv-shop'));
g1_check('page.local_no_placeholder', !str_contains($html, 'data-prenota-local'));
g1_check('page.local_assets', str_contains($html, '/user/plugins/prenota/assets/widget.js') && str_contains($html, '/user/plugins/prenota/assets/widget.css') && str_contains($html, 'qrcode.js'));
$cfg = preg_match('/data-config="([^"]*)"/', $html, $m) ? json_decode(html_entity_decode($m[1], ENT_QUOTES), true) : null;
g1_check('page.local_config_api', is_array($cfg) && 'http://localhost:8793' . G1_API === ($cfg['api'] ?? ''), (string) ($cfg['api'] ?? ''));
g1_check('page.local_config_locale', is_array($cfg) && 'sk_SK' === ($cfg['locale'] ?? '') && isset($cfg['i18n']['category']));
g1_check('page.local_no_secret', '' !== $secret && !str_contains($html, $secret));
[$st, $html2] = g1_http('GET', '/rezervacia?rzv_manage=' . $token);
$cfg2 = preg_match('/data-config="([^"]*)"/', $html2, $m) ? json_decode(html_entity_decode($m[1], ENT_QUOTES), true) : null;
g1_check('page.local_manage_token', is_array($cfg2) && $token === ($cfg2['manage'] ?? ''));
[$st, $html3] = g1_http('GET', '/rezervacia');
$cfg3 = preg_match('/data-config="([^"]*)"/', $html3, $m) ? json_decode(html_entity_decode($m[1], ENT_QUOTES), true) : null;
g1_check('page.local_cache_per_request', is_array($cfg3) && '' === ($cfg3['manage'] ?? null));

// 8. Režim remote (staré vloženie z WordPressu).
[$st, $html] = g1_http('GET', '/prenota-remote');
g1_check('page.remote_div', 200 === $st && str_contains($html, '<div data-prenota></div>'));
g1_check('page.remote_script', str_contains($html, '<script src="http://localhost:8080/wp-content/plugins/rezervacie/assets/embed.js" async></script>'));

echo "\n$ok OK, $fail FAIL\n";
exit($fail ? 1 : 0);
