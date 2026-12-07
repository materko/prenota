<?php

/**
 * - Port pre adresy webu: titulná stránka, stránka rezervácie, trasy REST a obrazovky administrácie.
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

    /**
     * Obrazovka administrácie, napr. admin('rzv-bookings', ['edit' => 5]).
     *
     * @param array<string,string|int> $query Ďalšie parametre adresy.
     */
    public function admin(string $page, array $query = []): string;

    /**
     * Verejný súbor aplikácie, napr. asset('assets/vendor/qrcode.js').
     */
    public function asset(string $path): string;
}
