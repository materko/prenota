<?php

/**
 * - Test parsera a generátora iCalendar v jadre.
 * - Očakávané hodnoty v fixtures/ical.json vytvoril plugin (pred presunom do jadra).
 * - DTSTAMP v build() berie aktuálny čas, preto sa pred porovnaním zjednotí na pevnú hodnotu.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Calendar;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Calendar\Ical;

final class IcalTest extends TestCase
{
    /**
     * @return array<string,mixed>
     */
    private static function fixture(): array
    {
        $json = (string) file_get_contents(dirname(__DIR__) . '/fixtures/ical.json');
        $data = json_decode($json, true);
        self::assertIsArray($data);
        return $data;
    }

    private static function tz(): \DateTimeZone
    {
        return new \DateTimeZone((string) self::fixture()['site_tz_name']);
    }

    /**
     * Nahradí premenlivý DTSTAMP pevnou hodnotou, aby bolo možné porovnať celý text.
     */
    private static function withoutStamp(string $ics): string
    {
        return (string) preg_replace('/DTSTAMP:\d{8}T\d{6}Z/', 'DTSTAMP:STAMP', $ics);
    }

    public function testParseMatchesPlugin(): void
    {
        $tz = self::tz();
        foreach (self::fixture()['parse'] as $case) {
            self::assertSame(
                $case['result'],
                Ical::parse($case['ics'], $case['from'], $case['to'], $tz),
                $case['name']
            );
        }
    }

    public function testBuildMatchesPlugin(): void
    {
        $tz = self::tz();
        foreach (self::fixture()['build'] as $case) {
            $actual = Ical::build($case['events'], $case['calendar_name'], $tz);
            self::assertSame(
                self::withoutStamp($case['result']),
                self::withoutStamp($actual),
                $case['name']
            );
        }
    }

    public function testBuildThenParseRoundTrip(): void
    {
        $tz    = self::tz();
        $start = (new \DateTimeImmutable('2026-05-04 09:00:00', $tz))->getTimestamp();
        $end   = (new \DateTimeImmutable('2026-05-04 09:45:00', $tz))->getTimestamp();
        $events = [
            [
                'uid'         => 'round-trip@rezervacie',
                'start'       => $start,
                'end'         => $end,
                'summary'     => 'Čistenie; pleti, telo',
                'description' => "Prvý riadok\nDruhý riadok",
                'location'    => 'Salón Agáta',
                'booking_id'  => 321,
            ],
        ];

        $ics    = Ical::build($events, 'Rezervácie', $tz);
        $parsed = Ical::parse(
            $ics,
            (new \DateTimeImmutable('2026-05-01 00:00:00', $tz))->getTimestamp(),
            (new \DateTimeImmutable('2026-06-01 00:00:00', $tz))->getTimestamp(),
            $tz
        );

        self::assertCount(1, $parsed);
        self::assertSame('round-trip@rezervacie', $parsed[0]['uid']);
        self::assertSame($start, $parsed[0]['start']);
        self::assertSame($end, $parsed[0]['end']);
        self::assertSame('Čistenie; pleti, telo', $parsed[0]['summary']);
        self::assertSame(321, $parsed[0]['booking_id']);
        self::assertFalse($parsed[0]['cancelled']);
        self::assertTrue($parsed[0]['busy']);
    }
}
