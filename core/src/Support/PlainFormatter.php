<?php

/**
 * - Formát bez prekladu: anglické mená dní a mesiacov, oddeľovače podľa konštruktora (testy, app bez intl).
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

use Prenota\Core\Port\Clock;
use Prenota\Core\Port\Formatter;

final class PlainFormatter implements Formatter
{
    public function __construct(
        private Clock $clock,
        private string $decimalPoint = ',',
        private string $thousandsSep = ' '
    ) {
    }

    public function date(string $format, int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone($this->clock->timezone())->format($format);
    }

    public function number(float $value, int $decimals = 0): string
    {
        return number_format($value, $decimals, $this->decimalPoint, $this->thousandsSep);
    }
}
