<?php
/**
 * - Test F10 – REST API: zachytí dnešné správanie všetkých trás pred presunom obsluhy do jadra.
 * - Spustenie: docker compose run --rm cli wp eval-file /dev-scripts/tests/f10-rest.php (alebo cl_wpcli.sh).
 * - Pokrýva úspech aj typické chyby (400, 403/401, 404, 409, 429, honeypot) pre každú trasu z Rest::register().
 * - Pri trasách s presmerovaním a exit (/pay/{id}, /qr/{id}, /stripe/return) testuje len chybovú vetvu (zlý podpis k).
 * - Zapisuje normalizovaný snímok odpovedí do RZV_SNAPSHOT, inak (tento spúšťací skript premennú nevie preniesť)
 *   do /dev-scripts/_rest-snapshot.json – pozri správu na konci behu.
 * - Potrebuje službu id 1 a pracovníka id 1 (rovnaká požiadavka ako f2-online.php, f3.php, f6-worker.php).
 */
use Rezervacie\Access;
use Rezervacie\Booking;
use Rezervacie\Db;
use Rezervacie\Install;
use Rezervacie\Payments;
use Rezervacie\Settings;
use Rezervacie\Vouchers;

global $wpdb;
$fail = 0;
$ok   = function (string $name, bool $cond) use (&$fail) {
    echo ($cond ? '  OK   ' : '  FAIL ') . $name . "\n";
    if (! $cond) {
        $fail++;
    }
};

/* ---------- pomocníci ---------- */

// Štyri odlišné dni v budúcnosti (pondelok + N týždňov), nech sa rezervácie a blokácie nekrížia.
$day = fn(int $plus = 0) => (new DateTimeImmutable('monday next week', Db::tz()))->modify('+' . (7 + $plus * 7) . ' day')->format('Y-m-d');
$D0  = $day(0); // bookingy A (guest) a B (admin)
$D1  = $day(1); // blokovaný čas
$D2  = $day(2); // admin/times
$D3  = $day(3); // waitlist

$EMAIL = 'f10-rest@example.test';

// E-maily sa nezasielajú skutočne, len zachytia (test nepotrebuje poštový server).
$mails = [];
add_filter('pre_wp_mail', function ($r, $a) use (&$mails) {
    $mails[] = $a;
    return true;
}, 10, 2);

$call = function (string $method, string $path, array $body = [], array $query = []) {
    $r = new WP_REST_Request($method, '/rzv/v1' . $path);
    if ($body) {
        $r->set_header('Content-Type', 'application/json');
        $r->set_body(wp_json_encode($body));
    }
    if ($query) {
        $r->set_query_params($query);
    }
    $res = rest_do_request($r);
    return [$res->get_status(), $res->get_data()];
};

$snap = [];
$t    = function (string $key, string $method, string $path, array $body = [], array $query = []) use ($call, &$snap) {
    [$st, $d] = $call($method, $path, $body, $query);
    $snap[$key] = ['status' => $st, 'data' => $d];
    return [$st, $d];
};
$deny = fn(int $st) => 401 === $st || 403 === $st;

// Upratanie vlastných dát (podľa e-mailu testu) – spustí sa aj na začiatku, ak po prerušenom behu niečo zostalo.
$clean = function () use ($wpdb, $EMAIL) {
    $cid = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE email = %s', Db::t('customers'), $EMAIL));
    if ($cid) {
        $ids = array_map('intval', $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE customer_id = %d', Db::t('bookings'), $cid)));
        foreach ($ids as $id) {
            $wpdb->delete(Db::t('payments'), ['booking_id' => $id]);
            $wpdb->delete(Db::t('bookings'), ['id' => $id]);
        }
        $wpdb->delete(Db::t('waitlist'), ['customer_id' => $cid]);
        $wpdb->delete(Db::t('customers'), ['id' => $cid]);
    }
    $vids = array_map('intval', $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE buyer_email = %s', Db::t('vouchers'), $EMAIL)));
    foreach ($vids as $id) {
        $wpdb->delete(Db::t('payments'), ['voucher_id' => $id]);
        $wpdb->delete(Db::t('vouchers'), ['id' => $id]);
    }
    $wpdb->delete(Db::t('voucher_types'), ['name' => 'F10 Test Voucher']);
    $wpdb->delete(Db::t('services'), ['name' => 'F10 Test Service']);
    $wpdb->delete(Db::t('blocked'), ['note' => 'f10-rest']);
};
$clean();

// Obmedzenie pokusov (throttle) sa ukladá cez transienty, ktoré môžu prežiť aj do ďalšieho behu
// (perzistentná object cache) – pred testom ho pre istotu vynulovať, nech je počet pokusov vždy od nuly.
$reset_throttle = function (string $key) {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
    delete_transient('rzv_thr_' . $key . '_' . md5($ip));
};
foreach (['book', 'wait', 'quote', 'voucher'] as $k) {
    $reset_throttle($k);
}

Install::add_caps();
$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
if (! $admins) {
    echo "  SKIP chýba administrátor\n";
    return;
}
$admin = (int) $admins[0];
$orig  = Settings::all();

// Presný popisok dátumu, ktorý vytvorí public_booking() pre rezerváciu A o 09:00 D+0 – na normalizáciu snímku.
$label_src = wp_date(_x('l, n/j/Y', 'date format', 'rezervacie'), Db::dt($D0 . ' 09:00')->getTimestamp(), Db::tz());

try {
    /* ========== 1. Verejný katalóg ========== */
    wp_set_current_user(0);
    Access::flush();

    [$st, $d] = $t('catalog', 'GET', '/catalog');
    $ok('katalóg 200', 200 === $st && is_array($d['services'] ?? null) && is_array($d['categories'] ?? null));

    [$st, $d] = $t('days.success', 'GET', '/days', [], ['service' => 1, 'month' => substr($D0, 0, 7)]);
    $ok('voľné dni 200', 200 === $st && isset($d['days']));
    [$st] = $t('days.error', 'GET', '/days', [], ['service' => 0, 'month' => substr($D0, 0, 7)]);
    $ok('voľné dni: neplatná služba 400', 400 === $st);

    [$st, $d] = $t('times.success', 'GET', '/times', [], ['service' => 1, 'date' => $D0]);
    $ok('voľné časy 200', 200 === $st && isset($d['times']));
    [$st] = $t('times.error', 'GET', '/times', [], ['service' => 1, 'date' => 'bad-date']);
    $ok('voľné časy: neplatný dátum 400', 400 === $st);

    /* ========== 2. Rezervácia zákazníkom (/bookings) a správa (/manage) ========== */
    $person = ['first_name' => 'Guest', 'last_name' => 'Test', 'email' => $EMAIL, 'phone' => '0905111222'];

    [$st, $d] = $t('bookings.success', 'POST', '/bookings', $person + ['service_id' => 1, 'worker_id' => 1, 'date' => $D0, 'time' => '09:00', 'terms' => 1]);
    $ok('rezervácia 200 s tokenom', 200 === $st && ! empty($d['token']) && ! empty($d['status']));
    $tokenA = (string) ($d['token'] ?? '');
    $bookingA = Booking::by_token($tokenA);
    $aId = (int) ($bookingA['id'] ?? 0);
    $ok('rezervácia A vytvorená v DB', $aId > 0);

    [$st] = $t('bookings.honeypot', 'POST', '/bookings', $person + ['website' => 'http://spam.example', 'service_id' => 1, 'worker_id' => 1, 'date' => $D0, 'time' => '09:00', 'terms' => 1]);
    $ok('rezervácia: honeypot 400', 400 === $st);

    [$st] = $t('bookings.terms', 'POST', '/bookings', $person + ['service_id' => 1, 'worker_id' => 1, 'date' => $D0, 'time' => '09:00']);
    $ok('rezervácia: bez súhlasu s podmienkami 400', 400 === $st);

    $hits = 0;
    do {
        [$st429] = $call('POST', '/bookings', $person + ['service_id' => 1, 'worker_id' => 1, 'date' => $D0, 'time' => '09:00']);
        $hits++;
    } while (429 !== $st429 && $hits < 20);
    $snap['bookings.throttle'] = ['status' => $st429, 'data' => null];
    $ok('rezervácia: 429 po prekročení limitu pokusov (' . $hits . ' pokusov)', 429 === $st429);

    [$st, $d] = $t('manage_get.success', 'GET', '/manage/' . $tokenA);
    $ok('správa rezervácie 200', 200 === $st && isset($d['booking']));
    [$st] = $t('manage_get.404', 'GET', '/manage/neexistujucitoken000000000000');
    $ok('správa rezervácie: neplatný token 404', 404 === $st);

    [$st] = $t('manage_pay.400', 'POST', '/manage/' . $tokenA . '/pay');
    $ok('platba online: nedostupná (vypnutá) 400', 400 === $st);

    Settings::set('online_enabled', 1);
    Settings::set('stripe_secret', 'sk_test_neplatny_kluc_na_test');
    [$st] = $t('manage_pay.502', 'POST', '/manage/' . $tokenA . '/pay');
    $ok('platba online: neplatný kľúč Stripe 502', 502 === $st);

    [$st] = $t('manage_pay.404', 'POST', '/manage/neexistujucitoken000000000000/pay');
    $ok('platba online: neplatný token 404', 404 === $st);

    [$st] = $t('manage_cancel.400', 'POST', '/manage/neexistujucitoken000000000000/cancel');
    $ok('zrušenie: neplatný token 400', 400 === $st);
    [$st, $d] = $t('manage_cancel.success', 'POST', '/manage/' . $tokenA . '/cancel');
    $ok('zrušenie rezervácie 200', 200 === $st && 'cancelled' === ($d['booking']['status'] ?? ($d['booking'] ?? '')));

    /* ========== 3. Cenová ponuka (/quote) ========== */
    [$st, $d] = $t('quote.success', 'POST', '/quote', ['service_id' => 1, 'addons' => [], 'codes' => []]);
    $ok('cenová ponuka 200', 200 === $st && isset($d['total']));
    [$st] = $t('quote.error', 'POST', '/quote', ['service_id' => 999999]);
    $ok('cenová ponuka: neplatná služba 400', 400 === $st);

    /* ========== 4. Administrácia rezervácií ========== */
    wp_set_current_user($admin);
    Access::flush();

    $adminPerson = ['first_name' => 'Admin', 'last_name' => 'Created', 'email' => $EMAIL, 'phone' => '0905111222'];
    [$st, $d] = $t('admin_create.success', 'POST', '/admin/bookings', $adminPerson + ['service_id' => 1, 'worker_id' => 1, 'date' => $D0, 'time' => '13:00']);
    $ok('admin: vytvorenie rezervácie 200', 200 === $st && ! empty($d['id']));
    $bId = (int) ($d['id'] ?? 0);

    [$st] = $t('admin_create.400', 'POST', '/admin/bookings', $adminPerson + ['service_id' => 999999, 'date' => $D0, 'time' => '15:00']);
    $ok('admin: vytvorenie rezervácie – neplatná služba 400', 400 === $st);

    wp_set_current_user(0);
    Access::flush();
    [$st] = $t('admin_create.403', 'POST', '/admin/bookings', $adminPerson + ['service_id' => 1, 'date' => $D0, 'time' => '16:00']);
    $ok('admin: vytvorenie rezervácie – hosť bez prístupu', $deny($st));
    wp_set_current_user($admin);
    Access::flush();

    [$st, $d] = $t('admin_calendar.success', 'GET', '/admin/calendar', [], ['from' => $D0, 'to' => $D0]);
    $ok('admin: kalendár 200 obsahuje B', 200 === $st && in_array($bId, array_map('intval', array_column($d['bookings'] ?? [], 'id')), true));
    [$st] = $t('admin_calendar.400', 'GET', '/admin/calendar', [], ['from' => 'bad', 'to' => 'bad']);
    $ok('admin: kalendár – neplatný rozsah 400', 400 === $st);
    wp_set_current_user(0);
    Access::flush();
    [$st] = $t('admin_calendar.403', 'GET', '/admin/calendar', [], ['from' => $D0, 'to' => $D0]);
    $ok('admin: kalendár – hosť bez prístupu', $deny($st));
    wp_set_current_user($admin);
    Access::flush();

    [$st, $d] = $t('admin_get.success', 'GET', '/admin/bookings/' . $bId);
    $ok('admin: detail rezervácie 200', 200 === $st && (int) ($d['id'] ?? 0) === $bId);
    [$st] = $t('admin_get.404', 'GET', '/admin/bookings/999999999');
    $ok('admin: detail rezervácie – neexistuje 404', 404 === $st);
    wp_set_current_user(0);
    Access::flush();
    [$st] = $t('admin_get.403', 'GET', '/admin/bookings/' . $bId);
    $ok('admin: detail rezervácie – hosť bez prístupu', $deny($st));
    wp_set_current_user($admin);
    Access::flush();

    [$st, $d] = $t('admin_update.success', 'POST', '/admin/bookings/' . $bId, ['note' => 'f10-rest updated']);
    $ok('admin: úprava rezervácie 200', 200 === $st && 'f10-rest updated' === ($d['note'] ?? ''));
    [$st] = $t('admin_update.400', 'POST', '/admin/bookings/999999999', ['note' => 'x']);
    $ok('admin: úprava rezervácie – neexistuje 400', 400 === $st);
    wp_set_current_user(0);
    Access::flush();
    [$st] = $t('admin_update.403', 'POST', '/admin/bookings/' . $bId, ['note' => 'y']);
    $ok('admin: úprava rezervácie – hosť bez prístupu', $deny($st));
    wp_set_current_user($admin);
    Access::flush();

    [$st, $d] = $t('admin_times.success', 'GET', '/admin/times', [], ['service' => 1, 'worker' => 1, 'date' => $D2]);
    $ok('admin: voľné časy 200', 200 === $st && isset($d['times']));
    [$st] = $t('admin_times.400', 'GET', '/admin/times', [], ['service' => 1, 'worker' => 1, 'date' => 'bad']);
    $ok('admin: voľné časy – neplatný dátum 400', 400 === $st);
    wp_set_current_user(0);
    Access::flush();
    [$st] = $t('admin_times.403', 'GET', '/admin/times', [], ['service' => 1, 'worker' => 1, 'date' => $D2]);
    $ok('admin: voľné časy – hosť bez prístupu', $deny($st));
    wp_set_current_user($admin);
    Access::flush();

    [$st, $d] = $t('admin_customers.success', 'GET', '/admin/customers', [], ['q' => $EMAIL]);
    $ok('admin: vyhľadanie zákazníka 200', 200 === $st && in_array($EMAIL, array_column($d, 'email'), true));
    wp_set_current_user(0);
    Access::flush();
    [$st] = $t('admin_customers.403', 'GET', '/admin/customers', [], ['q' => $EMAIL]);
    $ok('admin: vyhľadanie zákazníka – hosť bez prístupu', $deny($st));
    wp_set_current_user($admin);
    Access::flush();

    [$st, $d] = $t('admin_block.success', 'POST', '/admin/blocked', ['worker_id' => 1, 'start' => $D1 . ' 08:00', 'end' => $D1 . ' 09:00', 'note' => 'f10-rest']);
    $ok('admin: blokovanie času 200', 200 === $st && ! empty($d['id']));
    $blId = (int) ($d['id'] ?? 0);
    [$st] = $t('admin_block.400', 'POST', '/admin/blocked', ['worker_id' => 1, 'start' => 'bad', 'end' => 'bad', 'note' => 'f10-rest']);
    $ok('admin: blokovanie času – neplatný čas 400', 400 === $st);
    wp_set_current_user(0);
    Access::flush();
    [$st] = $t('admin_block.403', 'POST', '/admin/blocked', ['worker_id' => 1, 'start' => $D1 . ' 10:00', 'end' => $D1 . ' 11:00']);
    $ok('admin: blokovanie času – hosť bez prístupu', $deny($st));
    [$st] = $t('admin_unblock.403', 'DELETE', '/admin/blocked/' . $blId);
    $ok('admin: zrušenie blokovania – hosť bez prístupu', $deny($st));
    wp_set_current_user($admin);
    Access::flush();
    [$st] = $t('admin_unblock.success', 'DELETE', '/admin/blocked/' . $blId);
    $ok('admin: zrušenie blokovania 200', 200 === $st);

    /* ========== 5. Strom kategórií a služieb (/admin/tree) ========== */
    [$st, $treeData] = $t('admin_tree_get.success', 'GET', '/admin/tree');
    $ok('admin: strom služieb 200', 200 === $st && isset($treeData['rev']));
    $oldRev = (int) ($treeData['rev'] ?? 0);
    wp_set_current_user(0);
    Access::flush();
    [$st] = $t('admin_tree_get.403', 'GET', '/admin/tree');
    $ok('admin: strom služieb – hosť bez prístupu', $deny($st));
    wp_set_current_user($admin);
    Access::flush();

    [$st] = $t('admin_tree_save.400', 'POST', '/admin/tree', ['rev' => $oldRev]);
    $ok('admin: uloženie stromu – chýba categories 400', 400 === $st);

    $treeBody = [
        'rev'           => $oldRev,
        'categories'    => $treeData['categories'] ?? [],
        'uncategorized' => $treeData['uncategorized'] ?? [],
    ];
    [$st, $d] = $t('admin_tree_save.success', 'POST', '/admin/tree', $treeBody);
    $ok('admin: uloženie stromu (bezo zmeny) 200', 200 === $st && (int) ($d['rev'] ?? -1) === $oldRev + 1);

    [$st] = $t('admin_tree_save.409', 'POST', '/admin/tree', $treeBody); // rev je už neplatná
    $ok('admin: uloženie stromu – zastaraná revízia 409', 409 === $st);

    wp_set_current_user(0);
    Access::flush();
    [$st] = $t('admin_tree_save.403', 'POST', '/admin/tree', $treeBody);
    $ok('admin: uloženie stromu – hosť bez prístupu', $deny($st));
    wp_set_current_user($admin);
    Access::flush();

    /* ========== 6. Rýchla oprava (/admin/quickfix) ========== */
    $wpdb->insert(Db::t('services'), ['name' => 'F10 Test Service', 'kind' => 'service', 'active' => 0, 'visible' => 0, 'duration' => 0, 'price' => 0]);
    $qId = (int) $wpdb->insert_id;

    [$st, $d] = $t('admin_quickfix.success', 'POST', '/admin/quickfix', ['type' => 'service', 'id' => $qId, 'field' => 'duration', 'value' => 45]);
    $ok('admin: rýchla oprava 200', 200 === $st && ! empty($d['ok']) && isset($d['issues']));
    [$st] = $t('admin_quickfix.400', 'POST', '/admin/quickfix', ['type' => 'service', 'id' => $qId, 'field' => 'bogus', 'value' => 1]);
    $ok('admin: rýchla oprava – neplatné pole 400', 400 === $st);
    wp_set_current_user(0);
    Access::flush();
    [$st] = $t('admin_quickfix.403', 'POST', '/admin/quickfix', ['type' => 'service', 'id' => $qId, 'field' => 'duration', 'value' => 1]);
    $ok('admin: rýchla oprava – hosť bez prístupu', $deny($st));
    wp_set_current_user($admin);
    Access::flush();
    $wpdb->delete(Db::t('services'), ['id' => $qId]); // upratanie hneď, nech neovplyvní Kontrolu katalógu v ďalších testoch

    /* ========== 7. Platby v administrácii ========== */
    [$st, $d] = $t('admin_payment.success', 'POST', '/admin/payments', ['booking_id' => $bId, 'amount' => 5, 'method' => 'cash']);
    $ok('admin: zápis platby 200', 200 === $st && 'paid' === ($d['status'] ?? ''));
    $paidPaymentId = (int) ($d['id'] ?? 0);
    [$st] = $t('admin_payment.400', 'POST', '/admin/payments', ['booking_id' => $bId, 'amount' => 0]);
    $ok('admin: zápis platby – nulová suma 400', 400 === $st);
    wp_set_current_user(0);
    Access::flush();
    [$st] = $t('admin_payment.403', 'POST', '/admin/payments', ['booking_id' => $bId, 'amount' => 5]);
    $ok('admin: zápis platby – hosť bez prístupu', $deny($st));
    wp_set_current_user($admin);
    Access::flush();

    $pendingPaymentId = Payments::create(['booking_id' => $bId, 'method' => 'transfer', 'amount' => 3, 'status' => 'pending']);
    [$st, $d] = $t('admin_payment_paid.success', 'POST', '/admin/payments/' . $pendingPaymentId . '/paid', ['method' => 'cash']);
    $ok('admin: oznacenie platby ako zaplatenej 200', 200 === $st && 'paid' === ($d['status'] ?? ''));
    [$st] = $t('admin_payment_paid.404', 'POST', '/admin/payments/999999999/paid');
    $ok('admin: oznacenie platby – neexistuje 404', 404 === $st);
    wp_set_current_user(0);
    Access::flush();
    [$st] = $t('admin_payment_paid.403', 'POST', '/admin/payments/' . $pendingPaymentId . '/paid');
    $ok('admin: oznacenie platby – hosť bez prístupu', $deny($st));
    wp_set_current_user($admin);
    Access::flush();

    /* ========== 8. Poukážky ========== */
    $wpdb->insert(Db::t('voucher_types'), ['name' => 'F10 Test Voucher', 'kind' => 'value', 'value' => 20, 'price' => 20, 'sell_online' => 1, 'active' => 1]);
    $vtId = (int) $wpdb->insert_id;

    wp_set_current_user(0);
    Access::flush();
    [$st, $d] = $t('voucher_types.success', 'GET', '/voucher-types');
    $ok('poukážky: zoznam typov 200', 200 === $st && is_array($d['types'] ?? null));

    $voucherBody = ['type_id' => $vtId, 'buyer_name' => 'Guest Buyer', 'buyer_email' => $EMAIL, 'terms' => 1];
    [$st, $d] = $t('voucher_order.success', 'POST', '/vouchers/order', $voucherBody);
    $ok('poukážky: objednávka 200', 200 === $st && ! empty($d['ok']) && 'unpaid' === ($d['status'] ?? ''));
    [$st] = $t('voucher_order.honeypot', 'POST', '/vouchers/order', $voucherBody + ['website' => 'x']);
    $ok('poukážky: honeypot 400', 400 === $st);
    [$st] = $t('voucher_order.terms', 'POST', '/vouchers/order', ['type_id' => $vtId, 'buyer_name' => 'Guest Buyer', 'buyer_email' => $EMAIL]);
    $ok('poukážky: bez súhlasu s podmienkami 400', 400 === $st);
    [$st] = $t('voucher_order.invalid_type', 'POST', '/vouchers/order', ['type_id' => 999999, 'buyer_name' => 'Guest Buyer', 'buyer_email' => $EMAIL, 'terms' => 1]);
    $ok('poukážky: neplatný typ 400', 400 === $st);

    // Vlastná poukážka priamo cez jadro (REST odpoveď neobsahuje id) – fixtúra pre admin_voucher_paid.
    $vFixture = Vouchers::order(['type_id' => $vtId, 'buyer_name' => 'Guest Buyer', 'buyer_email' => $EMAIL]);
    $ok('príprava: vlastná poukážka', ! is_wp_error($vFixture));
    $vId = is_wp_error($vFixture) ? 0 : (int) $vFixture['id'];

    wp_set_current_user($admin);
    Access::flush();
    [$st, $d] = $t('admin_voucher_paid.success', 'POST', '/admin/vouchers/' . $vId . '/paid');
    $ok('admin: aktivácia poukážky 200', 200 === $st && 'active' === ($d['status'] ?? ''));
    [$st] = $t('admin_voucher_paid.404', 'POST', '/admin/vouchers/999999999/paid');
    $ok('admin: aktivácia poukážky – neexistuje 404', 404 === $st);
    wp_set_current_user(0);
    Access::flush();
    [$st] = $t('admin_voucher_paid.403', 'POST', '/admin/vouchers/' . $vId . '/paid');
    $ok('admin: aktivácia poukážky – hosť bez prístupu', $deny($st));

    /* ========== 9. Čakacia listina ========== */
    $waitBody = ['service_id' => 1, 'date' => $D3, 'first_name' => 'Guest', 'last_name' => 'Test', 'email' => $EMAIL, 'phone' => '0905111222'];
    [$st] = $t('waitlist.off', 'POST', '/waitlist', $waitBody);
    $ok('čakacia listina: vypnutá 400', 400 === $st);
    Settings::set('waitlist', 1);
    [$st, $d] = $t('waitlist.success', 'POST', '/waitlist', $waitBody);
    $ok('čakacia listina: pridanie 200', 200 === $st && ! empty($d['ok']));

    /* ========== 10. Platby – odkazy s podpisom (len chybové vetvy, úspech by ukončil skript) ========== */
    [$st] = $t('pay_redirect.404', 'GET', '/pay/' . $paidPaymentId, [], ['k' => 'bad']);
    $ok('odkaz na platbu: zlý podpis 404', 404 === $st);
    [$st] = $t('qr_page.404', 'GET', '/qr/' . $paidPaymentId, [], ['k' => 'bad']);
    $ok('QR stránka: zlý podpis 404', 404 === $st);
    [$st] = $t('stripe_return.404', 'GET', '/stripe/return', [], ['pid' => $paidPaymentId, 'session_id' => 'sess_test', 'k' => 'bad']);
    $ok('návrat zo Stripe: zlý podpis 404', 404 === $st);

    $wr = new WP_REST_Request('POST', '/rzv/v1/stripe/webhook');
    $wr->set_header('stripe-signature', 't=1,v1=' . str_repeat('0', 20));
    $wr->set_body(wp_json_encode(['type' => 'checkout.session.completed']));
    $wres = rest_do_request($wr);
    $snap['stripe_webhook.badsig'] = ['status' => $wres->get_status(), 'data' => $wres->get_data()];
    $ok('Stripe webhook: zlý podpis 400', 400 === $wres->get_status() && 'rzv_sig' === ($wres->get_data()['code'] ?? null));
} finally {
    Settings::save($orig);
    $clean();
}

/* ========== Normalizovaný snímok ========== */

$id_keys   = ['id', 'booking_id', 'voucher_id', 'payment_id', 'customer_id', 'type_id', 'blocked_id', 'reference', 'vs', 'rev'];
$mask_keys = ['qr']; // nečitateľný kódovaný obsah (PAY by square) – mení sa s každým ID, nedá sa rozumne normalizovať po častiach.
$normalize = function ($v) use (&$normalize, $id_keys, $mask_keys) {
    if (! is_array($v)) {
        return $v;
    }
    $out = [];
    foreach ($v as $k => $vv) {
        if (is_string($k) && in_array($k, $id_keys, true) && (is_int($vv) || is_float($vv) || (is_string($vv) && '' !== $vv && ctype_digit($vv)))) {
            $out[$k] = '#id';
        } elseif (is_string($k) && in_array($k, $mask_keys, true) && is_string($vv) && '' !== $vv) {
            $out[$k] = '#qr';
        } else {
            $out[$k] = $normalize($vv);
        }
    }
    ksort($out);
    return $out;
};
$normSnap = $normalize($snap);
$json     = (string) json_encode($normSnap, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

// Dátumy a časy (Y-m-d[ H:i[:ss]]) relatívne k testovaciemu dňu.
$today = new DateTimeImmutable('today', Db::tz());
$json  = preg_replace_callback(
    '/\b(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::\d{2})?)?\b/',
    function ($m) use ($today) {
        $dt   = new DateTimeImmutable($m[1] . '-' . $m[2] . '-' . $m[3], $today->getTimezone());
        $days = (int) round(($dt->getTimestamp() - $today->getTimestamp()) / 86400);
        $out  = 'D' . ($days >= 0 ? '+' : '') . $days;
        if (isset($m[4])) {
            $out .= ' ' . $m[4] . ':' . $m[5];
        }
        return $out;
    },
    $json
);
// Presný lokalizovaný popisok dátumu rezervácie A (public_booking) – nahradiť podľa reálne vygenerovaného textu.
$json = str_replace($label_src, 'D+0 09:00', $json);
// ID platby vložené do odkazu na online platbu (.../pay/123?k=...).
$json = preg_replace('#/pay/\d+#', '/pay/#id', $json);
// Tokeny (32 znakov) a kódy poukážok (PREFIX-XXXX-XXXX).
$json = preg_replace('/\b[a-zA-Z0-9]{32}\b/', '#token', $json);
$json = preg_replace('/\b[A-Z0-9]{2,10}-[A-Z0-9]{4}-[A-Z0-9]{4}\b/', '#token', $json);
// Podpisy (20-znakový hex HMAC).
$json = preg_replace('/\b[0-9a-f]{20}\b/', '#sig', $json);
// Timestampy (unix čas v sekundách, orientačne roky 2020-2033).
$json = preg_replace('/\b1[6-9]\d{8}\b/', '#ts', $json);

$snap_path = getenv('RZV_SNAPSHOT') ?: '/dev-scripts/_rest-snapshot.json';
file_put_contents($snap_path, $json . "\n");
echo "  Snímok zapísaný do: $snap_path\n";

echo $fail ? "  CHYBY: $fail\n" : "  Všetko OK\n";
