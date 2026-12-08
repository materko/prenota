<?php

/**
 * - Jednorazové úlohy uložené v porte Options (Grav, app), vo WordPresse wp_schedule_single_event.
 * - once() zapíše udalosť a čas, ak ešte nie je naplánovaná.
 * - runDue() spustí udalosti, ktorých čas nastal, cez Events a vymaže ich zo zoznamu pred spustením.
 * - Vrstva volá runDue() z plánovača (Grav Scheduler, cron) alebo na konci požiadavky.
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

use Prenota\Core\Port\Clock;
use Prenota\Core\Port\Events;
use Prenota\Core\Port\Options;
use Prenota\Core\Port\Scheduler;

final class OptionsScheduler implements Scheduler
{
    public const OPTION = 'prenota_scheduled';

    public function __construct(private Options $options, private Clock $clock)
    {
    }

    public function once(string $event, int $at = 0): void
    {
        $queued = $this->queued();
        if (!isset($queued[$event])) {
            $queued[$event] = $at > 0 ? $at : $this->clock->now();
            $this->options->set(self::OPTION, $queued);
        }
    }

    /**
     * Naplánované udalosti.
     *
     * @return array<string,int> Udalosť => čas.
     */
    public function queued(): array
    {
        $out = [];
        foreach ((array) $this->options->get(self::OPTION, []) as $event => $at) {
            $out[(string) $event] = (int) $at;
        }
        return $out;
    }

    /**
     * Spustí udalosti, ktorých čas nastal.
     *
     * @return list<string> Spustené udalosti.
     */
    public function runDue(Events $events): array
    {
        $queued = $this->queued();
        $now    = $this->clock->now();
        $due    = array_keys(array_filter($queued, fn (int $at): bool => $at <= $now));
        if (!$due) {
            return [];
        }
        $this->options->set(self::OPTION, array_diff_key($queued, array_flip($due)));
        foreach ($due as $event) {
            $events->dispatch($event);
        }
        return $due;
    }
}
