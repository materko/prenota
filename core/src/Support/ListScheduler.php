<?php

/**
 * - Plánovač v pamäti pre testy a app bez cronu.
 * - Naplánované udalosti sú v poli $queued. run() ich spustí cez Events a vyprázdni zoznam.
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

use Prenota\Core\Port\Events;
use Prenota\Core\Port\Scheduler;

final class ListScheduler implements Scheduler
{
    /**
     * @var array<string,int> Udalosť => čas.
     */
    public array $queued = [];

    public function once(string $event, int $at = 0): void
    {
        if (!isset($this->queued[$event])) {
            $this->queued[$event] = $at;
        }
    }

    /**
     * Spustí všetky naplánované udalosti (bez ohľadu na čas).
     */
    public function run(Events $events): void
    {
        $queued       = $this->queued;
        $this->queued = [];
        foreach (array_keys($queued) as $event) {
            $events->dispatch($event);
        }
    }
}
