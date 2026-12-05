<?php

/**
 * - Udalosti ako zoznam poslucháčov (Grav bez vlastných udalostí, app, testy).
 * - Poslucháči s rovnakou prioritou bežia v poradí pridania.
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

use Prenota\Core\Port\Events;

final class ListenerEvents implements Events
{
    /**
     * @var array<string,array<int,list<callable>>>
     */
    private array $listeners = [];

    public function dispatch(string $name, mixed ...$args): void
    {
        foreach ($this->sorted($name) as $listener) {
            $listener(...$args);
        }
    }

    public function filter(string $name, mixed $value, mixed ...$args): mixed
    {
        foreach ($this->sorted($name) as $listener) {
            $value = $listener($value, ...$args);
        }
        return $value;
    }

    public function listen(string $name, callable $listener, int $priority = 10): void
    {
        $this->listeners[$name][$priority][] = $listener;
    }

    /**
     * @return list<callable>
     */
    private function sorted(string $name): array
    {
        $byPriority = $this->listeners[$name] ?? [];
        ksort($byPriority);
        return $byPriority ? array_merge(...array_values($byPriority)) : [];
    }
}
