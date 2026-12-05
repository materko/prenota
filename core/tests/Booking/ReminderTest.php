<?php

/**
 * - Test výpočtu pripomienok.
 * - Scenáre sú prevzaté z testu pluginu dev/tests/f5-reminder.php.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Booking;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Booking\Reminder;

final class ReminderTest extends TestCase
{
    private const START = '2027-03-10 14:00:00';

    /**
     * @param array<string,mixed> $cfg
     */
    private static function due(int $sent, string $now, array $cfg): int
    {
        $tz = new \DateTimeZone('Europe/Bratislava');
        return Reminder::due(self::START, $sent, (new \DateTimeImmutable($now, $tz))->getTimestamp(), $tz, $cfg);
    }

    public function testHoursMode(): void
    {
        $cfg = ['reminder_mode' => 'hours', 'reminder_hours' => 24, 'reminder2' => 0];
        self::assertSame(0, self::due(0, '2027-03-09 13:59:00', $cfg), '24 h 1 min vopred ešte nie');
        self::assertSame(1, self::due(0, '2027-03-09 14:00:00', $cfg), 'presne 24 h vopred áno');
        self::assertSame(0, self::due(1, '2027-03-10 13:00:00', $cfg), 'druhá sa neposiela, keď je vypnutá');
    }

    public function testDaysModeWithSecond(): void
    {
        $cfg = ['reminder_mode' => 'days', 'reminder_days' => 1, 'reminder_time' => '08:00', 'reminder2' => 1,
            'reminder2_hours' => 2];
        self::assertSame(0, self::due(0, '2027-03-09 07:59:00', $cfg), 'deň vopred 7:59 ešte nie');
        self::assertSame(1, self::due(0, '2027-03-09 08:00:00', $cfg), 'deň vopred 8:00 áno');
        self::assertSame(0, self::due(1, '2027-03-10 11:59:00', $cfg), '2 h 1 min pred termínom ešte nie');
        self::assertSame(2, self::due(1, '2027-03-10 12:00:00', $cfg), '2 h pred termínom áno');
        self::assertSame(0, self::due(2, '2027-03-10 13:00:00', $cfg), 'tretia sa neposiela');
        self::assertSame(2, self::due(0, '2027-03-10 12:30:00', $cfg), 'neskorá rezervácia: len jedna');
        self::assertSame(0, self::due(0, '2027-03-10 14:00:00', $cfg), 'po začiatku termínu nič');
    }

    public function testInvalidTimeFallsBackTo8(): void
    {
        $cfg = ['reminder_mode' => 'days', 'reminder_days' => 0, 'reminder_time' => 'xx', 'reminder2' => 0];
        self::assertSame(1, self::due(0, '2027-03-10 08:00:00', $cfg));
        self::assertSame(0, self::due(0, '2027-03-10 07:00:00', $cfg));
    }

    public function testDefaultsWhenKeysMissing(): void
    {
        self::assertSame(1, self::due(0, '2027-03-09 14:00:00', []), 'predvolene 24 h vopred');
    }

    public function testDaylightSavingChange(): void
    {
        // 28. 3. 2027 o 2:00 sa hodiny posúvajú na 3:00. Režim hodín počíta skutočné hodiny:
        // 24 h pred 29. 3. 10:00 je 28. 3. 10:00 miestneho času (o 9:00 ešte nie).
        $tz  = new \DateTimeZone('Europe/Bratislava');
        $at  = fn(string $s): int => (new \DateTimeImmutable($s, $tz))->getTimestamp();
        $cfg = ['reminder_hours' => 24];
        self::assertSame(0, Reminder::due('2027-03-29 10:00:00', 0, $at('2027-03-28 09:59:00'), $tz, $cfg));
        self::assertSame(1, Reminder::due('2027-03-29 10:00:00', 0, $at('2027-03-28 10:00:00'), $tz, $cfg));
        // Režim dní počíta miestny čas: deň vopred o 8:00 aj cez zmenu času.
        $days = ['reminder_mode' => 'days', 'reminder_days' => 1, 'reminder_time' => '08:00'];
        self::assertSame(1, Reminder::due('2027-03-29 10:00:00', 0, $at('2027-03-28 08:00:00'), $tz, $days));
    }
}
