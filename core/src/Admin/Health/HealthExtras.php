<?php

/**
 * - Doplnky kontroly katalógu, ktoré dodá vrstva: napojenie na cenník a stav stránky rezervácie.
 * - Predvolene cenník nie je dostupný a hostiteľ nemá stránku rezervácie, kontrola stránky sa preto vynechá.
 * - Vrstva prepíše metódy v podtriede a zaregistruje ju cez Kernel::bind.
 * - WordPress tu napája plugin Listino (Cennik), stav stránky s formulárom a odkazy admin-post s nonce.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Health;

class HealthExtras
{
    /**
     * Stav napojenia na cenník.
     *
     * - available: plugin cenníka je na webe.
     * - enabled: prepojenie je zapnuté a cenník je dostupný.
     * - writable: cenník vie trvanie a spätný zápis.
     * - two_way: zmeny z rezervácií sa zapisujú späť do cenníka.
     *
     * @return array{available:bool,enabled:bool,writable:bool,two_way:bool}
     */
    public function priceList(): array
    {
        return ['available' => false, 'enabled' => false, 'writable' => false, 'two_way' => false];
    }

    /**
     * Riadky cenníka podľa ID (kľúče id, nazov, popis, group a mode; vynechaný riadok má mode skip).
     *
     * @return array<int,array<string,mixed>>
     */
    public function priceListItems(): array
    {
        return [];
    }

    /**
     * Adresa, ktorá pridá vlastnú službu do cenníka, alebo prázdny reťazec, ak to cenník nevie.
     */
    public function priceListAddUrl(int $serviceId): string
    {
        return '';
    }

    /**
     * Adresa, kde správca aktualizuje plugin cenníka.
     */
    public function priceListUpdateUrl(): string
    {
        return '';
    }

    /**
     * Stav stránky rezervácie z nastavenia booking_page alebo null, ak hostiteľ takú stránku nemá.
     *
     * @return array{published:bool,edit:string}|null Či je stránka zverejnená a adresa jej úpravy.
     */
    public function bookingPage(int $pageId): ?array
    {
        return null;
    }
}
