<?php

/**
 * - Port pre formát dátumu a čísla v jazyku webu (mená dní a mesiacov, desatinná čiarka).
 * - Formát dátumu je formát PHP date(). Čas je v pásme webu.
 */

declare(strict_types=1);

namespace Prenota\Core\Port;

interface Formatter
{
    /**
     * Dátum a čas v pásme webu s menami dní a mesiacov v jazyku webu.
     */
    public function date(string $format, int $timestamp): string;

    /**
     * Číslo s oddeľovačmi podľa jazyka webu.
     */
    public function number(float $value, int $decimals = 0): string;
}
