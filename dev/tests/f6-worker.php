<?php
/**
 * Test F6 – prístup pracovníka: vidí a mení len svoj kalendár, platby a nastavenia nie.
 * Spustenie: docker compose run --rm cli wp eval-file /dev-scripts/tests/f6-worker.php
 * Potrebuje aspoň dvoch aktívnych pracovníkov a službu, ktorú robí prvý z nich.
 */
use Rezervacie\Access;
use Rezervacie\Booking;
use Rezervacie\Db;
use Rezervacie\Install;

global $wpdb;
$fail = 0;
$ok   = function (string $name, bool $cond) use (&$fail) {
    echo ($cond ? '  OK   ' : '  FAIL ') . $name . "\n";
    if (! $cond) {
        $fail++;
    }
};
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

Install::add_caps();
$rows = $wpdb->get_results($wpdb->prepare('SELECT sw.service_id, sw.worker_id FROM %i sw JOIN %i w ON w.id = sw.worker_id JOIN %i s ON s.id = sw.service_id WHERE w.active = 1 AND s.active = 1 AND s.kind <> %s ORDER BY sw.worker_id DESC', Db::t('service_worker'), Db::t('workers'), Db::t('services'), 'rental'), ARRAY_A);
$a    = (int) ($rows[0]['worker_id'] ?? 0);
$svc  = (int) ($rows[0]['service_id'] ?? 0);
$b    = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE active = 1 AND id <> %d ORDER BY id LIMIT 1', Db::t('workers'), $a));
if (! $a || ! $b || ! $svc) {
    echo "  SKIP chýbajú dvaja pracovníci a služba\n";
    return;
}
$svc_b = (int) $wpdb->get_var($wpdb->prepare('SELECT service_id FROM %i WHERE worker_id = %d LIMIT 1', Db::t('service_worker'), $b));

// Rezervácia a blokácia kolegu B (vytvorí správca).
wp_set_current_user(1);
Access::flush();
$date  = gmdate('Y-m-d', strtotime('+70 days'));
$cust  = ['first_name' => 'Test', 'last_name' => 'Pracovník', 'email' => 'f6-worker@example.test', 'phone' => '+421900000006', 'force' => 1, 'status' => 'confirmed'];
$bk_b  = Booking::create($cust + ['service_id' => $svc_b ?: $svc, 'worker_id' => $b, 'date' => $date, 'time' => '10:00'], true);
$ok('príprava: rezervácia kolegu', ! is_wp_error($bk_b) && (int) $bk_b['worker_id'] === $b);
$wpdb->insert(Db::t('blocked'), ['worker_id' => $b, 'start_at' => $date . ' 15:00:00', 'end_at' => $date . ' 16:00:00', 'note' => 'f6 kolega']);
$bl_b = (int) $wpdb->insert_id;

// Používateľ s rolou pracovníka, zatiaľ bez prepojenia.
$uid = wp_insert_user(['user_login' => 'f6_pracovnik', 'user_pass' => wp_generate_password(20), 'user_email' => 'f6-pracovnik@example.test', 'role' => 'rzv_worker']);
wp_set_current_user($uid);
Access::flush();
$ok('bez prepojenia: žiadny prístup', Access::worker_id() === -1);
[$st] = $call('GET', '/admin/calendar', [], ['from' => $date, 'to' => $date]);
$ok('bez prepojenia: kalendár 403', 403 === $st || 401 === $st);

// Prepojenie s pracovníkom A.
$wpdb->update(Db::t('workers'), ['user_id' => $uid], ['id' => $a]);
Access::flush();
$ok('prepojený: worker_id = A', Access::worker_id() === $a);

[$st, $d] = $call('GET', '/admin/calendar', [], ['from' => $date, 'to' => $date, 'worker' => $b]);
$ok('kalendár 200', 200 === $st);
$ok('kalendár: žiadna rezervácia kolegu', 200 === $st && ! array_filter($d['bookings'], fn($x) => $x['worker_id'] !== $a));
$ok('kalendár: žiadne voľno kolegu', 200 === $st && ! array_filter($d['blocked'], fn($x) => $x['worker_id'] && $x['worker_id'] !== $a));

[$st] = $call('GET', '/admin/bookings/' . $bk_b['id']);
$ok('detail rezervácie kolegu 403', 403 === $st);
[$st] = $call('POST', '/admin/bookings/' . $bk_b['id'], ['note' => 'nesmie']);
$ok('úprava rezervácie kolegu 403', 403 === $st);
[$st] = $call('GET', '/admin/times', [], ['service' => $svc, 'worker' => $b, 'date' => $date, 'exclude' => $bk_b['id']]);
$ok('voľné časy s cudzou rezerváciou 403', 403 === $st);

[$st, $mine] = $call('POST', '/admin/bookings', $cust + ['service_id' => $svc, 'worker_id' => $b, 'date' => $date, 'time' => '12:00']);
$ok('nová rezervácia sa zapíše k sebe', 200 === $st && (int) ($mine['worker_id'] ?? 0) === $a);
if (200 === $st) {
    [$st] = $call('GET', '/admin/bookings/' . $mine['id']);
    $ok('detail vlastnej rezervácie 200', 200 === $st);
    [$st, $upd] = $call('POST', '/admin/bookings/' . $mine['id'], ['worker_id' => $b, 'note' => 'vlastná', 'force' => 1]);
    $ok('úprava vlastnej: ostane u seba', 200 === $st && (int) ($upd['worker_id'] ?? 0) === $a);
    [$st] = $call('POST', '/admin/payments', ['booking_id' => $mine['id'], 'amount' => 1, 'method' => 'cash']);
    $ok('zápis platby 403', 403 === $st);
}
if ($svc_b && ! in_array($svc_b, array_map(fn($r) => (int) $r['service_id'], array_filter($rows, fn($r) => (int) $r['worker_id'] === $a)), true)) {
    [$st] = $call('POST', '/admin/bookings', $cust + ['service_id' => $svc_b, 'date' => $date, 'time' => '13:00']);
    $ok('služba, ktorú nerobí: 400', 400 === $st);
}

[$st, $bl] = $call('POST', '/admin/blocked', ['worker_id' => 0, 'start' => $date . ' 08:00', 'end' => $date . ' 09:00', 'note' => 'f6 moje']);
$own_bl = (int) ($bl['id'] ?? 0);
$ok('blokácia sa zapíše k sebe, nie na prevádzku', 200 === $st && (int) $wpdb->get_var($wpdb->prepare('SELECT worker_id FROM %i WHERE id = %d', Db::t('blocked'), $own_bl)) === $a);
[$st] = $call('DELETE', '/admin/blocked/' . $bl_b);
$ok('zrušenie voľna kolegu 403', 403 === $st);
[$st] = $call('DELETE', '/admin/blocked/' . $own_bl);
$ok('zrušenie vlastného voľna 200', 200 === $st);

[$st] = $call('GET', '/admin/tree');
$ok('strom služieb 403', 403 === $st);

// Neaktívny pracovník stratí prístup.
$wpdb->update(Db::t('workers'), ['active' => 0], ['id' => $a]);
Access::flush();
$ok('neaktívny pracovník: žiadny prístup', Access::worker_id() === -1);
$wpdb->update(Db::t('workers'), ['active' => 1], ['id' => $a]);

// Upratanie.
wp_set_current_user(1);
Access::flush();
$wpdb->update(Db::t('workers'), ['user_id' => null], ['id' => $a]);
$wpdb->delete(Db::t('blocked'), ['id' => $bl_b]);
foreach ([$bk_b['id'] ?? 0, $mine['id'] ?? 0] as $id) {
    if ($id) {
        $wpdb->delete(Db::t('bookings'), ['id' => (int) $id]);
        $wpdb->delete(Db::t('payments'), ['booking_id' => (int) $id]);
    }
}
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user($uid);
echo $fail ? "  CHYBY: $fail\n" : "  Všetko OK\n";
