<?php

/**
 * - Test odberu .ics (len čítanie): stiahnutie, rozpoznanie neplatnej odpovede, webcal://.
 * - Zápis a mazanie sú no-op, existencia je vždy true (odber nemá väzby na rezervácie).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Calendar\Sync;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Calendar\Sync\IcsUrl;
use Prenota\Core\Http\HttpResponse;
use Prenota\Core\Tests\TestKernel;

final class IcsUrlTest extends TestCase
{
    public function testCanPushIsFalse(): void
    {
        $t = new TestKernel();
        self::assertFalse((new IcsUrl($t->kernel, ['config' => ['url' => 'https://x.test/c.ics']]))->canPush());
    }

    public function testListEventsParsesDownloadedCalendar(): void
    {
        $t    = new TestKernel();
        $prov = new IcsUrl($t->kernel, ['config' => ['url' => 'https://x.test/c.ics']]);
        $ics  = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:ext-1\r\n"
            . "DTSTART:20270401T090000Z\r\nDTEND:20270401T100000Z\r\nSUMMARY:Zubár\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $t->responses[] = new HttpResponse(200, $ics);

        $from   = (int) gmmktime(0, 0, 0, 4, 1, 2027);
        $to     = (int) gmmktime(0, 0, 0, 4, 2, 2027);
        $events = $prov->listEvents($from, $to);
        self::assertCount(1, $events);
        self::assertSame('ext-1', $events[0]['id']);
        self::assertSame('Zubár', $events[0]['summary']);
        self::assertSame('GET', $t->requests[0][0]);
        self::assertSame('https://x.test/c.ics', $t->requests[0][1]);
        self::assertSame('text/calendar', $t->requests[0][2]['headers']['Accept']);
    }

    public function testListEventsRewritesWebcalScheme(): void
    {
        $t    = new TestKernel();
        $prov = new IcsUrl($t->kernel, ['config' => ['url' => 'webcal://x.test/c.ics']]);
        $t->responses[] = new HttpResponse(200, "BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n");
        $prov->listEvents(0, 1);
        self::assertSame('https://x.test/c.ics', $t->requests[0][1]);
    }

    public function testListEventsThrowsWhenAddressIsMissing(): void
    {
        $t    = new TestKernel();
        $prov = new IcsUrl($t->kernel, ['config' => []]);
        try {
            $prov->listEvents(0, 1);
            self::fail('Expected RuntimeException.');
        } catch (\RuntimeException $e) {
            self::assertSame('The subscription feed address is missing.', $e->getMessage());
        }
    }

    public function testListEventsThrowsWhenResponseIsNotACalendar(): void
    {
        $t    = new TestKernel();
        $prov = new IcsUrl($t->kernel, ['config' => ['url' => 'https://x.test/c.ics']]);
        $t->responses[] = new HttpResponse(200, '<html>not a calendar</html>');
        try {
            $prov->listEvents(0, 1);
            self::fail('Expected RuntimeException.');
        } catch (\RuntimeException $e) {
            self::assertSame('The address does not return a calendar in iCalendar format.', $e->getMessage());
        }
    }

    public function testListEventsFailsOnUnexpectedStatus(): void
    {
        $t    = new TestKernel();
        $prov = new IcsUrl($t->kernel, ['config' => ['url' => 'https://x.test/c.ics']]);
        $t->responses[] = new HttpResponse(500, 'err');
        try {
            $prov->listEvents(0, 1);
            self::fail('Expected RuntimeException.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Reading the subscription feed', $e->getMessage());
        }
    }

    public function testUpsertDeleteExistsAreNoOps(): void
    {
        $t    = new TestKernel();
        $prov = new IcsUrl($t->kernel, ['config' => ['url' => 'https://x.test/c.ics']]);
        self::assertSame('', $prov->upsert(['uid' => 'x'], 'anything'));
        $prov->delete('anything');
        self::assertTrue($prov->exists('anything'));
        self::assertSame([], $t->requests);
    }
}
