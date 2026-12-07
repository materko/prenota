<?php

/**
 * - Test poskytovateľa CalDAV: čítanie, zápis, mazanie a overenie udalostí, vyhľadanie kalendárov.
 * - Odpovede servera sa podsúvajú cez TestKernel->responses, požiadavky sa čítajú z ->requests.
 * - Skutočný test proti bežiacemu serveru (Radicale) je v dev/tests/f4-sync.php.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Calendar\Sync;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Calendar\Sync\Caldav;
use Prenota\Core\Http\HttpError;
use Prenota\Core\Http\HttpResponse;
use Prenota\Core\Tests\TestKernel;

final class CaldavTest extends TestCase
{
    public function testListEventsParsesMultistatusResponse(): void
    {
        $t    = new TestKernel();
        $prov = new Caldav($t->kernel, ['config' => ['url' => 'https://cal.example.test/dav/personal/']]);
        $from = (int) gmmktime(0, 0, 0, 4, 1, 2027);
        $to   = (int) gmmktime(0, 0, 0, 4, 2, 2027);

        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:evt1\r\n"
            . "DTSTART:20270401T090000Z\r\nDTEND:20270401T100000Z\r\nSUMMARY:Schôdza\r\n"
            . "X-REZERVACIE-BOOKING:42\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $body = '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
            . '<d:response><d:href>/dav/personal/evt1.ics</d:href><d:propstat><d:prop>'
            . '<d:getetag>"abc"</d:getetag><c:calendar-data>' . $ics . '</c:calendar-data>'
            . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response></d:multistatus>';
        $t->responses[] = new HttpResponse(207, $body);

        $events = $prov->listEvents($from, $to);
        self::assertCount(1, $events);
        self::assertSame('/dav/personal/evt1.ics', $events[0]['id']);
        self::assertSame(gmmktime(9, 0, 0, 4, 1, 2027), $events[0]['start']);
        self::assertSame(gmmktime(10, 0, 0, 4, 1, 2027), $events[0]['end']);
        self::assertSame('Schôdza', $events[0]['summary']);
        self::assertSame(42, $events[0]['booking_id']);

        self::assertCount(1, $t->requests);
        [$method, $url, $opts] = $t->requests[0];
        self::assertSame('REPORT', $method);
        self::assertSame('https://cal.example.test/dav/personal/', $url);
        self::assertSame('1', $opts['headers']['Depth']);
        self::assertStringContainsString(gmdate('Ymd\THis\Z', $from), $opts['body']);
    }

    public function testListEventsThrowsOnUnexpectedStatus(): void
    {
        $t    = new TestKernel();
        $prov = new Caldav($t->kernel, ['config' => ['url' => 'https://cal.example.test/dav/personal/']]);
        $t->responses[] = new HttpResponse(500, 'oops');
        try {
            $prov->listEvents(0, 1);
            self::fail('Expected RuntimeException.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('HTTP 500', $e->getMessage());
        }
    }

    public function testUpsertCreatesNewEventWithGeneratedPath(): void
    {
        $t    = new TestKernel();
        $prov = new Caldav($t->kernel, ['config' => ['url' => 'https://cal.example.test/dav/personal/']]);
        $t->responses[] = new HttpResponse(201, '');

        $path = $prov->upsert(
            [
                'uid'         => 'rzv-5-abc',
                'start'       => gmmktime(10, 0, 0, 4, 1, 2027),
                'end'         => gmmktime(11, 0, 0, 4, 1, 2027),
                'summary'     => 'Masáž',
                'description' => '',
                'location'    => '',
                'tentative'   => false,
                'booking_id'  => 5,
            ],
            ''
        );
        self::assertSame('/dav/personal/rzv-5-abc.ics', $path);
        [$method, $url, $opts] = $t->requests[0];
        self::assertSame('PUT', $method);
        self::assertSame('https://cal.example.test/dav/personal/rzv-5-abc.ics', $url);
        self::assertSame('text/calendar; charset=utf-8', $opts['headers']['Content-Type']);
        self::assertStringContainsString('UID:rzv-5-abc', $opts['body']);
    }

    public function testUpsertUpdatesExistingEventByRemoteId(): void
    {
        $t    = new TestKernel();
        $prov = new Caldav($t->kernel, ['config' => ['url' => 'https://cal.example.test/dav/personal/']]);
        $t->responses[] = new HttpResponse(204, '');

        $path = $prov->upsert(
            [
                'uid' => 'rzv-5-abc', 'start' => 0, 'end' => 3600, 'summary' => 'x', 'description' => '',
                'location' => '', 'tentative' => false, 'booking_id' => 5,
            ],
            '/dav/personal/existing.ics'
        );
        self::assertSame('/dav/personal/existing.ics', $path);
        self::assertSame('https://cal.example.test/dav/personal/existing.ics', $t->requests[0][1]);
    }

    public function testDeleteAcceptsNotFoundAndFailsOnOtherStatus(): void
    {
        $t    = new TestKernel();
        $prov = new Caldav($t->kernel, ['config' => ['url' => 'https://cal.example.test/dav/personal/']]);
        $t->responses[] = new HttpResponse(404, '');
        $prov->delete('/dav/personal/missing.ics');

        $t->responses[] = new HttpResponse(500, 'err');
        try {
            $prov->delete('/dav/personal/x.ics');
            self::fail('Expected RuntimeException.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Deleting the event', $e->getMessage());
        }
    }

    public function testExistsReturnsFalseOn404AndThrowsOnOtherStatus(): void
    {
        $t    = new TestKernel();
        $prov = new Caldav($t->kernel, ['config' => ['url' => 'https://cal.example.test/dav/personal/']]);

        $t->responses[] = new HttpResponse(200, '');
        self::assertTrue($prov->exists('/dav/personal/e.ics'));

        $t->responses[] = new HttpResponse(404, '');
        self::assertFalse($prov->exists('/dav/personal/e.ics'));

        $t->responses[] = new HttpResponse(500, 'err');
        try {
            $prov->exists('/dav/personal/e.ics');
            self::fail('Expected RuntimeException.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Checking the event', $e->getMessage());
        }
    }

    public function testHeadersSendBasicAuthWithDecryptedPassword(): void
    {
        $t    = new TestKernel();
        $pass = $t->kernel->secrets()->encrypt('app-pass');
        $prov = new Caldav(
            $t->kernel,
            ['config' => ['url' => 'https://cal.example.test/dav/personal/', 'user' => 'bob', 'pass' => $pass]]
        );
        $t->responses[] = new HttpResponse(200, '');
        $prov->exists('/dav/personal/e.ics');
        self::assertSame('Basic ' . base64_encode('bob:app-pass'), $t->requests[0][2]['headers']['Authorization']);
    }

    public function testConnectionFailureIsWrappedInRuntimeException(): void
    {
        $t    = new TestKernel();
        $prov = new Caldav($t->kernel, ['config' => ['url' => 'https://cal.example.test/dav/personal/']]);
        $t->responses[] = new HttpError('timed out');
        try {
            $prov->exists('/dav/personal/e.ics');
            self::fail('Expected RuntimeException.');
        } catch (\RuntimeException $e) {
            self::assertSame('Connection failed: timed out', $e->getMessage());
        }
    }

    public function testDiscoverReturnsDirectCalendarWhenStartIsACollection(): void
    {
        $t    = new TestKernel();
        $prov = new Caldav($t->kernel, ['config' => ['url' => 'https://cal.example.test/dav/personal/']]);
        $body = '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
            . '<d:response><d:href>/dav/personal/</d:href><d:propstat><d:prop>'
            . '<d:resourcetype><d:collection/><c:calendar/></d:resourcetype>'
            . '<d:displayname>Personal</d:displayname>'
            . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response></d:multistatus>';
        $t->responses[] = new HttpResponse(207, $body);

        $found = $prov->discover();
        self::assertSame([['url' => 'https://cal.example.test/dav/personal/', 'name' => 'Personal']], $found);
    }

    public function testDiscoverFollowsPrincipalAndHomeSetAndFiltersByVevent(): void
    {
        $t    = new TestKernel();
        $prov = new Caldav($t->kernel, ['config' => ['url' => 'https://cal.example.test/dav/']]);

        $principalBody = '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
            . '<d:response><d:href>/dav/</d:href><d:propstat><d:prop>'
            . '<d:current-user-principal><d:href>/principals/users/test/</d:href></d:current-user-principal>'
            . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response></d:multistatus>';
        $homeSetBody = '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
            . '<d:response><d:href>/principals/users/test/</d:href><d:propstat><d:prop>'
            . '<c:calendar-home-set><d:href>/dav/calendars/test/</d:href></c:calendar-home-set>'
            . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response></d:multistatus>';
        $listBody = '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
            . '<d:response><d:href>/dav/calendars/test/personal/</d:href><d:propstat><d:prop>'
            . '<d:resourcetype><d:collection/><c:calendar/></d:resourcetype><d:displayname>Personal</d:displayname>'
            . '<c:supported-calendar-component-set><c:comp name="VEVENT"/></c:supported-calendar-component-set>'
            . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>'
            . '<d:response><d:href>/dav/calendars/test/tasks/</d:href><d:propstat><d:prop>'
            . '<d:resourcetype><d:collection/><c:calendar/></d:resourcetype><d:displayname>Tasks</d:displayname>'
            . '<c:supported-calendar-component-set><c:comp name="VTODO"/></c:supported-calendar-component-set>'
            . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response></d:multistatus>';

        $t->responses[] = new HttpResponse(207, $principalBody);
        $t->responses[] = new HttpResponse(207, $homeSetBody);
        $t->responses[] = new HttpResponse(207, $listBody);

        $found = $prov->discover();
        self::assertSame(
            [['url' => 'https://cal.example.test/dav/calendars/test/personal/', 'name' => 'Personal']],
            $found
        );
        self::assertCount(3, $t->requests);
    }
}
