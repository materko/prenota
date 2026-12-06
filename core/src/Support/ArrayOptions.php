<?php

/**
 * - Interné hodnoty v poli (testy, jedna požiadavka).
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

use Prenota\Core\Port\Options;

final class ArrayOptions implements Options
{
    /**
     * @param array<string,mixed> $values Hodnoty.
     */
    public function __construct(private array $values = [])
    {
    }

    public function get(string $name, mixed $default = null): mixed
    {
        return array_key_exists($name, $this->values) ? $this->values[$name] : $default;
    }

    public function set(string $name, mixed $value): void
    {
        $this->values[$name] = $value;
    }
}
