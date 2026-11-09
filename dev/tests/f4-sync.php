<?php
/**
 * Test F4 – synchronizácia kalendárov: iCalendar, CalDAV (Radicale), Google (simulované API), odber .ics.
 * Spustenie: docker compose up -d radicale && docker compose run --rm cli wp eval-file /dev-scripts/tests/f4-sync.php
 */
use Rezervacie\Booking;
use Rezervacie\Db;
use Rezervacie\Slots;
use Rezervacie\Sync\Caldav;
use Rezervacie\Sync\Ical;
use Rezervacie\Sync\Manager;
use Rezervacie\Sync\Secrets;

$fails = 0;
$ok    = function ($cond, $msg) use (&$fails) {
    $fails += $cond ? 0 : 1;
    echo ($cond ? '  OK   ' : '  FAIL ') . $msg . PHP_EOL;
};
global $wpdb;
$tz      = wp_timezone();
$day     = (new DateTimeImmutable('today', $tz))->modify('+6 days');
$date    = $day->format('Y-m-d');
$ts      = fn(string $hm) => Db::ts("$date $hm:00");
$created = ['bookings' => [], 'calendars' => []];
$person  = ['first_name' => 'Sync', 'last_name' => 'Test', 'email' => 'sync@example.test', 'phone' => '0905123123'];
$dav     = 'http://radicale:5232/test/';
$col     = $dav . 'rzv-' . wp_generate_password(6, false, false) . '/';
$http    = fn(string $m, string $u, string $body = '') => wp_remote_request($u, ['method' => $m, 'body' => $body, 'headers' => ['Content-Type' => 'text/calendar; charset=utf-8']]);
$free    = function (string $hm) use ($date) {
    $s = Slots::make(2, [], 1, 0, true);
    $s->load($date, $date);
    return $s->check(1, "$date $hm:00", true);
};

try {
    /* ---------- iCalendar ---------- */
    echo "iCalendar\n";
    $from = Db::ts('2026-03-01 00:00:00');
    $to   = Db::ts('2026-04-30 00:00:00');
    $ics  = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"
        . "BEGIN:VEVENT\r\nUID:w1\r\nDTSTART;TZID=Europe/Bratislava:20260302T090000\r\nDTEND;TZID=Europe/Bratislava:20260302T100000\r\n"
        . "RRULE:FREQ=WEEKLY;BYDAY=MO,WE;UNTIL=20260408T235959Z\r\nEXDATE;TZID=Europe/Bratislava:20260311T090000\r\nSUMMARY:Tr\xC3\xA9ning\\, sála\r\n"
        . "BEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER:-PT15M\r\nEND:VALARM\r\nEND:VEVENT\r\n"
        . "BEGIN:VEVENT\r\nUID:w1\r\nRECURRENCE-ID;TZID=Europe/Bratislava:20260316T090000\r\nDTSTART;TZID=Europe/Bratislava:20260316T140000\r\nDTEND;TZID=Europe/Bratislava:20260316T150000\r\nSUMMARY:Presunut\xC3\xBD\r\nEND:VEVENT\r\n"
        . "BEGIN:VEVENT\r\nUID:d1\r\nDTSTART;VALUE=DATE:20260320\r\nDTEND;VALUE=DATE:20260322\r\nSUMMARY:Dovolenka\r\nEND:VEVENT\r\n"
        . "BEGIN:VEVENT\r\nUID:f1\r\nDTSTART:20260325T080000Z\r\nDURATION:PT1H30M\r\nTRANSP:TRANSPARENT\r\nSUMMARY:Voľno\r\nEND:VEVENT\r\n"
        . "BEGIN:VEVENT\r\nUID:m1\r\nDTSTART;TZID=Europe/Bratislava:20260105T100000\r\nDTEND;TZID=Europe/Bratislava:20260105T110000\r\nRRULE:FREQ=MONTHLY;BYDAY=1MO;COUNT=4\r\nSUMMARY:Porada\r\nEND:VEVENT\r\n"
        . "END:VCALENDAR\r\n";
    $ev   = Ical::parse($ics, $from, $to);
    $w    = array_values(array_filter($ev, fn($e) => $e['uid'] === 'w1'));
    $days = array_map(fn($e) => wp_date('md-H:i', $e['start'], $tz), $w);
    sort($days);
    $ok($days === ['0302-09:00', '0304-09:00', '0309-09:00', '0316-14:00', '0318-09:00', '0323-09:00', '0325-09:00', '0330-09:00', '0401-09:00', '0406-09:00', '0408-09:00'],
        'týždenné opakovanie Po+St s UNTIL, EXDATE (11. 3.) a presunutým výskytom (16. 3. → 14:00), aj cez zmenu času: ' . count($days));
    $ok($w[0]['summary'] === 'Tréning, sála' && $w[0]['end'] - $w[0]['start'] === 3600, 'text sa odescapuje, dĺžka 1 h');
    $d = array_values(array_filter($ev, fn($e) => $e['uid'] === 'd1'))[0] ?? null;
    $ok($d && $d['all_day'] && $d['start'] === Db::ts('2026-03-20 00:00:00') && $d['end'] === Db::ts('2026-03-22 00:00:00'), 'celodenná udalosť 20.–21. 3.');
    $f = array_values(array_filter($ev, fn($e) => $e['uid'] === 'f1'))[0] ?? null;
    $ok($f && !$f['busy'] && $f['end'] - $f['start'] === 5400, 'DURATION a TRANSP:TRANSPARENT (voľný čas)');
    $m = array_values(array_filter($ev, fn($e) => $e['uid'] === 'm1'));
    $ok(array_map(fn($e) => wp_date('Y-m-d', $e['start'], $tz), $m) === ['2026-03-02', '2026-04-06'], 'mesačne prvý pondelok, COUNT=4 → v okne 2. 3. a 6. 4.');

    $built = Ical::build([['uid' => 'x@y', 'start' => $ts('10:00'), 'end' => $ts('10:45'), 'summary' => 'Čistenie; pleti, ' . str_repeat('dlhý text ', 12), 'description' => "Riadok 1\nRiadok 2", 'booking_id' => 77]]);
    $back  = Ical::parse($built, $ts('00:00'), $ts('23:59'));
    $ok(max(array_map('strlen', explode("\r\n", $built))) <= 75, 'riadky sú zalomené na 75 oktetov');
    $ok(count($back) === 1 && $back[0]['start'] === $ts('10:00') && $back[0]['booking_id'] === 77 && strpos($back[0]['summary'], 'Čistenie; pleti, dlhý') === 0, 'zápis a spätné čítanie udalosti');
    $enc = Secrets::encrypt('tajné heslo €');
    $ok($enc !== 'tajné heslo €' && Secrets::decrypt($enc) === 'tajné heslo €' && Secrets::decrypt('v1:xxxx') === '', 'šifrovanie hesiel tam a späť');

    /* ---------- CalDAV ---------- */
    echo "CalDAV (Radicale)\n";
    $mk = $http('MKCALENDAR', $col);
    $ok(!is_wp_error($mk) && wp_remote_retrieve_response_code($mk) === 201, 'testovací kalendár vytvorený' . (is_wp_error($mk) ? ': ' . $mk->get_error_message() : ''));
    $cfg   = ['url' => 'http://radicale:5232/', 'user' => 'test', 'pass' => Secrets::encrypt('x')];
    $found = (new Caldav(['config' => $cfg]))->discover();
    $ok(in_array($col, array_column($found, 'url'), true), 'vyhľadanie kalendárov z adresy servera: ' . count($found));

    $cid = Manager::save(0, ['name' => 'Test CalDAV', 'provider' => 'caldav', 'worker_id' => 1, 'do_push' => 1, 'do_pull' => 1, 'pull_changes' => 1, 'details' => 1, 'active' => 1, 'config' => ['url' => $col] + $cfg]);
    $created['calendars'][] = $cid;
    $prov = Manager::provider(Manager::get($cid));

    $b = Booking::create($person + ['service_id' => 2, 'worker_id' => 1, 'date' => $date, 'time' => '10:00'], true);
    $ok(!is_wp_error($b), 'rezervácia 10:00 vytvorená' . (is_wp_error($b) ? ': ' . $b->get_error_message() : ''));
    $created['bookings'][] = (int) $b['id'];
    $other = Booking::create($person + ['service_id' => 1, 'worker_id' => 2, 'date' => $date, 'time' => '10:00'], true);
    $created['bookings'][] = (int) $other['id'];
    $ok(Manager::push() === 1, 'do kalendára pracovníka 1 ide len jeho rezervácia');
    $list = $prov->list_events($ts('00:00'), $ts('23:59'));
    $ok(count($list) === 1 && $list[0]['start'] === $ts('10:00') && $list[0]['end'] === $ts('10:45') && $list[0]['booking_id'] === (int) $b['id'] && strpos($list[0]['summary'], 'Sync Test') !== false,
        'udalosť je v kalendári: ' . ($list[0]['summary'] ?? '-'));
    $href = $list[0]['id'];

    // zmena v plugine → kalendár
    Booking::update((int) $b['id'], ['date' => $date, 'time' => '11:00', 'force' => 1]);
    Manager::push();
    $list = $prov->list_events($ts('00:00'), $ts('23:59'));
    $ok(count($list) === 1 && $list[0]['start'] === $ts('11:00') && $list[0]['id'] === $href, 'presun v plugine na 11:00 sa zapísal do tej istej udalosti');

    // cudzia udalosť → blokovaný čas
    $http('PUT', $col . 'zubar.ics', Ical::build([['uid' => 'zubar-1', 'start' => $ts('14:00'), 'end' => $ts('15:00'), 'summary' => 'Zubár']]));
    $ok($free('14:15'), 'pred synchronizáciou je 14:15 voľné');
    $s = Manager::pull(Manager::get($cid));
    $blk = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE calendar_id = %d', Db::t('blocked'), $cid), ARRAY_A);
    $ok($s['blocks'] === 1 && $s['moved'] === 0 && $s['cancelled'] === 0 && count($blk) === 1 && $blk[0]['start_at'] === "$date 14:00:00" && (int) $blk[0]['worker_id'] === 1 && strpos($blk[0]['note'], 'Zubár') !== false,
        'cudzia udalosť je blokovaný čas pracovníka: ' . ($blk[0]['note'] ?? '-'));
    $ok(!$free('14:15') && $free('15:00'), 'blokovaný čas obsadil 14:15, 15:00 je voľné');
    $s = Manager::pull(Manager::get($cid));
    $ok($s === ['blocks' => 0, 'moved' => 0, 'cancelled' => 0], 'opakovaná synchronizácia nič nemení');

    // presun v kalendári → rezervácia
    $http('PUT', 'http://radicale:5232' . $href, Ical::build([array_merge(Manager::event(Booking::get((int) $b['id'])), ['start' => $ts('16:00'), 'end' => $ts('16:45')])]));
    $s  = Manager::pull(Manager::get($cid));
    $nb = Booking::get((int) $b['id']);
    $ok($s['moved'] === 1 && $nb['start_at'] === "$date 16:00:00" && $nb['end_at'] === "$date 16:45:00", 'presun udalosti v kalendári na 16:00 presunul rezerváciu');
    $dirty = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE calendar_id = %d AND dirty = 1', Db::t('calendar_events'), $cid));
    $ok($dirty === 0, 'prevzatá zmena sa nezapisuje späť do zdrojového kalendára');

    // zmazanie cudzej udalosti → blok zmizne
    $http('DELETE', $col . 'zubar.ics');
    Manager::pull(Manager::get($cid));
    $ok((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE calendar_id = %d', Db::t('blocked'), $cid)) === 0 && $free('14:15'), 'po zmazaní cudzej udalosti blok zmizol');

    // zmazanie udalosti rezervácie → storno
    $http('DELETE', 'http://radicale:5232' . $href);
    $s  = Manager::pull(Manager::get($cid));
    $nb = Booking::get((int) $b['id']);
    $ok($s['cancelled'] === 1 && $nb['status'] === 'cancelled', 'zmazanie udalosti v kalendári zrušilo rezerváciu');

    // režim zrkadla: zmazanú udalosť vytvorí znova
    Manager::save($cid, ['pull_changes' => 0]);
    $b2 = Booking::create($person + ['service_id' => 2, 'worker_id' => 1, 'date' => $date, 'time' => '09:00'], true);
    $created['bookings'][] = (int) $b2['id'];
    Manager::push();
    $list = $prov->list_events($ts('00:00'), $ts('23:59'));
    $http('DELETE', 'http://radicale:5232' . $list[0]['id']);
    Manager::pull(Manager::get($cid));
    Manager::push();
    $list = $prov->list_events($ts('00:00'), $ts('23:59'));
    $ok(count($list) === 1 && Booking::get((int) $b2['id'])['status'] === 'confirmed', 'bez prenosu zmien sa zmazaná udalosť obnoví a rezervácia zostáva');

    // storno v plugine → udalosť zmizne
    Booking::set_status((int) $b2['id'], 'cancelled', false);
    Manager::push();
    $ok(count($prov->list_events($ts('00:00'), $ts('23:59'))) === 0, 'storno rezervácie zmazalo udalosť v kalendári');

    // chyba servera nesmie nič zrušiť
    Manager::save($cid, ['pull_changes' => 1, 'config' => ['url' => 'http://radicale:5232/test/neexistuje/'] + $cfg]);
    $msg = Manager::sync(Manager::get($cid));
    $ok(strpos($msg, 'Chyba') === 0 && Manager::get($cid)['last_error'] !== null, 'nedostupný kalendár = chyba v stave pripojenia: ' . mb_substr($msg, 0, 60));

    /* ---------- Google (simulované API) ---------- */
    echo "Google (simulované API)\n";
    $g    = ['events' => [], 'seq' => 0, 'refreshed' => 0];
    $fake = function ($pre, $args, $url) use (&$g) {
        $resp = fn(int $code, $data) => ['headers' => [], 'body' => wp_json_encode($data), 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];
        if (strpos($url, 'oauth2.googleapis.com/token') !== false) {
            $g['refreshed']++;
            return $resp(200, ['access_token' => 'at-' . $g['refreshed'], 'expires_in' => 3600]);
        }
        if (strpos($url, 'googleapis.com/calendar/v3') === false) {
            return $pre;
        }
        if (($args['headers']['Authorization'] ?? '') !== 'Bearer at-' . $g['refreshed']) {
            return $resp(401, ['error' => 'unauthorized']);
        }
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        $id   = preg_match('#/events/([^/]+)$#', $path, $mm) ? rawurldecode($mm[1]) : '';
        $body = isset($args['body']) && is_string($args['body']) ? json_decode($args['body'], true) : null;
        switch ($args['method']) {
            case 'POST':
                $id = 'g' . (++$g['seq']);
                $g['events'][$id] = ['id' => $id] + $body;
                return $resp(200, $g['events'][$id]);
            case 'PATCH':
                if (!isset($g['events'][$id]) || $g['events'][$id]['status'] === 'cancelled') {
                    return $resp(404, []);
                }
                $g['events'][$id] = array_merge($g['events'][$id], $body);
                return $resp(200, $g['events'][$id]);
            case 'DELETE':
                if (!isset($g['events'][$id])) {
                    return $resp(410, []);
                }
                $g['events'][$id]['status'] = 'cancelled';
                return $resp(204, []);
            default:
                return $id ? (isset($g['events'][$id]) ? $resp(200, $g['events'][$id]) : $resp(404, [])) : $resp(200, ['items' => array_values($g['events'])]);
        }
    };
    add_filter('pre_http_request', $fake, 10, 3);
    Manager::save_options(['google_client_id' => 'test-client', 'google_client_secret' => Secrets::encrypt('test-secret')]);
    $gid = Manager::save(0, ['name' => 'Test Google', 'provider' => 'google', 'worker_id' => 0, 'do_push' => 1, 'do_pull' => 1, 'pull_changes' => 1, 'details' => 0, 'active' => 1,
        'config' => ['refresh_token' => Secrets::encrypt('rt'), 'access_token' => '', 'expires' => 0, 'calendar_id' => 'primary']]);
    $created['calendars'][] = $gid;
    Manager::save($cid, ['active' => 0]);

    $b3 = Booking::create($person + ['service_id' => 2, 'worker_id' => 1, 'date' => $date, 'time' => '12:00'], true);
    $created['bookings'][] = (int) $b3['id'];
    Manager::push();
    $e = array_values(array_filter($g['events'], fn($x) => ($x['extendedProperties']['private']['rzvBooking'] ?? '') === (string) $b3['id']))[0] ?? null;
    $ok($e && $e['start']['dateTime'] === gmdate('Y-m-d\TH:i:s\Z', $ts('12:00')) && strpos($e['summary'], 'Sync') === false && $g['refreshed'] === 1,
        'rezervácia zapísaná do Google bez mena zákazníka, token obnovený raz: ' . ($e['summary'] ?? '-'));
    $ok(Secrets::decrypt(Manager::get($gid)['config']['access_token']) === 'at-1', 'obnovený token je uložený zašifrovaný');

    $g['events'][$e['id']]['start'] = ['dateTime' => wp_date('c', $ts('13:30'), $tz)];
    $g['events'][$e['id']]['end']   = ['dateTime' => wp_date('c', $ts('14:15'), $tz)];
    $g['events']['x1']              = ['id' => 'x1', 'status' => 'confirmed', 'summary' => 'Dovolenka', 'start' => ['date' => $date], 'end' => ['date' => $day->modify('+1 day')->format('Y-m-d')]];
    $g['events']['x2']              = ['id' => 'x2', 'status' => 'confirmed', 'summary' => 'Voľné', 'transparency' => 'transparent', 'start' => ['dateTime' => wp_date('c', $ts('08:00'), $tz)], 'end' => ['dateTime' => wp_date('c', $ts('09:00'), $tz)]];
    $s   = Manager::pull(Manager::get($gid));
    $blk = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE calendar_id = %d', Db::t('blocked'), $gid), ARRAY_A);
    $ok($s['moved'] === 1 && Booking::get((int) $b3['id'])['start_at'] === "$date 13:30:00", 'presun v Google presunul rezerváciu na 13:30');
    $ok(count($blk) === 1 && $blk[0]['worker_id'] === null && $blk[0]['start_at'] === "$date 00:00:00" && $blk[0]['end_at'] === $day->modify('+1 day')->format('Y-m-d') . ' 00:00:00',
        'celodenná udalosť blokuje celú prevádzku, „voľná“ udalosť nie');
    $g['events'][$e['id']]['status'] = 'cancelled';
    $s = Manager::pull(Manager::get($gid));
    $ok($s['cancelled'] === 1 && Booking::get((int) $b3['id'])['status'] === 'cancelled', 'zmazanie v Google zrušilo rezerváciu');
    remove_filter('pre_http_request', $fake, 10);

    /* ---------- odber .ics ---------- */
    echo "Odber .ics\n";
    $b4 = Booking::create($person + ['service_id' => 2, 'worker_id' => 1, 'date' => $date, 'time' => '17:00', 'force' => 1], true); // force: deň ešte blokuje celodenná udalosť z Google
    $created['bookings'][] = (int) $b4['id'];
    $url  = str_replace(home_url('/'), 'http://wordpress/', Manager::feed_url(1));
    $res  = wp_remote_get($url, ['headers' => ['Host' => wp_parse_url(home_url(), PHP_URL_HOST) . ':8080']]);
    $body = is_wp_error($res) ? $res->get_error_message() : wp_remote_retrieve_body($res);
    $feed = Ical::parse($body, $ts('00:00'), $ts('23:59'));
    $ok(strpos((string) wp_remote_retrieve_header($res, 'content-type'), 'text/calendar') === 0 && in_array((int) $b4['id'], array_column($feed, 'booking_id'), true) && !in_array((int) $other['id'], array_column($feed, 'booking_id'), true),
        'odber pracovníka 1 obsahuje jeho rezerváciu a neobsahuje cudziu: ' . count($feed));
    $bad = wp_remote_get(preg_replace('/[a-f0-9]{32}$/', str_repeat('0', 32), $url), ['headers' => ['Host' => wp_parse_url(home_url(), PHP_URL_HOST) . ':8080']]);
    $ok(wp_remote_retrieve_response_code($bad) === 404, 'nesprávny token = 404');
    $iid = Manager::save(0, ['name' => 'Vlastný odber', 'provider' => 'ics', 'worker_id' => 1, 'do_pull' => 1, 'active' => 1, 'config' => ['url' => $url]]);
    $created['calendars'][] = $iid;
    add_filter('http_request_args', $hostfix = function ($a, $u) { if (strpos($u, 'http://wordpress/') === 0) { $a['headers']['Host'] = wp_parse_url(home_url(), PHP_URL_HOST) . ':8080'; } return $a; }, 10, 2);
    $s = Manager::pull(Manager::get($iid));
    remove_filter('http_request_args', $hostfix, 10);
    $ok($s['blocks'] === 0, 'vlastné rezervácie z odberu sa nikdy nestanú blokovaným časom');
} catch (Throwable $e) {
    $fails++;
    echo '  FAIL výnimka: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . PHP_EOL;
} finally {
    foreach ($created['calendars'] as $id) {
        Manager::remove($id);
    }
    foreach ($created['bookings'] as $id) {
        $wpdb->delete(Db::t('bookings'), ['id' => $id]);
        $wpdb->delete(Db::t('calendar_events'), ['booking_id' => $id]);
    }
    $wpdb->delete(Db::t('customers'), ['email' => 'sync@example.test']);
    $http('DELETE', $col);
    Manager::save_options(['google_client_id' => '', 'google_client_secret' => '']);
}
echo $fails ? "ZLYHALO: $fails\n" : "Všetko OK\n";
