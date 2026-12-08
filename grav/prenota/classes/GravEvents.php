<?php

/**
 * - Udalosti jadra v Grave: poslucháči jadra (ListenerEvents) a k tomu udalosť Grav pre ostatné pluginy.
 * - Meno udalosti Grav: onPrenota a meno jadra bez predpony rezervacie_ alebo rzv_ v tvare CamelCase.
 * - Príklad: rezervacie_booking_created → onPrenotaBookingCreated, rzv_cron → onPrenotaCron.
 * - Udalosť Grav má pole args s argumentmi jadra. Pri filtri má aj value; poslucháč Grav ju môže zmeniť.
 * - Poslucháči jadra bežia pred poslucháčmi Grav.
 */

declare(strict_types=1);

namespace Grav\Plugin\Prenota;

use Grav\Common\Grav;
use Prenota\Core\Port\Events;
use Prenota\Core\Support\ListenerEvents;
use RocketTheme\Toolbox\Event\Event;

final class GravEvents implements Events
{
    private ListenerEvents $list;

    public function __construct(private Grav $grav)
    {
        $this->list = new ListenerEvents();
    }

    public function dispatch(string $name, mixed ...$args): void
    {
        $this->list->dispatch($name, ...$args);
        $this->grav->fireEvent(self::gravName($name), new Event(['args' => $args]));
    }

    public function filter(string $name, mixed $value, mixed ...$args): mixed
    {
        $value = $this->list->filter($name, $value, ...$args);
        $event = $this->grav->fireEvent(self::gravName($name), new Event(['value' => $value, 'args' => $args]));
        return $event['value'];
    }

    public function listen(string $name, callable $listener, int $priority = 10): void
    {
        $this->list->listen($name, $listener, $priority);
    }

    /**
     * Meno udalosti Grav k menu udalosti jadra.
     */
    public static function gravName(string $name): string
    {
        $name = (string) preg_replace('/^(rezervacie|rzv)_/', '', $name);
        return 'onPrenota' . str_replace(' ', '', ucwords(str_replace(['_', '-', '.'], ' ', $name)));
    }
}
