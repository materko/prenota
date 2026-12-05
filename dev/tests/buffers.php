<?php
/**
 * Test prestávok – služba s prípravou pred aj upratovaním po súčasne.
 * Spustenie: docker compose run --rm cli wp eval-file /dev-scripts/tests/buffers.php
 */
use Rezervacie\Booking;
use Rezervacie\Db;
use Rezervacie\Slots;

global $wpdb;
$ok   = fn($cond, $msg) => print(($cond ? '  OK   ' : '  FAIL ') . $msg . PHP_EOL);
$date = (new DateTimeImmutable('today', wp_timezone()))->modify('+12 days')->format('Y-m-d');
$orig = Db::row('services', 2);
$free = function () use ($date) {
    $s = Slots::make(2, [], 1, 0, true);
    $s->load($date, $date);
    return fn(string $hm) => $s->check(1, "$date $hm:00", true);
};
$id = 0;
try {
    $wpdb->update(Db::t('services'), ['buffer_before' => 15, 'buffer_after' => 30], ['id' => 2]);
    $b  = Booking::create(['first_name' => 'Buf', 'last_name' => 'Test', 'email' => 'buf@example.test', 'phone' => '0905000111', 'service_id' => 2, 'worker_id' => 1, 'date' => $date, 'time' => '10:00', 'force' => 1], true);
    $id = (int) $b['id'];
    $f  = $free();
    // Rezervácia 10:00–10:45 zaberá 09:45–11:15; ďalšia (45 min, 15 pred, 30 po) sa nesmie prekryť.
    $ok($f('08:30') && !$f('08:45'), 'pred: posledný možný začiatok 08:30 (koniec 09:15 + 30 upratanie = 09:45)');
    $ok(!$f('11:15') && $f('11:30'), 'po: prvý možný začiatok 11:30 (11:15 + 15 príprava)');
    $wpdb->update(Db::t('services'), ['buffer_before' => 0, 'buffer_after' => 30], ['id' => 2]);
    $f = $free();
    $ok($f('08:45') && !$f('09:00') && !$f('11:00') && $f('11:15'), 'len upratanie 30: 08:45 a 11:15 voľné');
    $wpdb->update(Db::t('services'), ['buffer_before' => 15, 'buffer_after' => 0], ['id' => 2]);
    $f = $free();
    $ok($f('09:00') && !$f('09:15') && !$f('10:45') && $f('11:00'), 'len príprava 15: 09:00 a 11:00 voľné');
} finally {
    $wpdb->update(Db::t('services'), ['buffer_before' => $orig['buffer_before'], 'buffer_after' => $orig['buffer_after']], ['id' => 2]);
    if ($id) {
        $wpdb->delete(Db::t('bookings'), ['id' => $id]);
    }
    $wpdb->delete(Db::t('customers'), ['email' => 'buf@example.test']);
}
