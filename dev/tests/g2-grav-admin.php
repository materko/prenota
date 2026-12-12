<?php

/**
 * - Test G2: administrácia Prenota v testovacom Grave (kontajner prenota-grav), spúšťa ho dev/tests/g2-grav-admin.sh.
 * - Beží v kontajneri ako používateľ abc, zmaže údaje pluginu a nahrá ukážkové dáta ako G1.
 * - Založí testovacie účty g2-* s heslom len pre tento kontajner a prihlási ich cez formulár pluginu Login.
 * - Overí oprávnenia prenota.* v zozname oprávnení API (admin2), stránky administrácie podľa roly a menu.
 * - Overí trasy REST podľa roly (401, 403, 200), token relácie (chýbajúci, zlý, z inej relácie) a preklady JSON.
 * - Správca prepojí pracovníka s účtom vo formulári pracovníka; správca aj pracovník vytvoria a upravia rezerváciu.
 * - Parameter keep nechá účty a údaje pre test v jsdom (C:\tmp\f9b\admin.js); bez neho sa účty zmažú.
 * - Na konci vypíše „N OK, M FAIL“.
 */

declare(strict_types=1);

const G2_HTTP   = 'http://localhost';
const G2_API    = '/api/rzv/v1';
const G2_ADMIN  = '/prenota-admin';
const G2_DATA   = '/config/www/user/data/prenota';
const G2_ACC    = '/config/www/user/accounts';
const G2_SEED   = '/tmp/prenota-dev';
const G2_PLUGIN = '/config/www/user/plugins/prenota';
const G2_PASS   = 'G2-dummy-pass-7';

$ok   = 0;
$fail = 0;
$keep = in_array('keep', $argv, true);

function g2_check(string $name, bool $cond, string $info = ''): void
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
 * Požiadavka HTTP s cookie účtu (súbor v /tmp/prenota-dev), bez presmerovaní.
 *
 * @param array<string,mixed>|string|null $body    Telo JSON (pole) alebo formulár (reťazec).
 * @param list<string>                    $headers Ďalšie hlavičky.
 * @return array{0:int,1:string,2:array<string,string>}
 */
function g2_http(string $method, string $path, string $who = '', array|string|null $body = null, array $headers = []): array
{
    $ch = curl_init(G2_HTTP . $path);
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
        curl_setopt($ch, CURLOPT_COOKIEFILE, G2_SEED . "/cj-$who.txt");
        curl_setopt($ch, CURLOPT_COOKIEJAR, G2_SEED . "/cj-$who.txt");
    }
    if (is_array($body)) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, (string) json_encode($body));
    } elseif (is_string($body)) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $res  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, is_string($res) ? $res : '', $out];
}

/** @var array<string,string> Token relácie účtu (z objektu hostiteľa na stránke). */
$tokens = [];

/**
 * Požiadavka REST ako účet s jeho tokenom (alebo s $token, ak je zadaný).
 *
 * @param array<string,mixed>|null $json
 * @return array{0:int,1:mixed}
 */
function g2_api(string $method, string $route, string $who = '', ?array $json = null, ?string $token = null): array
{
    global $tokens;
    $token = $token ?? ($tokens[$who] ?? '');
    $h     = '' !== $token ? ['X-WP-Nonce: ' . $token] : [];
    [$code, $body] = g2_http($method, G2_API . $route, $who, $json, $h);
    return [$code, json_decode($body, true)];
}

/**
 * Objekt hostiteľa zo stránky (window.<var> = {...};).
 *
 * @return array<string,mixed>|null
 */
function g2_host(string $html, string $var): ?array
{
    if (!preg_match('/<script>window\.' . preg_quote($var, '/') . ' = (.*?);<\/script>/s', $html, $m)) {
        return null;
    }
    $data = json_decode($m[1], true);
    return is_array($data) ? $data : null;
}

/**
 * Slugy položiek menu stránky v poradí.
 *
 * @return list<string>
 */
function g2_menu(string $html): array
{
    if (!preg_match('#<nav class="rzv-grav-menu">(.*?)</nav>#s', $html, $m)) {
        return [];
    }
    preg_match_all('#<li[^>]*><a href="[^"]*' . preg_quote(G2_ADMIN, '#') . '(?:/([a-z0-9-]+))?"#', $m[1], $all);
    return array_map(static fn (string $s): string => '' === $s ? 'rzv-calendar' : $s, $all[1]);
}

function g2_db(): PDO
{
    $pdo = new PDO('sqlite:' . G2_DATA . '/prenota.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA busy_timeout = 10000');
    return $pdo;
}

/**
 * Prihlási účet cez formulár pluginu Login; vráti presmerovanie po prihlásení.
 */
function g2_login(string $who): string
{
    [, $html] = g2_http('GET', '/login', $who);
    $nonce = preg_match('/name="login-form-nonce" value="([^"]+)"/', $html, $m) ? $m[1] : '';
    [$code, , $h] = g2_http('POST', '/login', $who, http_build_query([
        'username' => $who, 'password' => G2_PASS, 'login-form-nonce' => $nonce, 'task' => 'login.login',
    ]), ['Content-Type: application/x-www-form-urlencoded']);
    return in_array($code, [302, 303], true) ? (string) ($h['location'] ?? '') : "status $code";
}

// 1. Čisté údaje a ukážkové dáta ako G1.
exec('rm -rf ' . escapeshellarg(G2_DATA) . ' ' . G2_SEED . '/cj-*.txt', $_, $rc);
[$st] = g2_http('GET', G2_API . '/catalog');
g2_check('setup.fresh', 200 === $st, "status $st");
exec('php ' . G2_SEED . '/seed.php ' . G2_PLUGIN . ' ' . G2_DATA . ' ' . G2_SEED . '/standalone-seed.php 2>&1', $out, $rc);
g2_check('setup.seed', 0 === $rc && in_array('seeded', $out, true), implode(' | ', $out));

// 2. Testovacie účty (heslo len pre testovací kontajner).
$accounts = [
    'g2-manager'  => ['prenota' => ['manage' => true, 'settings' => true]],
    'g2-manager2' => ['prenota' => ['manage' => true]],
    'g2-worker'   => ['prenota' => ['calendar' => true]],
    'g2-user'     => [],
    'g2-super'    => ['api' => ['login' => true, 'access' => true, 'super' => true]],
];
$hash = password_hash(G2_PASS, PASSWORD_DEFAULT);
foreach ($accounts as $name => $access) {
    $yaml = "state: enabled\nemail: $name@example.test\nfullname: 'G2 $name'\nlanguage: sk\nhashed_password: '$hash'\n"
        . "access:\n  site:\n    login: true\n";
    foreach ($access as $group => $rules) {
        $yaml .= "  $group:\n";
        foreach ($rules as $rule => $v) {
            $yaml .= "    $rule: " . ($v ? 'true' : 'false') . "\n";
        }
    }
    file_put_contents(G2_ACC . "/$name.yaml", $yaml);
}
g2_check('setup.accounts', 5 === count(glob(G2_ACC . '/g2-*.yaml') ?: []));

// 3. Bez prihlásenia: presmerovanie na prihlásenie a návrat na stránku po prihlásení.
[$st, , $h] = g2_http('GET', G2_ADMIN . '/rzv-bookings?status=confirmed', 'g2-manager');
g2_check('guest.redirect_login', 302 === $st && str_ends_with((string) ($h['location'] ?? ''), '/login'), "status $st");
$back = g2_login('g2-manager');
g2_check('login.manager_back', str_ends_with($back, G2_ADMIN . '/rzv-bookings?status=confirmed'), $back);
foreach (['g2-manager2', 'g2-worker', 'g2-user', 'g2-super'] as $who) {
    $to = g2_login($who);
    g2_check("login.$who", '' !== $to && !str_starts_with($to, 'status') && !str_ends_with($to, '/login'), $to);
}

// 4. Oprávnenia prenota.* v zozname oprávnení API (editor účtov v admin2).
[$st, $tok] = g2_http('POST', '/api/v1/auth/token', '', ['username' => 'g2-super', 'password' => G2_PASS]);
$tok  = json_decode($tok, true);
$jwt  = (string) ($tok['data']['access_token'] ?? $tok['access_token'] ?? '');
[$st, $perm] = g2_http('GET', '/api/v1/blueprints/users/permissions', '', null, ['Authorization: Bearer ' . $jwt]);
g2_check('permissions.api', 200 === $st && str_contains($perm, '"prenota.manage"') && str_contains($perm, '"prenota.settings"')
    && str_contains($perm, '"prenota.calendar"'), "status $st " . substr($perm, 0, 120));

// 5. Token relácie z formulára na stránke rezervácie (ako nonce formulára vo WordPresse) a stránky podľa roly.
foreach (array_keys($accounts) as $who) {
    [, $form] = g2_http('GET', '/rezervacia', $who);
    $cfg = preg_match('/data-config="([^"]*)"/', $form, $m) ? json_decode(html_entity_decode($m[1], ENT_QUOTES), true) : null;
    $tokens[$who] = (string) ($cfg['nonce'] ?? '');
}
g2_check('token.widget_32', 5 === count(array_filter($tokens, static fn (string $t): bool => 32 === strlen($t))));
g2_check('token.per_session', count(array_unique($tokens)) === count($tokens));
[, $form] = g2_http('GET', '/rezervacia');
$cfg = preg_match('/data-config="([^"]*)"/', $form, $m) ? json_decode(html_entity_decode($m[1], ENT_QUOTES), true) : null;
g2_check('token.widget_guest_empty', is_array($cfg) && '' === ($cfg['nonce'] ?? null));
$pages = [];
foreach (array_keys($accounts) as $who) {
    $pages[$who] = g2_http('GET', G2_ADMIN, $who);
}
foreach (['g2-user', 'g2-worker'] as $who) {
    g2_check("page.$who.403", 403 === $pages[$who][0] && [] === g2_menu($pages[$who][1])
        && !str_contains($pages[$who][1], 'admin-ui/calendar.js'), (string) $pages[$who][0]);
}
foreach (['g2-manager', 'g2-manager2', 'g2-super'] as $who) {
    $rzv = g2_host($pages[$who][1], 'RZV');
    g2_check("page.$who.calendar", 200 === $pages[$who][0] && ($rzv['nonce'] ?? '') === $tokens[$who], (string) $pages[$who][0]);
}
$expected = ['rzv-calendar', 'rzv-bookings', 'rzv-catalog', 'rzv-services', 'rzv-categories', 'rzv-addons', 'rzv-fields',
    'rzv-rentals', 'rzv-workers', 'rzv-blocked', 'rzv-resources', 'rzv-customers', 'rzv-tags', 'rzv-coupons',
    'rzv-voucher-types', 'rzv-vouchers', 'rzv-stats', 'rzv-health']; // čakacia listina, hodnotenia a platby sú vypnuté
$menu = g2_menu($pages['g2-manager'][1]);
g2_check('menu.manager_order', array_merge($expected, ['rzv-sync', 'rzv-settings']) === $menu, implode(',', $menu));
g2_check('menu.manager2_no_settings', $expected === g2_menu($pages['g2-manager2'][1]));
g2_check('menu.super_all', $menu === g2_menu($pages['g2-super'][1]));
$html = $pages['g2-manager'][1];
g2_check('menu.sk_labels', str_contains($html, '<html lang="sk-SK"') && str_contains($html, '>Zoznam rezervácií</a>')
    && str_contains($html, '>Nastavenia</a>') && str_contains($html, '>Služby a kategórie</a>')
    && !str_contains($html, '>All bookings<'));
g2_check('menu.groups', 7 === substr_count($html, 'class="rzv-grav-menu__group"')
    && str_contains($html, '<li class="off" data-slug="rzv-waitlist" aria-disabled="true"><span title="Vypnuté v nastaveniach">Čakacia listina</span>'));
g2_check('menu.logout', str_contains($html, '/login/task:login.logout/logout-nonce:'));
$i18n = strpos($html, 'admin-ui/i18n.js');
$data = strpos($html, 'wp.i18n.setLocaleData');
$cal  = strpos($html, 'admin-ui/calendar.js');
g2_check('i18n.order', false !== $i18n && false !== $data && false !== $cal && $i18n < $data && $data < $cal);
g2_check('i18n.sk_json', str_contains($html, '"lang":"sk_SK"') && str_contains($html, '"source":"admin-ui/calendar.js"'));
$wid = (int) g2_db()->query("SELECT id FROM rzv_workers WHERE name = 'Anna'")->fetchColumn();

// Každá obrazovka správcu: kontajner, objekt hostiteľa, skripty a preklady.
$screens = [
    'rzv-calendar' => ['id="rzv-calendar"', 'RZV', ['calendar']],
    'rzv-bookings' => ['id="rzv-bookings"', 'rzvListsHost', ['calendar', 'lists']],
    'rzv-catalog'  => ['id="rzc-app"', 'rzvCatalogHost', ['catalog']],
    'rzv-waitlist' => ['id="rzv-waitlist"', 'rzvListsHost', ['lists']],
    'rzv-payments' => ['id="rzv-payments"', 'rzvPaymentsHost', ['payments']],
    'rzv-ratings'  => ['id="rzv-ratings"', 'rzvListsHost', ['lists']],
    'rzv-stats'    => ['id="rzv-stats"', 'rzvStatsHost', ['stats']],
    'rzv-health'   => ['id="rzv-health"', 'rzvListsHost', ['lists']],
    'rzv-sync'     => ['id="rzv-sync"', 'rzvSyncHost', ['sync']],
    'rzv-settings' => ['id="rzv-settings"', 'rzvSettingsHost', ['settings']],
];
foreach (array_diff($expected, array_keys($screens)) as $slug) {
    $screens[$slug] = ['id="rzv-crud" data-slug="' . $slug . '"', 'rzvCrudHost', ['crud']];
}
$bad = [];
foreach ($screens as $slug => [$box, $var, $js]) {
    [$st, $page] = g2_http('GET', G2_ADMIN . ('rzv-calendar' === $slug ? '' : '/' . $slug), 'g2-manager');
    $host = g2_host($page, $var);
    $good = 200 === $st && str_contains($page, $box) && is_array($host) && ($host['nonce'] ?? '') === $tokens['g2-manager']
        && 'http://localhost:8793' . G2_API === ($host['api'] ?? '') && str_contains($page, '<li class="current" data-slug="');
    foreach ($js as $s) {
        $good = $good && str_contains($page, 'admin-ui/' . $s . '.js?ver=')
            && str_contains($page, '"source":"admin-ui/' . $s . '.js"');
    }
    if (in_array($var, ['rzvCrudHost', 'rzvListsHost', 'rzvPaymentsHost', 'rzvStatsHost', 'rzvSyncHost'], true)) {
        $good = $good && G2_ADMIN . ('rzv-calendar' === $slug ? '' : '/' . $slug) === parse_url((string) ($host['page'] ?? ''), PHP_URL_PATH);
    }
    if (!$good) {
        $bad[] = "$slug($st)";
    }
}
g2_check('screens.manager_' . count($screens), [] === $bad, implode(' ', $bad));
[$st, $page] = g2_http('GET', G2_ADMIN . '/rzv-catalog', 'g2-manager');
$cat = g2_host($page, 'rzvCatalogHost');
g2_check('screens.catalog_links', is_array(g2_host($page, 'rzvCatalog')) && isset($cat['links']['detail'], $cat['links']['health'])
    && !isset($cat['links']['tools']) && str_ends_with((string) $cat['links']['detail'], G2_ADMIN . '/{page}?edit={id}'));
[$st] = g2_http('GET', G2_ADMIN . '/rzv-settings', 'g2-manager2');
g2_check('screens.manager2_settings_403', 403 === $st, "status $st");
g2_check('screens.wp_links_script', str_contains($page, 'a[href^="admin.php?page="]') && str_contains($page, '"http://localhost:8793/prenota-admin" );'));
[$st] = g2_http('GET', G2_ADMIN . '/rzv-cennik', 'g2-manager');
g2_check('screens.wp_only_403', 403 === $st, "status $st");
foreach (['rzv-bookings', 'rzv-services', 'rzv-settings'] as $slug) {
    [$st] = g2_http('GET', G2_ADMIN . '/' . $slug, 'g2-worker');
    g2_check("screens.worker_$slug.403", 403 === $st, "status $st");
}

// 6. Trasy REST podľa roly.
$routes = [
    'GET /admin/bootstrap'         => ['calendar'],
    'GET /admin/bookings'          => ['manager'],
    'GET /admin/crud/rzv-services' => ['manager'],
    'GET /admin/stats'             => ['manager'],
    'GET /admin/settings'          => ['settings'],
    'GET /admin/sync'              => ['settings'],
];
$roles = [
    ''            => [],
    'g2-user'     => [],
    'g2-worker'   => [], // Ešte bez prepojenia s pracovníkom.
    'g2-manager2' => ['calendar', 'manager'],
    'g2-manager'  => ['calendar', 'manager', 'settings'],
    'g2-super'    => ['calendar', 'manager', 'settings'],
];
$bad = [];
$n   = 0;
foreach ($roles as $who => $has) {
    foreach ($routes as $call => [$need]) {
        [$m, $r] = explode(' ', $call);
        [$st, $e] = g2_api($m, $r, $who);
        $want = in_array($need, $has, true) ? 200 : ('' === $who ? 401 : 403);
        $n++;
        if ($st !== $want || (200 !== $want && 'rest_forbidden' !== ($e['code'] ?? ''))) {
            $bad[] = ('' === $who ? 'guest' : $who) . " $call=$st";
        }
    }
}
g2_check("rest.roles_$n", [] === $bad, implode(', ', $bad));

// 7. Token relácie.
$cookie = static fn (array $e): bool => 'rest_cookie_invalid_nonce' === ($e['code'] ?? '') && 403 === ($e['data']['status'] ?? 0);
[$st, $e] = g2_api('GET', '/admin/bookings', 'g2-manager', null, '');
g2_check('token.missing_403', 403 === $st && is_array($e) && $cookie($e), "status $st");
[$st, $e] = g2_api('POST', '/admin/bookings', 'g2-manager', ['x' => 1], '');
g2_check('token.missing_post_403', 403 === $st && is_array($e) && $cookie($e), "status $st");
[$st, $e] = g2_api('GET', '/admin/bookings', 'g2-manager', null, str_repeat('a', 32));
g2_check('token.bad_403', 403 === $st && is_array($e) && $cookie($e), "status $st");
[$st, $e] = g2_api('GET', '/admin/bookings', 'g2-manager', null, $tokens['g2-manager2']);
g2_check('token.other_session_403', 403 === $st && is_array($e) && $cookie($e), "status $st");
[$st] = g2_api('GET', '/catalog', 'g2-manager', null, '');
g2_check('token.public_missing_200', 200 === $st, "status $st");
[$st, $e] = g2_api('GET', '/catalog', 'g2-manager', null, 'bad');
g2_check('token.public_bad_403', 403 === $st && is_array($e) && $cookie($e), "status $st");
[$st] = g2_http('GET', G2_API . '/admin/bookings?_wpnonce=' . $tokens['g2-manager'], 'g2-manager');
g2_check('token.param_200', 200 === $st, "status $st");
[$st] = g2_api('GET', '/admin/bookings', '', null, $tokens['g2-manager']);
g2_check('token.without_cookie_401', 401 === $st, "status $st");

// 8. Prepojenie pracovníka s účtom vo formulári pracovníka.
[$st, $f] = g2_api('GET', '/admin/crud/rzv-workers/form?id=' . $wid, 'g2-manager');
$field = array_values(array_filter($f['fields'] ?? [], static fn (array $x): bool => 'user_id' === ($x['key'] ?? '')))[0] ?? [];
$opts  = $field['options'] ?? [];
$label = 'G2 g2-worker (g2-worker)';
$uid   = 0;
foreach ((array) $opts as $k => $v) {
    $text = is_array($v) ? (string) ($v['label'] ?? $v[1] ?? '') : (string) $v;
    $key  = is_array($v) ? (string) ($v['value'] ?? $v[0] ?? $k) : (string) $k;
    if ($label === $text) {
        $uid = (int) $key;
    }
}
g2_check('link.form_options', 200 === $st && $uid > 0 && count((array) $opts) >= 6, json_encode($opts) ?: '');
$before = g2_db()->query('SELECT * FROM rzv_workers WHERE id = ' . $wid)->fetch(PDO::FETCH_ASSOC);
$values = [];
foreach ($f['fields'] ?? [] as $x) {
    $k = (string) ($x['key'] ?? '');
    if ('' === $k || !array_key_exists($k, (array) $f['values'])) {
        continue;
    }
    $v = $f['values'][$k];
    if ('checkbox' === ($x['type'] ?? '') && !$v) {
        continue;
    }
    if ('hours' === ($x['type'] ?? '') && is_array($v)) {
        // Tvar ako serialize() v crud.js: hours[custom], hours[days][n][open], hours[days][n][intervals].
        $days = [];
        foreach ((array) ($v['days'] ?? []) as $d => $day) {
            $iv = array_map(static fn (array $i): string => $i[0] . '-' . $i[1], (array) ($day['intervals'] ?? []));
            $days[$d] = ['intervals' => implode(', ', $iv) ?: '09:00-17:00'] + (!empty($day['open']) ? ['open' => '1'] : []);
        }
        $v = ['days' => $days] + (!empty($v['custom']) ? ['custom' => '1'] : []);
    }
    $values[$k] = $v;
}
$values['user_id'] = (string) $uid;
[$st, $saved] = g2_api('POST', '/admin/crud/rzv-workers/save', 'g2-manager', ['id' => $wid, 'values' => $values]);
$after = g2_db()->query('SELECT * FROM rzv_workers WHERE id = ' . $wid)->fetch(PDO::FETCH_ASSOC);
g2_check('link.saved', 200 === $st && (int) ($after['user_id'] ?? 0) === $uid, "status $st " . json_encode($saved));
// Pracovný čas uloží formulár vždy (ako vo WordPresse); bez vlastného času platí čas prevádzky.
$hours = json_decode((string) ($after['hours'] ?? ''), true);
unset($before['user_id'], $after['user_id'], $before['hours'], $after['hours']);
$blank = static fn (array $r): array => array_map(static fn ($v) => $v ?? '', $r); // Prázdne pole formulára uloží '' namiesto NULL.
g2_check('link.row_unchanged', $blank($before) === $blank($after) && is_array($hours) && false === ($hours['custom'] ?? null), json_encode(array_diff_assoc($blank($after), $blank($before))) ?: '');
$map = json_decode((string) file_get_contents(G2_DATA . '/options.json'), true)['prenota_accounts'] ?? [];
g2_check('link.account_ids', isset($map['g2-worker'], $map['g2-manager']) && $uid === $map['g2-worker']);

// Teraz je g2-worker pracovník Anna: stránka a REST.
[$st, $page] = g2_http('GET', G2_ADMIN, 'g2-worker');
$rzv = g2_host($page, 'RZV');
g2_check('worker.me', 200 === $st && $wid === (int) ($rzv['me'] ?? 0), json_encode($rzv['me'] ?? null) ?: '');
g2_check('worker.menu', ['rzv-calendar'] === g2_menu($page) && str_contains($page, '>Môj kalendár</a>'));
[$st] = g2_api('GET', '/admin/bootstrap', 'g2-worker');
g2_check('worker.bootstrap_200', 200 === $st, "status $st");
[$st] = g2_api('GET', '/admin/bookings', 'g2-worker');
g2_check('worker.list_403', 403 === $st, "status $st");

// 9. Rezervácia cez REST administrácie: správca a pracovník.
$sid  = (int) g2_db()->query("SELECT id FROM rzv_services WHERE name = 'Haircut'")->fetchColumn();
$boris = (int) g2_db()->query("SELECT id FROM rzv_workers WHERE name = 'Boris'")->fetchColumn();
$date = (new DateTimeImmutable('+21 days', new DateTimeZone('Europe/Bratislava')))->format('Y-m-d');
$cust = ['first_name' => 'G2', 'last_name' => 'Admin', 'email' => 'g2-admin@example.test', 'phone' => '0905222333'];
[$st, $mb] = g2_api('POST', '/admin/bookings', 'g2-manager', $cust + ['service_id' => $sid, 'worker_id' => $boris, 'date' => $date, 'time' => '10:00']);
$mid = (int) ($mb['id'] ?? 0);
g2_check('booking.manager_create', 200 === $st && $mid > 0 && $boris === (int) ($mb['worker_id'] ?? 0), "status $st " . json_encode($mb));
[$st, $mu] = g2_api('POST', "/admin/bookings/$mid", 'g2-manager', ['note' => 'g2 manager', 'force' => 1]);
g2_check('booking.manager_edit', 200 === $st && 'g2 manager' === ($mu['note'] ?? ''), "status $st " . json_encode($mu));
[$st, $wb] = g2_api('POST', '/admin/bookings', 'g2-worker', $cust + ['service_id' => $sid, 'worker_id' => $boris, 'date' => $date, 'time' => '13:00']);
$own = (int) ($wb['id'] ?? 0);
g2_check('booking.worker_create_own', 200 === $st && $own > 0 && $wid === (int) ($wb['worker_id'] ?? 0), "status $st " . json_encode($wb));
[$st, $wu] = g2_api('POST', "/admin/bookings/$own", 'g2-worker', ['note' => 'g2 worker', 'force' => 1]);
g2_check('booking.worker_edit_own', 200 === $st && 'g2 worker' === ($wu['note'] ?? '') && $wid === (int) ($wu['worker_id'] ?? 0), "status $st");
[$st] = g2_api('POST', "/admin/bookings/$mid", 'g2-worker', ['note' => 'nesmie', 'force' => 1]);
g2_check('booking.worker_edit_other_403', 403 === $st, "status $st");
[$st] = g2_api('GET', "/admin/bookings/$mid", 'g2-worker');
g2_check('booking.worker_get_other_403', 403 === $st, "status $st");
$note = g2_db()->query("SELECT note FROM rzv_bookings WHERE id = $mid")->fetchColumn();
g2_check('booking.other_unchanged', 'g2 manager' === $note, (string) $note);

// 10. Adresy pre e-maily a export zákazníkov.
[$st, $list] = g2_api('GET', '/admin/bookings', 'g2-manager');
g2_check('urls.list_clear', str_contains((string) json_encode($list), 'http:\/\/localhost:8793\/prenota-admin\/rzv-bookings'));
[$st, $cf] = g2_api('GET', '/admin/crud/rzv-customers', 'g2-manager');
$exp = preg_match('#href="([^"]*rzv-export[^"]*)"#', (string) ($cf['header_html'] ?? json_encode($cf)), $m) ? html_entity_decode(stripslashes($m[1])) : '';
g2_check('export.link', str_contains($exp, G2_ADMIN . '/rzv-export?what=customers&_wpnonce=' . $tokens['g2-manager']), $exp);
[$st, $csv, $h] = g2_http('GET', (string) parse_url($exp, PHP_URL_PATH) . '?' . parse_url($exp, PHP_URL_QUERY), 'g2-manager');
g2_check('export.csv', 200 === $st && str_contains($h['content-disposition'] ?? '', 'rezervacie-customers-') && str_contains($csv, 'g2-admin@example.test'), "status $st");
[$st] = g2_http('GET', G2_ADMIN . '/rzv-export?what=customers&_wpnonce=bad', 'g2-manager');
g2_check('export.bad_token_403', 403 === $st, "status $st");

// 11. Návrat z Google bez platného stavu: hláška a späť na synchronizáciu.
[$st, , $h] = g2_http('GET', G2_ADMIN . '/rzv-google-oauth?state=x&code=y', 'g2-manager');
g2_check('oauth.redirect', 302 === $st && str_ends_with((string) ($h['location'] ?? ''), G2_ADMIN . '/rzv-sync'), "status $st");
[$st, $sync] = g2_api('GET', '/admin/sync', 'g2-manager');
g2_check('oauth.flash', str_contains((string) json_encode($sync, JSON_UNESCAPED_UNICODE), 'Prihlásenie cez Google vypršalo'), substr((string) json_encode($sync, JSON_UNESCAPED_UNICODE), 0, 200));
[$st] = g2_http('GET', G2_ADMIN . '/rzv-google-oauth?state=x', 'g2-manager2');
g2_check('oauth.manager2_403', 403 === $st, "status $st");
[$st, $s2] = g2_api('GET', '/admin/sync/form?provider=google', 'g2-manager');
g2_check('oauth.redirect_uri', str_contains((string) json_encode($s2), 'localhost:8793\/prenota-admin\/rzv-google-oauth') || str_contains((string) json_encode($s2), 'prenota-admin/rzv-google-oauth'), substr((string) json_encode($s2), 0, 160));

if (!$keep) {
    foreach (array_keys($accounts) as $name) {
        @unlink(G2_ACC . "/$name.yaml");
    }
    exec('rm -f ' . G2_SEED . '/cj-*.txt');
}

echo "\n$ok OK, $fail FAIL\n";
exit($fail ? 1 : 0);
