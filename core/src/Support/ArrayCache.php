<?php

/**
 * - Krátkodobá pamäť v poli s platnosťou podľa hodín (testy, jedna požiadavka).
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

use Prenota\Core\Port\Cache;
use Prenota\Core\Port\Clock;

final class ArrayCache implements Cache
{
    /**
     * @var array<string,array{0:mixed,1:int}>
     */
    private array $items = [];

    public function __construct(private Clock $clock)
    {
    }

    public function get(string $key): mixed
    {
        if (!isset($this->items[$key])) {
            return null;
        }
        [$value, $until] = $this->items[$key];
        if ($until <= $this->clock->now()) {
            unset($this->items[$key]);
            return null;
        }
        return $value;
    }

    public function set(string $key, mixed $value, int $ttl): void
    {
        $this->items[$key] = [$value, $this->clock->now() + max(1, $ttl)];
    }

    public function delete(string $key): void
    {
        unset($this->items[$key]);
    }
}
