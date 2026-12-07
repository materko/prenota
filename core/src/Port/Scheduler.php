<?php

/**
 * - Port pre jednorazové úlohy na pozadí (vo WordPresse wp_schedule_single_event).
 * - Úloha je meno udalosti. Vrstva ju v naplánovanom čase spustí ako udalosť bez argumentov.
 */

declare(strict_types=1);

namespace Prenota\Core\Port;

interface Scheduler
{
    /**
     * Naplánuje udalosť $event na čas $at (timestamp, 0 = hneď), ak ešte nie je naplánovaná.
     */
    public function once(string $event, int $at = 0): void;
}
