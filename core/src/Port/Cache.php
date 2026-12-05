<?php

/**
 * - Port pre krátkodobú pamäť: obmedzenie počtu požiadaviek a krátke zámky.
 * - Hodnota null znamená „nie je uložené“. Hodnoty null a false preto neukladať.
 */

declare(strict_types=1);

namespace Prenota\Core\Port;

interface Cache
{
    /**
     * Uložená hodnota alebo null.
     *
     * @return mixed
     */
    public function get(string $key): mixed;

    /**
     * Uloží hodnotu na $ttl sekúnd.
     *
     * @param mixed $value Hodnota.
     */
    public function set(string $key, mixed $value, int $ttl): void;

    /**
     * Odstráni hodnotu.
     */
    public function delete(string $key): void;
}
