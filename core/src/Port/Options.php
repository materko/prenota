<?php

/**
 * - Port pre interné hodnoty pluginu mimo nastavení (verzia stromu katalógu, stav synchronizácie).
 * - Vo WordPresse sú to voľby (get_option) bez automatického načítania.
 */

declare(strict_types=1);

namespace Prenota\Core\Port;

interface Options
{
    /**
     * Uložená hodnota alebo $default.
     *
     * @param mixed $default Hodnota, ak voľba neexistuje.
     * @return mixed
     */
    public function get(string $name, mixed $default = null): mixed;

    /**
     * Uloží hodnotu.
     *
     * @param mixed $value Hodnota.
     */
    public function set(string $name, mixed $value): void;
}
