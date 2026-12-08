<?php

/**
 * - Nastavenia v poli (testy, app s nastaveniami zo súboru).
 * - save() ich nahradí len v pamäti. Zápis do súboru rieši volajúci.
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

use Prenota\Core\Port\Config;

final class ArrayConfig implements Config
{
    /**
     * @param array<string,mixed> $values Nastavenia.
     */
    public function __construct(private array $values = [])
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    public function all(): array
    {
        return $this->values;
    }

    public function save(array $all): void
    {
        $this->values = $all;
    }
}
