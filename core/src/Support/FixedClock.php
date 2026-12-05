<?php

/**
 * - Hodiny s nastaveným časom pre testy.
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

use Prenota\Core\Port\Clock;

final class FixedClock implements Clock
{
    public function __construct(private int $now, private \DateTimeZone $timezone)
    {
    }

    /**
     * Hodiny na miestny čas, napr. at('2027-03-10 14:00', 'Europe/Bratislava').
     */
    public static function at(string $local, string $timezone): self
    {
        $tz = new \DateTimeZone($timezone);
        return new self((new \DateTimeImmutable($local, $tz))->getTimestamp(), $tz);
    }

    public function now(): int
    {
        return $this->now;
    }

    public function timezone(): \DateTimeZone
    {
        return $this->timezone;
    }

    /**
     * Posunie čas o $seconds sekúnd.
     */
    public function advance(int $seconds): void
    {
        $this->now += $seconds;
    }
}
