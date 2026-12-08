<?php

/**
 * - Test G3: samostatné stránky jadra a triedenie mien v testovacom Grave (kontajner prenota-grav).
 * - Beží v kontajneri ako používateľ abc, spúšťa ho dev/tests/g3-grav-pages.sh.
 * - Zmaže údaje pluginu a nahrá ukážkové dáta ako G1, potom zapne QR platby a hodnotenia v settings.json.
 * - Poukážka: objednávka cez REST vráti adresu ?rzv_voucher z GravUrls, stránka má hlavičky ako vo WordPresse.
 * - QR platba: odkaz /qr/{id}?k= z e-mailu vráti stránku s kódom QR, zlý podpis dá 404.
 * - Hodnotenie: ?rzv_rate zobrazí formulár, POST uloží hodnotenie, ďalšie zobrazenie ukáže poďakovanie.
 * - Odber .ics: ?rzv_ical s platným tokenom vráti kalendár, zlý tvar alebo token prázdnu stránku 404.
 * - Neznámy token poukážky alebo hodnotenia ukáže bežnú stránku Grav, ako WordPress.
 * - Triedenie: zákazníci (/admin/customers) a obrazovka služieb idú v slovenskom poradí (Č za C, ch za h, Š za S).
 * - Na konci vypíše „N OK, M FAIL“.
 */

declare(strict_types=1);

const G3_HTTP   = 'http://localhost';
const G3_BASE   = 'http://localhost:8793';
const G3_API    = '/api/rzv/v1';
const G3_DATA   = '/config/www/user/data/prenota';
const G3_ACC    = '/config/www/user/accounts';
const G3_MAIL   = '/config/mailcatch';
const G3_SEED   = '/tmp/prenota-dev';
const G3_PLUGIN = '/config/www/user/plugins/prenota';
const G3_PASS   = 'G3-dummy-pass-7';
const G3_BUYER  = 'g3-buyer@example.test';

$ok   = 0;
$fail = 0;

function g3_check(string $name, bool $cond, string $info = ''): void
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
 * Požiadavka HTTP (voliteľne s cookie účtu), bez presmerovaní.
 *
 * @param array<string,mixed>|string|null $body    Telo JSON (pole) alebo formulár (reťazec).
 * @param list<string>                    $headers Ďalšie hlavičky.
 * @return array{0:int,1:string,2:array<string,string>}
 */
function g3_http(string $method, string $path, string $who = '', array|string|null $body = null, array $headers = []): array
{
    $ch  = curl_init(G3_HTTP . $path);
    $out = [];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$out): int {
            $p = explode(':', $line, 2);
            if (2 === count($p)) {
                $out[strtolower(trim($p[0]))] = trim($p[1]);
            }
            return strlen($line);
        },
    ]);
    if ('' !== $who) {
        curl_setopt($ch, CURLOPT_COOKIEFILE, G3_SEED . "/cj-$who.txt");
        curl_setopt($ch, CURLOPT_COOKIEJAR, G3_SEED . "/cj-$who.txt");
    }
    if (is_array($body)) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, (string) json_encode($body));
    } elseif (is_string($body)) {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $res  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, is_string($res) ? $res : '', $out];
}

/**
 * Požiadavka REST, odpoveď ako pole.
 *
 * @param array<string,mixed>|null $json
 * @return array{0:int,1:mixed}
 */
function g3_api(string $method, string $route, ?array $json = null, string $who = '', string $token = ''): array
{
    $h = '' !== $token ? ['X-WP-Nonce: ' . $token] : [];
    [$code, $body] = g3_http($method, G3_API . $route, $who, $json, $h);
    return [$code, json_decode($body, true)];
}

function g3_db(): PDO
{
    $pdo = new PDO('sqlite:' . G3_DATA . '/prenota.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA busy_timeout = 10000');
    return $pdo;
}

/**
 * Cesta s parametrami z celej adresy webu (http://localhost:8793/… → /…).
 */
function g3_path(string $url): string
{
    return str_starts_with($url, G3_BASE) ? substr($url, strlen(G3_BASE)) : $url;
}

/**
 * Či má stránka hlavičky Bridge\Page::send() WordPressu (nocache_headers a typ obsahu jadra).
 *
 * @param array<string,string> $h
 */
function g3_page_headers(array $h, string $type): bool
{
    return $type === ($h['content-type'] ?? '')
        && 'Wed, 11 Jan 1984 05:00:00 GMT' === ($h['expires'] ?? '')
        && str_contains($h['cache-control'] ?? '', 'no-store')
        && str_contains($h['cache-control'] ?? '', 'must-revalidate');
}

/**
 * Či je odpoveď bežná stránka Grav (nie stránka jadra).
 *
 * @param array{0:int,1:string,2:array<string,string>} $r
 */
function g3_normal_page(array $r): bool
{
    [$st, $body, $h] = $r;
    return 200 === $st && !isset($h['x-robots-tag']) && str_contains($body, '</html>')
        && !str_contains($body, 'class="card"') && !str_contains($body, 'name="stars"');
}

/**
 * Súbory .eml v zachytávači.
 *
 * @return list<string>
 */
function g3_mails(): array
{
    $files = glob(G3_MAIL . '/*.eml') ?: [];
    sort($files);
    return $files;
}

// 1. Čisté údaje, ukážkové dáta a nastavenia pre QR platby a hodnotenia.
exec('rm -rf ' . escapeshellarg(G3_DATA) . ' ' . G3_SEED . '/cj-g3-*.txt', $_, $rc);
[$st] = g3_http('GET', G3_API . '/catalog');
g3_check('setup.fresh', 200 === $st, "status $st");
exec('php ' . G3_SEED . '/seed.php ' . G3_PLUGIN . ' ' . G3_DATA . ' ' . G3_SEED . '/standalone-seed.php 2>&1', $out, $rc);
g3_check('setup.seed', 0 === $rc && in_array('seeded', $out, true), implode(' | ', $out));
file_put_contents(G3_DATA . '/settings.json', (string) json_encode([
    'business_name'   => 'G3 Salón',
    'qr_enabled'      => 1,
    'iban'            => 'SK0011000000000000000000',
    'bic'             => 'TESTSKBX',
    'beneficiary'     => 'G3 Salón',
    'ratings_enabled' => 1,
    'ratings_mode'    => 'internal',
]));
$db = g3_db();
$db->exec("INSERT INTO rzv_voucher_types (name, kind, value, price, sell_online, active) VALUES ('G3 Poukážka', 'value', 25, 25, 1, 1)");
$typeId = (int) $db->lastInsertId();

// 2. Poukážka: adresa z objednávky (GravUrls), stránka na tlač pred zaplatením a po ňom.
$before = g3_mails();
[$st, $order] = g3_api('POST', '/vouchers/order', [
    'type_id' => $typeId, 'buyer_name' => 'G3 Kupujúci', 'buyer_email' => G3_BUYER, 'recipient' => 'Žofia', 'terms' => 1,
]);
$url = (string) ($order['url'] ?? '');
g3_check('voucher.order', 200 === $st && 'unpaid' === ($order['status'] ?? ''), "status $st " . json_encode($order));
g3_check('voucher.url', 1 === preg_match('#^' . preg_quote(G3_BASE, '#') . '/\?rzv_voucher=[a-zA-Z0-9]{20,64}$#', $url), $url);
$r = g3_http('GET', g3_path($url));
g3_check('voucher.unpaid_200', 200 === $r[0] && str_contains($r[1], '<div class="warn">') && !str_contains($r[1], '<span class="code">'), "status $r[0]");
g3_check('voucher.headers', g3_page_headers($r[2], 'text/html; charset=utf-8') && 'noindex' === ($r[2]['x-robots-tag'] ?? ''), json_encode($r[2]));
g3_check('voucher.sk', str_contains($r[1], '<html lang="sk-SK"') && str_contains($r[1], 'G3 Salón') && str_contains($r[1], 'Žofia'));
$token = substr($url, strpos($url, '=') + 1);
$db->prepare("UPDATE rzv_vouchers SET status = 'active' WHERE token = ?")->execute([$token]);
$code = (string) $db->query('SELECT code FROM rzv_vouchers WHERE token = ' . $db->quote($token))->fetchColumn();
$r = g3_http('GET', g3_path($url));
g3_check('voucher.active_code', 200 === $r[0] && str_contains($r[1], '<span class="code">' . $code . '</span>') && !str_contains($r[1], 'class="warn"'));
g3_check('voucher.unknown_normal_page', g3_normal_page(g3_http('GET', '/?rzv_voucher=' . str_repeat('x', 32))));
g3_check('voucher.empty_normal_page', g3_normal_page(g3_http('GET', '/?rzv_voucher=')));

// 3. QR platba z odkazu v e-maile (cesta REST jadra s podpisom).
usleep(300000);
$qr = '';
foreach (array_diff(g3_mails(), $before) as $f) {
    $raw = quoted_printable_decode((string) file_get_contents($f));
    if (str_contains($raw, G3_BUYER) && preg_match('#' . preg_quote(G3_BASE . G3_API, '#') . '/qr/\d+\?k=[a-f0-9]+#', $raw, $m)) {
        $qr = $m[0];
    }
}
g3_check('qr.mail_link', '' !== $qr, 'bez odkazu QR v e-maile kupujúceho');
$r = g3_http('GET', g3_path($qr));
g3_check('qr.page_200', 200 === $r[0] && str_contains($r[1], 'data-qr="') && str_contains($r[1], 'SK00 1100'), "status $r[0]");
g3_check('qr.headers', 'text/html; charset=utf-8' === ($r[2]['content-type'] ?? '') && 'noindex' === ($r[2]['x-robots-tag'] ?? '')
    && str_contains($r[2]['cache-control'] ?? '', 'no-store'), json_encode($r[2]));
$asset = preg_match('#<script src="([^"]*qrcode\.js[^"]*)"#', $r[1], $m) ? $m[1] : '';
g3_check('qr.asset_url', str_starts_with($asset, G3_BASE . '/user/plugins/prenota/assets/vendor/qrcode.js?ver='), $asset);
[$st] = g3_http('GET', g3_path($asset));
g3_check('qr.asset_200', 200 === $st, "status $st");
$badPath  = (string) preg_replace('/k=[a-f0-9]+/', 'k=bad', g3_path($qr));
[$st, $e] = g3_api('GET', substr($badPath, strlen(G3_API)));
g3_check('qr.bad_sig_404', 404 === $st && 'rzv_404' === ($e['code'] ?? ''), "status $st");

// 4. Hodnotenie: formulár, uloženie a poďakovanie.
[$st, $cat] = g3_api('GET', '/catalog');
$sid = (int) ($cat['services'][0]['id'] ?? 0);
[, $days]  = g3_api('GET', "/days?service=$sid");
$date      = (string) ($days['days'][0] ?? '');
[, $times] = g3_api('GET', "/times?service=$sid&date=$date");
[$st, $b]  = g3_api('POST', '/bookings', [
    'first_name' => 'G3', 'last_name' => 'Hodnotiteľ', 'email' => 'g3-rate@example.test', 'phone' => '0905111333',
    'service_id' => $sid, 'date' => $date, 'time' => (string) ($times['times'][0] ?? ''), 'terms' => 1,
]);
$bt = (string) ($b['token'] ?? '');
g3_check('rating.booking', 200 === $st && '' !== $bt, "status $st");
$past = (new DateTimeImmutable('-2 days', new DateTimeZone('Europe/Bratislava')));
$db->prepare("UPDATE rzv_bookings SET status = 'completed', start_at = ?, end_at = ? WHERE token = ?")
    ->execute([$past->format('Y-m-d 09:00:00'), $past->format('Y-m-d 10:00:00'), $bt]);
$r = g3_http('GET', '/?rzv_rate=' . $bt);
g3_check('rating.form_200', 200 === $r[0] && str_contains($r[1], 'name="stars"') && str_contains($r[1], 'method="post"'), "status $r[0]");
g3_check('rating.headers', g3_page_headers($r[2], 'text/html; charset=utf-8') && 'noindex' === ($r[2]['x-robots-tag'] ?? ''), json_encode($r[2]));
$r = g3_http('POST', '/?rzv_rate=' . $bt, '', http_build_query(['stars' => 5, 'comment' => "Výborné!\nĎakujem"]));
$saved = $db->query('SELECT r.stars, r.comment FROM rzv_ratings r JOIN rzv_bookings b ON b.id = r.booking_id WHERE b.token = '
    . $db->quote($bt))->fetch(PDO::FETCH_ASSOC) ?: [];
g3_check('rating.post_saved', 200 === $r[0] && '5' === (string) ($saved['stars'] ?? '') && "Výborné!\nĎakujem" === ($saved['comment'] ?? ''), "status $r[0] " . json_encode($saved));
g3_check('rating.post_thanks', !str_contains($r[1], 'name="stars"') && str_contains($r[1], '★★★★★'));
$r = g3_http('GET', '/?rzv_rate=' . $bt);
g3_check('rating.done_page', 200 === $r[0] && !str_contains($r[1], 'name="stars"') && str_contains($r[1], '★★★★★'));
g3_check('rating.unknown_normal_page', g3_normal_page(g3_http('GET', '/?rzv_rate=' . str_repeat('y', 32))));
g3_check('rating.empty_normal_page', g3_normal_page(g3_http('GET', '/?rzv_rate=')));

// 5. Odber .ics: zlý tvar a token dajú 404, platný token kalendár.
$r = g3_http('GET', '/?rzv_ical=bad');
g3_check('ical.bad_shape_404', 404 === $r[0] && '' === $r[1] && g3_page_headers($r[2], 'text/html; charset=utf-8'), "status $r[0]");
$r = g3_http('GET', '/?rzv_ical=0-' . str_repeat('0', 32));
g3_check('ical.bad_token_404', 404 === $r[0] && '' === $r[1], "status $r[0]");
$opts   = json_decode((string) file_get_contents(G3_DATA . '/options.json'), true);
$secret = (string) ($opts['rzv_sync']['feed_secret'] ?? '');
g3_check('ical.feed_secret', strlen($secret) >= 20);
$wid = (int) $db->query('SELECT worker_id FROM rzv_bookings WHERE token = ' . $db->quote($bt))->fetchColumn();
$db->prepare("UPDATE rzv_bookings SET status = 'confirmed', start_at = ?, end_at = ? WHERE token = ?")
    ->execute([$date . ' 09:00:00', $date . ' 10:00:00', $bt]);
foreach (['all' => 0, 'worker' => $wid] as $what => $w) {
    $tok = substr(hash_hmac('sha256', 'feed:' . $w, $secret), 0, 32);
    $r   = g3_http('GET', '/?rzv_ical=' . $w . '-' . $tok . ('worker' === $what ? '.ics' : ''));
    g3_check("ical.$what.200", 200 === $r[0] && str_starts_with($r[1], 'BEGIN:VCALENDAR') && str_contains($r[1], 'END:VEVENT'), "status $r[0]");
    g3_check("ical.$what.headers", g3_page_headers($r[2], 'text/calendar; charset=utf-8')
        && 'inline; filename="rezervacie.ics"' === ($r[2]['content-disposition'] ?? ''), json_encode($r[2]));
    g3_check("ical.$what.summary", str_contains(str_replace("\r\n ", '', $r[1]), 'SUMMARY:'));
}

// 6. Triedenie mien podľa jazyka webu (sk_SK) v administrácii.
$now = date('Y-m-d H:i:s');
$ins = $db->prepare('INSERT INTO rzv_customers (first_name, last_name, email, created_at) VALUES (?, ?, ?, ?)');
$last = ['Žák', 'Zeman', 'Šimko', 'Sedlák', 'Chovan', 'Hudák', 'Čierny', 'Cibula', 'Ábelová', 'adamec'];
foreach ($last as $i => $n) {
    $ins->execute(['G3', $n, "c$i@g3sort.test", $now]);
}
$ins = $db->prepare("INSERT INTO rzv_services (name, kind) VALUES (?, 'service')");
foreach (['G3 Žehlenie', 'G3 Strih', 'G3 Šampón', 'G3 Čistenie', 'G3 chémia', 'G3 Hĺbkové', 'G3 Cesto'] as $n) {
    $ins->execute([$n]);
}
$hash = password_hash(G3_PASS, PASSWORD_DEFAULT);
file_put_contents(G3_ACC . '/g3-manager.yaml', "state: enabled\nemail: g3-manager@example.test\nfullname: 'G3 manager'\n"
    . "language: sk\nhashed_password: '$hash'\naccess:\n  site:\n    login: true\n  prenota:\n    manage: true\n");
[, $html] = g3_http('GET', '/login', 'g3-manager');
$nonce = preg_match('/name="login-form-nonce" value="([^"]+)"/', $html, $m) ? $m[1] : '';
[$st] = g3_http('POST', '/login', 'g3-manager', http_build_query([
    'username' => 'g3-manager', 'password' => G3_PASS, 'login-form-nonce' => $nonce, 'task' => 'login.login',
]));
[, $form] = g3_http('GET', '/rezervacia', 'g3-manager');
$cfg = preg_match('/data-config="([^"]*)"/', $form, $m) ? json_decode(html_entity_decode($m[1], ENT_QUOTES), true) : null;
$tok = (string) ($cfg['nonce'] ?? '');
g3_check('sort.login', in_array($st, [302, 303], true) && 32 === strlen($tok), "status $st");
[$st, $rows] = g3_api('GET', '/admin/customers?q=g3sort.test', null, 'g3-manager', $tok);
// Hľadanie berie aj číslice textu ako telefón, preto len riadky s doménou testu.
$got = [];
foreach (is_array($rows) ? $rows : [] as $row) {
    if (str_ends_with((string) ($row['email'] ?? ''), '@g3sort.test')) {
        $got[] = (string) $row['last_name'];
    }
}
$sk  = ['Ábelová', 'adamec', 'Cibula', 'Čierny', 'Hudák', 'Chovan', 'Sedlák', 'Šimko', 'Zeman', 'Žák'];
g3_check('sort.customers_sk', 200 === $st && $sk === $got, "status $st " . implode(',', $got));
[$st, $list] = g3_api('GET', '/admin/crud/rzv-services?s=G3', null, 'g3-manager', $tok);
$names = [];
foreach (is_array($list) ? ($list['rows'] ?? []) : [] as $row) {
    if (preg_match('/G3 \p{L}+/u', html_entity_decode(implode(' ', (array) ($row['cells'] ?? [])), ENT_QUOTES), $m)) {
        $names[] = trim($m[0]);
    }
}
$want = ['G3 Cesto', 'G3 Čistenie', 'G3 Hĺbkové', 'G3 chémia', 'G3 Strih', 'G3 Šampón', 'G3 Žehlenie'];
g3_check('sort.services_sk', 200 === $st && $want === $names, "status $st " . implode(',', $names));
@unlink(G3_ACC . '/g3-manager.yaml');
@unlink(G3_DATA . '/settings.json');

echo "\n$ok OK, $fail FAIL\n";
exit($fail ? 1 : 0);
