<?php

/**
 * - Pravidelná údržba jadra pre vrstvy bez WP-Cronu (Grav Scheduler, systémový cron v app).
 * - tick() beží každých 15 minút (INTERVAL), rovnako ako akcia rzv_cron vo WordPresse.
 * - tick() spustí pripomienky a údržbu (Mailer::cron) a synchronizáciu kalendárov (Sync\Manager::run).
 * - Po nich tick() vyšle udalosť rzv_cron pre rozšírenia. WordPress tick() nevolá, lebo rzv_cron spúšťa sám.
 * - listen() pripojí zápis zmien rezervácie do kalendárov k udalostiam jadra (vo WordPresse Sync\Manager::init).
 */

declare(strict_types=1);

namespace Prenota\Core;

use Prenota\Core\Calendar\Sync\Manager;
use Prenota\Core\Domain\Mailer;

final class Cron
{
    /**
     * Interval údržby v sekundách (vo WordPresse plán rzv_quarter).
     */
    public const INTERVAL = 900;

    /**
     * Udalosť po údržbe (vo WordPresse akcia WP-Cronu).
     */
    public const EVENT = 'rzv_cron';

    /**
     * Udalosti rezervácie, po ktorých sa zmena zapíše do kalendárov.
     */
    public const BOOKING_EVENTS = [
        'rezervacie_booking_created',
        'rezervacie_booking_updated',
        'rezervacie_booking_status',
        'rezervacie_booking_paid',
    ];

    public function __construct(private Kernel $k)
    {
    }

    /**
     * Jedno spustenie údržby.
     */
    public function tick(): void
    {
        $this->k->get(Mailer::class)->cron();
        $this->k->get(Manager::class)->run();
        $this->k->events()->dispatch(self::EVENT);
    }

    /**
     * Pripojí poslucháčov synchronizácie kalendárov (priorita 20 ako vo WordPresse).
     */
    public function listen(): void
    {
        $events = $this->k->events();
        foreach (self::BOOKING_EVENTS as $name) {
            $events->listen($name, fn (mixed $b = null) => $this->k->get(Manager::class)->onBooking($b), 20);
        }
        $events->listen('rezervacie_sync_push', fn () => $this->k->get(Manager::class)->onPush());
    }
}
