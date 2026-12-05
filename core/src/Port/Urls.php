<?php

/**
 * - Port pre adresy webu: titulná stránka, stránka rezervácie a trasy REST.
 */

declare(strict_types=1);

namespace Prenota\Core\Port;

interface Urls
{
    /**
     * Adresa na webe, napr. home('/') pre titulnú stránku.
     */
    public function home(string $path = '/'): string;

    /**
     * Stránka rezervácie s voliteľnými parametrami.
     *
     * @param array<string,string> $query Parametre adresy.
     */
    public function booking(array $query = []): string;

    /**
     * Trasa REST relatívne k základu API (rzv/v1), napr. rest('pay/5').
     */
    public function rest(string $path = ''): string;
}
