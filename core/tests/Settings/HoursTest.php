<?php

/**
 * - Test prevodu dní z editora hodín (Hours::parseDays, rovnako ako Crud::parse_days pluginu).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Settings;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Settings\Hours;

final class HoursTest extends TestCase
{
    public function testParseDays(): void
    {
        $out = Hours::parseDays([
            1 => ['open' => '1', 'intervals' => '8:00-12:00, 13:00-17:30'],
            2 => ['open' => '1', 'intervals' => 'bad'],
            3 => ['open' => '1', 'intervals' => '18:00-09:00;10:00 - 11:00'],
            '4' => ['intervals' => '09:00-12:00'],
            5 => 'nie pole',
            6 => ['open' => '1', 'intervals' => ['nie text']],
        ]);
        self::assertSame([1, 2, 3, 4, 5, 6, 7], array_keys($out));
        self::assertSame(['open' => true, 'intervals' => [['08:00', '12:00'], ['13:00', '17:30']]], $out[1]);
        self::assertSame(['open' => false, 'intervals' => []], $out[2], 'bez platného intervalu zatvorené');
        self::assertSame(['open' => true, 'intervals' => [['10:00', '11:00']]], $out[3], 'koniec pred začiatkom');
        self::assertSame(['open' => false, 'intervals' => [['09:00', '12:00']]], $out[4], 'bez open zatvorené');
        self::assertSame(['open' => false, 'intervals' => []], $out[5]);
        self::assertSame(['open' => false, 'intervals' => []], $out[6]);
        self::assertSame(['open' => false, 'intervals' => []], $out[7]);
    }

    public function testEmpty(): void
    {
        $out = Hours::parseDays([]);
        self::assertCount(7, $out);
        foreach ($out as $day) {
            self::assertSame(['open' => false, 'intervals' => []], $day);
        }
    }
}
