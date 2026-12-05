<?php

/**
 * - Výpočet, kedy poslať pripomienku termínu.
 * - Prvá pripomienka ide X hodín pred termínom alebo X dní vopred v určenú hodinu.
 * - Druhá pripomienka (voliteľná) ide X hodín pred termínom.
 * - Časy rezervácií sú v miestnom čase prevádzky bez posunu, pásmo dodá vrstva.
 */

declare(strict_types=1);

namespace Prenota\Core\Booking;

final class Reminder
{
    /**
     * Ktorú pripomienku poslať teraz.
     *
     * @param string               $startAt Začiatok termínu „Y-m-d H:i:s“ v miestnom čase.
     * @param int                  $sent    Doteraz poslané pripomienky (0, 1, 2).
     * @param int                  $now     Aktuálny čas (timestamp).
     * @param \DateTimeZone        $tz      Pásmo prevádzky.
     * @param array<string,mixed>  $cfg     Nastavenia: reminder_mode, reminder_hours, reminder_days, reminder_time,
     *                                      reminder2, reminder2_hours.
     * @return int 0 = nič, 1 = prvá, 2 = druhá (alebo jediná, ak už nastal aj čas druhej).
     */
    public static function due(string $startAt, int $sent, int $now, \DateTimeZone $tz, array $cfg): int
    {
        $start = (new \DateTimeImmutable($startAt, $tz))->getTimestamp();
        if ($start <= $now || $sent >= 2) {
            return 0;
        }
        if ('days' === self::str($cfg['reminder_mode'] ?? 'hours')) {
            $raw   = trim(self::str($cfg['reminder_time'] ?? '08:00'));
            $ok    = preg_match('/^([01]?\d|2[0-3])[:.]([0-5]\d)$/', $raw, $m);
            $time  = $ok ? sprintf('%02d:%02d', $m[1], $m[2]) : '08:00';
            $days  = max(0, self::int($cfg['reminder_days'] ?? 1));
            $first = (new \DateTimeImmutable(substr($startAt, 0, 10) . ' ' . $time . ':00', $tz))
                ->modify('-' . $days . ' days')
                ->getTimestamp();
        } else {
            $first = $start - max(1, self::int($cfg['reminder_hours'] ?? 24)) * 3600;
        }
        $second = !empty($cfg['reminder2']) ? $start - max(1, self::int($cfg['reminder2_hours'] ?? 2)) * 3600 : null;
        if (null !== $second && $second > $first && $now >= $second) {
            return 2;
        }
        return (0 === $sent && $now >= $first) ? 1 : 0;
    }

    private static function str(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    private static function int(mixed $v): int
    {
        return is_numeric($v) ? (int) $v : 0;
    }
}
