<?php
/**
 * Test jadra F2 – porty jadra a ich implementácia pre WordPress (Rezervacie\Bridge).
 * Spustenie: docker compose run --rm cli wp eval-file /dev-scripts/tests/f8-kernel.php
 * Potrebuje zostavené preklady (sh dev/i18n/build.sh).
 */
use Prenota\Core\Http\HttpError;
use Prenota\Core\Kernel;
use Rezervacie\Bridge\Wp;
use Rezervacie\Db;
use Rezervacie\I18n;
use Rezervacie\Settings;
use Rezervacie\Stripe;

use function Prenota\Core\__ as core__;
use function Prenota\Core\_n as core_n;

$fail = 0;
$ok   = function (string $name, bool $cond) use (&$fail) {
    echo ($cond ? '  OK   ' : '  FAIL ') . $name . "\n";
    if (! $cond) {
        $fail++;
    }
};

echo "Zostavenie\n";
$k = Wp::kernel();
$ok('Wp::kernel() zostaví jadro', Kernel::booted() && $k === Kernel::instance());
$ok('druhé volanie vráti to isté jadro', $k === Wp::kernel());

echo "Čas\n";
$ok('pásmo = wp_timezone', $k->clock()->timezone()->getName() === wp_timezone()->getName());
$ok('now ≈ time()', abs($k->clock()->now() - time()) <= 2);
$diff = abs(strtotime($k->localNow()) - strtotime(current_time('mysql')));
$ok('localNow ≈ current_time(mysql)', $diff <= 2);
$ok('Db::now ≈ current_time(mysql)', abs(strtotime(Db::now()) - strtotime(current_time('mysql'))) <= 2);
$ok('Db::tz cez jadro', Db::tz()->getName() === wp_timezone()->getName());
$tsLocal = $k->localTime(1800000000);
$ok("localTime = wp_date ($tsLocal)", wp_date('Y-m-d H:i:s', 1800000000) === $tsLocal);

echo "Nastavenia\n";
$ok('config get = Settings::get', $k->config()->get('currency') === Settings::get('currency'));
$ok('config predvolená hodnota', 'x' === $k->config()->get('nie_je_kluc', 'x'));
$ok('config all = Settings::all', $k->config()->all() === Settings::all());

echo "Preklad\n";
$sk = I18n::with('sk_SK', fn() => core__('Payment', 'rezervacie'));
$ok("Prenota\\Core\\__ sk: $sk", 'Platba' === $sk);
$p = I18n::with('cs_CZ', fn() => sprintf(core_n('%d item', '%d items', 5, 'rezervacie'), 5));
$ok("Prenota\\Core\\_n cs 5: $p", '5 položek' === $p);
$before = I18n::current();
$in     = $k->translator()->withLocale('cs_CZ', fn() => $k->translator()->locale());
$ok('withLocale prepne jazyk', 'cs_CZ' === $in);
$ok('withLocale vráti pôvodný jazyk', I18n::current() === $before);
$ok('en_US vráti pôvodný text', 'Payment' === I18n::with('en_US', fn() => core__('Payment', 'rezervacie')));

echo "Adresy\n";
$ok('home', home_url('/') === $k->urls()->home());
$ok('rest(pay/5)', rest_url('rzv/v1/pay/5') === $k->urls()->rest('pay/5'));
$ok('rest()', rest_url('rzv/v1') === $k->urls()->rest());
$ok('booking', Settings::booking_url(['a' => '1']) === $k->urls()->booking(['a' => '1']));

echo "Používateľ\n";
$uid = get_current_user_id();
wp_set_current_user(0);
\Rezervacie\Access::flush();
$ok('bez prihlásenia = hosť', 'guest' === $k->actor()->role() && -1 === $k->actor()->workerId());
$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
if ($admins) {
    wp_set_current_user((int) $admins[0]);
    \Rezervacie\Access::flush();
    $ok('administrátor = správca', $k->actor()->isManager() && 0 === $k->actor()->workerId());
}
wp_set_current_user($uid);
\Rezervacie\Access::flush();

echo "Pamäť\n";
$c = $k->cache();
$c->set('rzv_f8_test', ['a' => 1], 60);
$ok('set/get', ['a' => 1] === $c->get('rzv_f8_test'));
$ok('transient rovnaký', ['a' => 1] === get_transient('rzv_f8_test'));
$c->delete('rzv_f8_test');
$ok('delete → null', null === $c->get('rzv_f8_test'));

echo "Udalosti\n";
$seen = [];
$k->events()->listen('rzv_f8_event', function ($a, $b) use (&$seen) {
    $seen[] = [$a, $b];
});
do_action('rzv_f8_event', 1, 2);
$k->events()->dispatch('rzv_f8_event', 3, 4);
$ok('listen = add_action, dispatch = do_action', [[1, 2], [3, 4]] === $seen);
add_filter('rzv_f8_filter', fn($v, $n) => $v + $n, 10, 2);
$ok('filter = apply_filters', 7 === $k->events()->filter('rzv_f8_filter', 5, 2));

echo "HTTP\n";
$seenArgs = null;
$mock     = function ($pre, $args, $url) use (&$seenArgs) {
    $seenArgs = [$args['method'], $url, $args['timeout']];
    return [
        'headers'  => ['Content-Type' => 'application/json', 'ETag' => '"e1"'],
        'body'     => '{"ok":true}',
        'response' => ['code' => 201, 'message' => 'Created'],
        'cookies'  => [],
        'filename' => null,
    ];
};
add_filter('pre_http_request', $mock, 10, 3);
$r = $k->http()->request('put', 'https://example.invalid/x', ['timeout' => 7, 'body' => 'b']);
remove_filter('pre_http_request', $mock, 10);
$ok('metóda, adresa, timeout', ['PUT', 'https://example.invalid/x', 7] === $seenArgs);
$ok('stav a telo', 201 === $r->status && ['ok' => true] === $r->json());
$ok('hlavičky malými písmenami', '"e1"' === ($r->headers['etag'] ?? '') && 'application/json' === $r->header('Content-Type'));
$fake = fn() => new WP_Error('http_request_failed', 'cURL error 6: a & b');
add_filter('pre_http_request', $fake);
try {
    $k->http()->request('GET', 'https://example.invalid/');
    $ok('chyba spojenia → HttpError', false);
} catch (HttpError $e) {
    $ok('chyba spojenia → HttpError s pôvodnou správou', 'cURL error 6: a & b' === $e->getMessage());
}
remove_filter('pre_http_request', $fake);

echo "E-mail\n";
$mails = [];
$cap   = function ($pre, $atts) use (&$mails) {
    $mails[] = $atts;
    return true;
};
add_filter('pre_wp_mail', $cap, 10, 2);
$sent = $k->mail()->send('a@example.com', 'Predmet', 'Telo', ['Reply-To: b@example.com']);
remove_filter('pre_wp_mail', $cap, 10);
$ok('send cez wp_mail', $sent && 1 === count($mails) && 'Predmet' === $mails[0]['subject']);
$ok('hlavičky odovzdané', ['Reply-To: b@example.com'] === $mails[0]['headers']);

echo "Kľúč a podpisy\n";
$stored = \Rezervacie\Sync\Secrets::encrypt('heslo');
$ok('Sync\\Secrets = jadro s wp_salt(auth)', 'heslo' === (new \Prenota\Core\Security\Secrets(wp_salt('auth')))->decrypt($stored));
$t   = time();
$sig = 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.{}', 'whsec_f8');
$ok('Stripe podpis s časom z jadra', Stripe::verify_signature('{}', $sig, 'whsec_f8'));

echo "Databáza (Bridge\\Db)\n";
global $wpdb;
$d = $k->db();
$t = $d->table('tags');
$ok('table()', $wpdb->prefix . 'rzv_tags' === $t);
$id = $d->insert('tags', ['name' => 'f8 ? 100 %', 'color' => null, 'priority' => -7]);
$ok('insert vráti ID', $id > 0 && $id === (int) $wpdb->insert_id);
$ok('value so „?“ v reťazci', 'f8 ? 100 %' === $d->value("SELECT name FROM $t WHERE name LIKE '%?%' AND id = ?", [$id]));
$row = $d->row("SELECT * FROM $t WHERE id = ?", [$id]);
$ok('row: reťazce a null', is_array($row) && '-7' === $row['priority'] && null === $row['color']);
$ok('update s IS NULL', 1 === $d->update('tags', ['color' => '#123'], ['id' => $id, 'color' => null]));
$ok('column', ['#123'] === $d->column("SELECT color FROM $t WHERE id = ?", [$id]));
$ok('select', 1 === count($d->select("SELECT * FROM $t WHERE id IN (" . \Prenota\Core\Storage\Sql::in([$id]) . ')', [$id])));
try {
    $d->transaction(function () use ($d, $id) {
        $d->update('tags', ['priority' => 99], ['id' => $id]);
        throw new RuntimeException('stop');
    });
} catch (RuntimeException $e) {
    $ok('transakcia: ROLLBACK', '-7' === $d->value("SELECT priority FROM $t WHERE id = ?", [$id]));
}
$wpdb->suppress_errors(true);
try {
    $d->select("SELECT nie_je FROM $t");
    $ok('chyba SQL → DbError', false);
} catch (\Prenota\Core\Storage\DbError $e) {
    $ok('chyba SQL → DbError', false !== strpos($e->getMessage(), 'nie_je'));
}
$wpdb->suppress_errors(false);
$wpdb->last_error = '';
try {
    $d->value('SELECT ?', []);
    $ok('chýbajúci parameter → DbError', false);
} catch (\Prenota\Core\Storage\DbError $e) {
    $ok('chýbajúci parameter → DbError', true);
}
$ok('delete', 1 === $d->delete('tags', ['id' => $id]));
$ok('zámok GET_LOCK', $k->lock()->acquire('rzv_f8_lock', 1));
$k->lock()->release('rzv_f8_lock');

echo "Schéma z jadra\n";
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
$changes = [];
foreach (\Prenota\Core\Storage\Schema::mysql($wpdb->prefix . 'rzv_', $wpdb->get_charset_collate()) as $q) {
    $changes = array_merge($changes, dbDelta($q, false));
}
// MariaDB vypisuje typy so šírkou (bigint(20) unsigned), dbDelta to hlási ako zmenu aj pri rovnakom DDL.
$real = array_filter($changes, function ($c) {
    if (! preg_match('/from (.+) to (.+)$/', $c, $m)) {
        return true;
    }
    return strtolower(preg_replace('/\(\d+\)/', '', $m[1])) !== strtolower($m[2]);
});
$ok('dbDelta nad existujúcimi tabuľkami nič podstatné nemení (' . implode('; ', $real) . ')', [] === $real);

echo "Formát, voľby, chyby (F4)\n";
$ok('formatter date = wp_date', wp_date('l j. n. Y H:i', 1800000000) === $k->formatter()->date('l j. n. Y H:i', 1800000000));
$ok('formatter number = number_format_i18n', number_format_i18n(1234.5, 2) === $k->formatter()->number(1234.5, 2));
$ok('Format::money = Settings::money', Settings::money('12.5') === $k->get(\Prenota\Core\Domain\Format::class)->money('12.5'));
$k->options()->set('rzv_f8_option', ['a' => 1]);
$ok('options set/get', ['a' => 1] === $k->options()->get('rzv_f8_option') && ['a' => 1] === get_option('rzv_f8_option'));
delete_option('rzv_f8_option');
$ok('options predvolená hodnota', 'x' === $k->options()->get('rzv_f8_option', 'x'));
$w = \Rezervacie\Bridge\Errors::wp(new \Prenota\Core\DomainError('rzv_x', 'Správa', 409, ['field' => 'email']));
$ok('DomainError → WP_Error', 'rzv_x' === $w->get_error_code() && 'Správa' === $w->get_error_message() && ['status' => 409, 'field' => 'email'] === $w->get_error_data());
$w = \Rezervacie\Bridge\Errors::wp(new \Prenota\Core\DomainError('rzv_y', 'Bez stavu'));
$ok('DomainError bez stavu → WP_Error bez údajov', null === $w->get_error_data());
$r = \Rezervacie\Bridge\Errors::call(function () {
    throw new \Prenota\Core\DomainError('rzv_z', 'z');
});
$ok('Errors::call vráti WP_Error', is_wp_error($r) && 'rzv_z' === $r->get_error_code());
$ok('Errors::call vráti výsledok', 5 === \Rezervacie\Bridge\Errors::call(fn() => 5));
$ok('urls admin = admin_url', admin_url('admin.php?page=rzv-bookings&edit=5') === $k->urls()->admin('rzv-bookings', ['edit' => 5]));
$ok('secrets hmac = hash_hmac s wp_salt', hash_hmac('sha256', 'rzv-pay-5', wp_salt('auth')) === $k->secrets()->hmac('rzv-pay-5'));
$ok('actor userId = get_current_user_id', get_current_user_id() === $k->actor()->userId());
$ok('translator siteLocale = get_locale', get_locale() === $k->translator()->siteLocale());
wp_clear_scheduled_hook('rzv_f8_once');
$k->scheduler()->once('rzv_f8_once');
$first = wp_next_scheduled('rzv_f8_once');
$k->scheduler()->once('rzv_f8_once', time() + 3600);
$ok('scheduler once = wp_schedule_single_event, druhýkrát nič', $first && $first === wp_next_scheduled('rzv_f8_once'));
wp_clear_scheduled_hook('rzv_f8_once');

echo $fail ? "\nZLYHALO: $fail\n" : "\nVšetko OK\n";
