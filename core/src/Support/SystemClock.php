<?php

/**
 * - Hodiny podľa systémového času s pevným pásmom webu.
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

use Prenota\Core\Port\Clock;

final class SystemClock implements Clock
{
    public function __construct(private \DateTimeZone $timezone)
    {
    }

    public function now(): int
    {
        return time();
    }

    public function timezone(): \DateTimeZone
    {
        return $this->timezone;
    }
}
