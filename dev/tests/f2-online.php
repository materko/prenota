<?php
/**
 * Test F2 – online platby (bez skutočného Stripe): stav "čaká na platbu", expirácia, uvoľnenie termínu.
 * Spustenie: docker compose run --rm cli wp eval-file /dev-scripts/tests/f2-online.php
 */
use Rezervacie\Booking;
use Rezervacie\Db;
use Rezervacie\Payments;
use Rezervacie\Settings;
use Rezervacie\Slots;

$ok = function ($cond, $msg) {
    echo ($cond ? '  OK   ' : '  FAIL ') . $msg . PHP_EOL;
};
global $wpdb;
// Pondelok o dva týždne: termín je vždy v budúcnosti a v rozsahu „dni dopredu“.
$day = fn(int $plus = 0) => (new DateTimeImmutable('monday next week', Db::tz()))->modify('+' . (7 + $plus) . ' day')->format('Y-m-d');
// Zmaže rezervácie, platby a zákazníka testu (test sa dá spustiť znova).
$clean = function (string $email) use ($wpdb) {
    $cid = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE email = %s', Db::t('customers'), $email));
    if (! $cid) {
        return;
    }
    $ids = array_map('intval', $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE customer_id = %d', Db::t('bookings'), $cid)));
    foreach ($ids as $id) {
        $wpdb->delete(Db::t('payments'), ['booking_id' => $id]);
        $wpdb->delete(Db::t('voucher_uses'), ['booking_id' => $id]);
        $wpdb->delete(Db::t('bookings'), ['id' => $id]);
    }
    $wpdb->delete(Db::t('customers'), ['id' => $cid]);
};
// E-maily sa nezachytávajú cez Mailpit, ale filtrom (test nepotrebuje poštový server).
$mails = [];
add_filter('pre_wp_mail', function ($r, $a) use (&$mails) {
    $mails[] = $a;
    return true;
}, 10, 2);
$to_customer = function () use (&$mails) {
    return count(array_filter($mails, fn($m) => in_array('online@example.test', (array) $m['to'], true)));
};
$d = $day();
$clean('online@example.test');

$orig = Settings::all();
Settings::set('online_enabled', 1);
Settings::set('stripe_secret', 'sk_test_neplatny_kluc_na_test');
Settings::set('payment_mode', 'deposit');
$wpdb->update(Db::t('services'), ['deposit' => 10], ['id' => 2]);

try {
    $person = ['first_name' => 'Online', 'last_name' => 'Platba', 'email' => 'online@example.test', 'phone' => '0905333444'];
    $b = Booking::create($person + ['service_id' => 2, 'worker_id' => 1, 'date' => $d, 'time' => '09:00']);
    $ok(!is_wp_error($b) && $b['status'] === 'awaiting_payment' && (float) $b['pay_online'] === 10.0 && $b['expires_at'],
        'rezervácia so zálohou: ' . ($b['status'] ?? '?') . ', online ' . ($b['pay_online'] ?? '?') . ', do ' . ($b['expires_at'] ?? '?'));

    // termín je počas čakania na platbu obsadený
    $s = Slots::make(2, [], 1);
    $s->load($d, $d);
    $ok(!isset($s->day($d)['09:00']), 'termín 09:00 počas čakania na platbu obsadený');

    // žiadny e-mail zákazníkovi pred zaplatením
    $ok(0 === $to_customer(), 'pred zaplatením zákazník nedostal e-mail');

    // Stripe s neplatným kľúčom → chyba, nie pád
    $ins = Payments::for_booking_due($b);
    $url = \Rezervacie\Stripe::checkout(Payments::get((int) $ins['payment_id']));
    $ok(is_wp_error($url), 'Stripe s neplatným kľúčom vráti chybu: ' . (is_wp_error($url) ? $url->get_error_message() : $url));

    // expirácia → uvoľnenie
    $wpdb->update(Db::t('bookings'), ['expires_at' => Db::fmt(time() - 60)], ['id' => (int) $b['id']]);
    Payments::cron();
    $b2 = Booking::get((int) $b['id']);
    $ok($b2['status'] === 'cancelled', 'po expirácii: ' . $b2['status']);
    $s = Slots::make(2, [], 1);
    $s->load($d, $d);
    $ok(isset($s->day($d)['09:00']), 'termín 09:00 je opäť voľný');

    // zaplatenie (simulácia webhooku) → potvrdenie + e-maily
    $b = Booking::create($person + ['service_id' => 2, 'worker_id' => 1, 'date' => $d, 'time' => '10:00']);
    $ins = Payments::for_booking_due($b);
    Payments::mark_paid((int) $ins['payment_id'], 'stripe', 'pi_test_123');
    Payments::mark_paid((int) $ins['payment_id'], 'stripe', 'pi_test_123'); // duplicitný webhook
    $b = Booking::get((int) $b['id']);
    $ok($b['status'] === 'confirmed' && (float) $b['paid'] === 10.0 && !$b['expires_at'], "po zaplatení: {$b['status']}, zaplatené {$b['paid']}, zostáva " . \Rezervacie\Pricing::due($b));
    $ok(1 === $to_customer(), 'po zaplatení presne 1 e-mail zákazníkovi (' . $to_customer() . '; všetky: ' . implode(', ', array_map(fn($m) => implode('/', (array) $m['to']) . ' ' . $m['subject'], $mails)) . ')');
} finally {
    Settings::save($orig);
    $wpdb->update(Db::t('services'), ['deposit' => 0], ['id' => 2]);
    $clean('online@example.test');
}
