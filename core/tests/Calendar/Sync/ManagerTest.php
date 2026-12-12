<?php

/**
 * - Test synchronizácie kalendárov: nastavenia, pripojenia, frontu udalostí, odber .ics a chybové stavy.
 * - Testy push()/pull() nad skutočným poskytovateľom (Caldav) sa spustia až keď core/src/Calendar/Sync/Caldav.php
 *   existuje (prevádza ho iný agent) – do tej doby ostávajú markTestIncomplete.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Calendar\Sync;

use Prenota\Core\Api\Response;
use Prenota\Core\Calendar\Sync\Manager;
use Prenota\Core\Http\HttpResponse;
use Prenota\Core\Storage\Repository\CalendarRepository;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class ManagerTest extends DomainTestCase
{
    public function testProviders(): void
    {
        $m = (new TestKernel())->kernel->get(Manager::class);
        self::assertSame(['google', 'caldav', 'ics'], array_keys($m->providers()));
        self::assertSame('ICS subscription feed (read-only)', $m->providers()['ics']);
    }

    public function testOptionsGeneratesFeedSecretOnceAndSavesOptions(): void
    {
        $m   = (new TestKernel())->kernel->get(Manager::class);
        $opt = $m->options();
        self::assertSame('', $opt['google_client_id']);
        self::assertSame(40, strlen($opt['feed_secret']));
        self::assertSame($opt['feed_secret'], $m->options()['feed_secret'], 'tajomstvo sa vygeneruje len raz a uloží');

        $m->saveOptions(['google_client_id' => 'abc123']);
        $after = $m->options();
        self::assertSame('abc123', $after['google_client_id']);
        self::assertSame($opt['feed_secret'], $after['feed_secret'], 'saveOptions nezmení už uložené tajomstvo odberu');
    }

    public function testFeedUrlContainsTokenAndIsStable(): void
    {
        $m     = (new TestKernel())->kernel->get(Manager::class);
        $token = $m->feedToken(3);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $token);
        self::assertSame($token, $m->feedToken(3), 'rovnaký pracovník dá rovnaký token');
        self::assertNotSame($token, $m->feedToken(4), 'iný pracovník má iný token');
        self::assertSame('https://firma.example/?rzv_ical=3-' . $token, $m->feedUrl(3));
    }

    public function testFeedRejectsInvalidToken(): void
    {
        $m = (new TestKernel())->kernel->get(Manager::class);
        self::assertNull($m->feed(0, 'nieje-to-platny-token'));
    }

    public function testFeedPageReturns404ForInvalidShape(): void
    {
        $m   = (new TestKernel())->kernel->get(Manager::class);
        $res = $m->feedPage('nieje-to-platny-tvar');
        self::assertTrue($res->isPage());
        self::assertSame(404, $res->status());
        self::assertSame('', $res->body());
    }

    public function testFeedPageReturns404ForValidShapeButWrongToken(): void
    {
        $m   = (new TestKernel())->kernel->get(Manager::class);
        $res = $m->feedPage('3-' . str_repeat('a', 32));
        self::assertSame(404, $res->status());
        self::assertSame('', $res->body());
    }

    /**
     * @dataProvider databases
     */
    public function testFeedPageReturnsIcsForValidTokenWithOrWithoutExtension(string $driver): void
    {
        $t  = $this->kernel($driver, ['business_name' => 'Salón Jana']);
        $db = $t->kernel->db();

        $worker = Fixtures::insert($db, 'workers', ['name' => 'Peter']);
        Fixtures::insert(
            $db,
            'bookings',
            [
                'worker_id' => $worker,
                'status'    => 'confirmed',
                'start_at'  => '2027-03-15 10:00:00',
                'end_at'    => '2027-03-15 11:00:00',
            ]
        );

        $m     = $t->kernel->get(Manager::class);
        $token = $m->feedToken($worker);

        $res = $m->feedPage($worker . '-' . $token);
        self::assertInstanceOf(Response::class, $res);
        self::assertSame(200, $res->status());
        self::assertSame('text/calendar; charset=utf-8', $res->headers()['Content-Type']);
        self::assertSame('inline; filename="rezervacie.ics"', $res->headers()['Content-Disposition']);
        self::assertStringContainsString('BEGIN:VCALENDAR', $res->body());

        $resIcs = $m->feedPage($worker . '-' . $token . '.ics');
        self::assertSame($res->body(), $resIcs->body());
    }

    /**
     * @dataProvider databases
     */
    public function testFeedReturnsIcsForValidToken(string $driver): void
    {
        $t  = $this->kernel($driver, ['business_name' => 'Salón Jana']);
        $db = $t->kernel->db();

        $worker  = Fixtures::insert($db, 'workers', ['name' => 'Peter']);
        $booking = Fixtures::insert(
            $db,
            'bookings',
            [
                'worker_id' => $worker,
                'status'    => 'confirmed',
                'start_at'  => '2027-03-15 10:00:00',
                'end_at'    => '2027-03-15 11:00:00',
            ]
        );

        $m     = $t->kernel->get(Manager::class);
        $token = $m->feedToken($worker);
        $ics   = $m->feed($worker, $token);

        self::assertNotNull($ics);
        self::assertStringContainsString('BEGIN:VCALENDAR', $ics);
        self::assertStringContainsString('X-WR-CALNAME:Salón Jana – Peter – bookings', $ics);
        self::assertStringContainsString('X-REZERVACIE-BOOKING:' . $booking, $ics);

        // Nesprávny token pre toho istého pracovníka nevráti nič.
        self::assertNull($m->feed($worker, 'spatny-token'));
    }

    public function testEventIncludesCustomerDetailsByDefaultAndOmitsWhenCalendarHidesThem(): void
    {
        $m = (new TestKernel())->kernel->get(Manager::class);
        $b = [
            'id'            => 7,
            'service_name'  => 'Strihanie',
            'customer_name' => 'Jana Nová',
            'phone'         => '0900123456',
            'email'         => 'jana@example.com',
            'addons_list'   => [['name' => 'Umytie']],
            'note'          => 'Poznámka',
            'worker_name'   => 'Peter',
            'status_label'  => 'Potvrdené',
            'status'        => 'pending',
            'start_at'      => '2027-03-15 10:00:00',
            'end_at'        => '2027-03-15 11:00:00',
        ];

        $full = $m->event($b);
        self::assertSame('Strihanie – Jana Nová', $full['summary']);
        self::assertStringContainsString('Customer: Jana Nová', $full['description']);
        self::assertStringContainsString('Staff member: Peter', $full['description']);
        self::assertTrue($full['tentative']);
        self::assertSame(7, $full['booking_id']);
        self::assertStringStartsWith('rzv-7-', $full['uid']);

        $hidden = $m->event($b, ['details' => 0]);
        self::assertSame('Strihanie', $hidden['summary']);
        self::assertStringNotContainsString('Customer:', $hidden['description']);
        self::assertStringContainsString('Staff member: Peter', $hidden['description']);
    }

    public function testProviderThrowsForUnknownType(): void
    {
        $m = (new TestKernel())->kernel->get(Manager::class);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unknown calendar type.');
        $m->provider(['provider' => 'dropbox']);
    }

    /**
     * @dataProvider databases
     */
    public function testQueueCreatesEventOnlyForMatchingCalendarsAndSchedulesPush(string $driver): void
    {
        $t      = $this->kernel($driver);
        $db     = $t->kernel->db();
        $worker = Fixtures::insert($db, 'workers', ['name' => 'Jana']);
        $other  = Fixtures::insert($db, 'workers', ['name' => 'Peter']);
        $booking = Fixtures::insert($db, 'bookings', ['worker_id' => $worker, 'status' => 'confirmed']);

        $calAll      = Fixtures::insert($db, 'calendars', ['provider' => 'google']);
        $calWorker   = Fixtures::insert($db, 'calendars', ['provider' => 'caldav', 'worker_id' => $worker]);
        $calOther    = Fixtures::insert($db, 'calendars', ['provider' => 'caldav', 'worker_id' => $other]);
        $calReadOnly = Fixtures::insert($db, 'calendars', ['provider' => 'ics']);
        $calInactive = Fixtures::insert($db, 'calendars', ['provider' => 'google', 'active' => 0]);

        $m = $t->kernel->get(Manager::class);
        self::assertSame([], $t->scheduler->queued);
        $m->queue($booking);

        $repo = $t->kernel->repo(CalendarRepository::class);
        self::assertCount(1, $repo->eventsByCalendar($calAll));
        self::assertCount(1, $repo->eventsByCalendar($calWorker));
        self::assertCount(0, $repo->eventsByCalendar($calOther), 'iný pracovník sa nezaradí');
        self::assertCount(0, $repo->eventsByCalendar($calReadOnly), 'ics sa nepushuje');
        self::assertCount(0, $repo->eventsByCalendar($calInactive), 'vypnuté pripojenie sa nezaradí');
        self::assertArrayHasKey('rezervacie_sync_push', $t->scheduler->queued);
    }

    /**
     * @dataProvider databases
     */
    public function testOnBookingDelegatesToQueue(string $driver): void
    {
        $t       = $this->kernel($driver);
        $db      = $t->kernel->db();
        $booking = Fixtures::insert($db, 'bookings', ['status' => 'confirmed']);
        $cal     = Fixtures::insert($db, 'calendars', ['provider' => 'google']);

        $m = $t->kernel->get(Manager::class);
        $m->onBooking(['id' => $booking]);
        self::assertCount(1, $t->kernel->repo(CalendarRepository::class)->eventsByCalendar($cal));

        // Hodnota, ktorá nie je riadkom rezervácie s ID, sa ticho ignoruje.
        $m->onBooking(['no' => 'id']);
        $m->onBooking('nieco ine');
        self::assertCount(1, $t->kernel->repo(CalendarRepository::class)->eventsByCalendar($cal));
    }

    /**
     * @dataProvider databases
     */
    public function testSaveGetCalendarsAndRemove(string $driver): void
    {
        $t = $this->kernel($driver);
        $m = $t->kernel->get(Manager::class);

        $id = $m->save(
            0,
            [
                'name'         => 'Práca',
                'provider'     => 'caldav',
                'worker_id'    => 0,
                'do_push'      => true,
                'do_pull'      => true,
                'pull_changes' => false,
                'details'      => true,
                'active'       => true,
                'config'       => ['url' => 'https://example.sk/dav/'],
            ]
        );
        self::assertGreaterThan(0, $id);

        $cal = $m->get($id);
        self::assertNotNull($cal);
        self::assertSame('Práca', $cal['name']);
        self::assertSame(['url' => 'https://example.sk/dav/'], $cal['config']);
        self::assertNull($cal['worker_id']);
        self::assertSame(1, $cal['do_push']);
        self::assertSame(0, $cal['pull_changes']);

        self::assertCount(1, $m->calendars());
        self::assertCount(1, $m->calendars(true));

        $m->save($id, ['active' => false]);
        self::assertCount(0, $m->calendars(true));
        self::assertCount(1, $m->calendars());

        $m->saveConfig($id, ['url' => 'https://example.sk/dav2/']);
        $reconfigured = $m->get($id);
        self::assertNotNull($reconfigured);
        self::assertSame(['url' => 'https://example.sk/dav2/'], $reconfigured['config']);

        $db = $t->kernel->db();
        Fixtures::insert($db, 'blocked', ['calendar_id' => $id]);
        $booking = Fixtures::insert($db, 'bookings');
        $t->kernel->repo(CalendarRepository::class)->queueEvent($id, $booking);

        $m->remove($id);
        self::assertNull($m->get($id));
        $repo = $t->kernel->repo(CalendarRepository::class);
        self::assertCount(0, $repo->blockedByCalendar($id));
        self::assertCount(0, $repo->eventsByCalendar($id));
    }

    /**
     * @dataProvider databases
     */
    public function testSyncReturnsWriteOnlyMessageWithoutPulling(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        $id = Fixtures::insert(
            $db,
            'calendars',
            ['provider' => 'google', 'do_pull' => 0, 'do_push' => 1, 'pull_changes' => 0]
        );

        $m   = $t->kernel->get(Manager::class);
        $cal = $m->get($id);
        self::assertNotNull($cal);
        self::assertSame('This calendar is write-only – nothing to pull.', $m->sync($cal));
        $after = $m->get($id);
        self::assertNotNull($after);
        self::assertNotNull($after['last_sync']);
    }

    /**
     * @dataProvider databases
     */
    public function testPushRecordsErrorWhenProviderUnknown(string $driver): void
    {
        $t       = $this->kernel($driver);
        $db      = $t->kernel->db();
        $cal     = Fixtures::insert($db, 'calendars', ['provider' => 'unknown-type']);
        $booking = Fixtures::insert($db, 'bookings', ['status' => 'confirmed']);
        $repo    = $t->kernel->repo(CalendarRepository::class);
        $repo->queueEvent($cal, $booking);

        $m = $t->kernel->get(Manager::class);
        self::assertSame(0, $m->push());

        $events = $repo->eventsByCalendar($cal);
        self::assertSame(1, (int) $events[0]['attempts']);
        self::assertSame(1, (int) $events[0]['dirty']);
        $saved = $m->get($cal);
        self::assertNotNull($saved);
        self::assertStringContainsString('Unknown calendar type.', (string) $saved['last_error']);
    }

    /**
     * @dataProvider databases
     */
    public function testPushDeletesOrphanEventWhenCalendarMissing(string $driver): void
    {
        $t       = $this->kernel($driver);
        $db      = $t->kernel->db();
        $booking = Fixtures::insert($db, 'bookings');
        $repo    = $t->kernel->repo(CalendarRepository::class);
        $repo->queueEvent(999, $booking);

        $m = $t->kernel->get(Manager::class);
        self::assertSame(0, $m->push());
        self::assertCount(0, $repo->eventsByCalendar(999));
    }

    /**
     * @dataProvider databases
     */
    public function testRunRespectsLockAndReleasesIt(string $driver): void
    {
        $t = $this->kernel($driver);
        $m = $t->kernel->get(Manager::class);

        // Zámok zvonka – run() sa ihneď vráti bez toho, aby čokoľvek robil.
        $t->kernel->cache()->set('rzv_sync_lock', 1, 300);
        $m->run();
        self::assertSame(1, $t->kernel->cache()->get('rzv_sync_lock'));

        // Bez zámku a bez kalendárov/udalostí prebehne a zámok po sebe uvoľní.
        $t->kernel->cache()->delete('rzv_sync_lock');
        $m->run();
        self::assertNull($t->kernel->cache()->get('rzv_sync_lock'), 'zámok sa po behu uvoľní');
    }

    /**
     * Push cez skutočného poskytovateľa CalDAV – spustí sa až keď core/src/Calendar/Sync/Caldav.php existuje
     * (prevádza ho iný agent zo sync/class-caldav.php).
     *
     * @dataProvider databases
     */
    public function testPushUpsertsDirtyEventViaCaldavProvider(string $driver): void
    {
        if (!class_exists(\Prenota\Core\Calendar\Sync\Caldav::class)) {
            self::markTestIncomplete(
                'core/src/Calendar/Sync/Caldav.php ešte nie je v jadre – spustiť znova, keď bude hotové.'
            );
        }

        $t      = $this->kernel($driver);
        $db     = $t->kernel->db();
        $worker = Fixtures::insert($db, 'workers', ['name' => 'Jana']);
        $booking = Fixtures::insert(
            $db,
            'bookings',
            [
                'worker_id' => $worker,
                'status'    => 'confirmed',
                'start_at'  => '2027-03-15 10:00:00',
                'end_at'    => '2027-03-15 11:00:00',
            ]
        );
        $cal = Fixtures::insert(
            $db,
            'calendars',
            [
                'provider' => 'caldav',
                'config'   => json_encode(['url' => 'https://dav.example/cal/']),
            ]
        );
        $repo = $t->kernel->repo(CalendarRepository::class);
        $repo->queueEvent($cal, $booking);

        $t->responses[] = new HttpResponse(201, '', ['ETag' => '"1"']);

        $m = $t->kernel->get(Manager::class);
        self::assertSame(1, $m->push());

        $events = $repo->eventsByCalendar($cal);
        self::assertSame(0, (int) $events[0]['dirty']);
        self::assertNotSame('', (string) $events[0]['remote_id']);
    }

    /**
     * Ručná rezerva pri bloku z kalendára ostane aj po presune udalosti v kalendári.
     *
     * @dataProvider databases
     */
    public function testPullKeepsManualBlockBufferWhenEventMoves(string $driver): void
    {
        $t      = $this->kernel($driver);
        $db     = $t->kernel->db();
        $worker = Fixtures::insert($db, 'workers', ['name' => 'Jana']);
        $cid    = Fixtures::insert($db, 'calendars', [
            'name'      => 'Súkromný',
            'provider'  => 'caldav',
            'worker_id' => $worker,
            'do_pull'   => 1,
            'config'    => json_encode(['url' => 'https://dav.example/cal/']),
        ]);
        $m    = $t->kernel->get(Manager::class);
        $cal  = $m->get($cid);
        $repo = $t->kernel->repo(CalendarRepository::class);
        self::assertNotNull($cal);
        $report = function (string $start, string $end): HttpResponse {
            $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:priv1\r\n"
                . "DTSTART:{$start}\r\nDTEND:{$end}\r\nSUMMARY:Zubár\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
            return new HttpResponse(207, '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:" '
                . 'xmlns:c="urn:ietf:params:xml:ns:caldav"><d:response><d:href>/cal/priv1.ics</d:href>'
                . '<d:propstat><d:prop><d:getetag>"1"</d:getetag><c:calendar-data>' . $ics . '</c:calendar-data>'
                . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response></d:multistatus>');
        };

        $t->responses[] = $report('20270312T120000Z', '20270312T130000Z');
        $m->pull($cal);
        $blocks = $repo->blockedByCalendar($cid);
        self::assertCount(1, $blocks);
        self::assertNull($blocks[0]['buffer_before'], 'nový blok bez vlastnej rezervy');

        $db->update('blocked', ['buffer_before' => 45, 'buffer_after' => 0], ['id' => (int) $blocks[0]['id']]);
        $t->responses[] = $report('20270312T123000Z', '20270312T133000Z');
        $m->pull($cal);
        $blocks = $repo->blockedByCalendar($cid);
        self::assertCount(1, $blocks);
        self::assertSame('2027-03-12 13:30:00', $blocks[0]['start_at'], 'udalosť presunutá');
        self::assertSame([45, 0], [(int) $blocks[0]['buffer_before'], (int) $blocks[0]['buffer_after']]);
        self::assertNotNull($blocks[0]['buffer_after']);
    }
}
