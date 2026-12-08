<?php

/**
 * - Doplnky editora katalógu, ktoré dodá vrstva: napojenie na cenník a nálezy kontroly.
 * - Predvolene bez cenníka a bez kontroly. Vrstva prepíše metódy v podtriede a zaregistruje ju cez Kernel::bind.
 * - WordPress tu napája plugin Listino (Cennik) a obrazovku Kontrola (Health).
 */

declare(strict_types=1);

namespace Prenota\Core\Catalog;

class CatalogExtras
{
    /**
     * Stav napojenia na cenník pre editor.
     *
     * @return array{enabled:bool,two_way:bool,url:string,settings:string}
     */
    public function priceList(): array
    {
        return [
            'enabled'  => false,
            'two_way'  => false,
            'url'      => '',
            'settings' => '',
        ];
    }

    /**
     * Čerstvé nálezy kontroly pre služby podľa ID (bez úrovne info).
     *
     * @return array<int,array<int,array{level:string,msg:string}>>
     */
    public function issuesByService(): array
    {
        return [];
    }

    /**
     * Počty nálezov kontroly podľa úrovne.
     *
     * @return array<string,int>
     */
    public function counts(): array
    {
        return [
            'error' => 0,
            'warn'  => 0,
            'info'  => 0,
        ];
    }

    /**
     * Riadky cenníka, ktoré sa už nemajú preberať (pridajú sa k existujúcim).
     *
     * @param list<int> $cennikIds ID riadkov cenníka.
     */
    public function skip(array $cennikIds): void
    {
    }

    /**
     * Zapíše zmeny prepojených záznamov späť do cenníka.
     *
     * @param list<array{0:string,1:int}> $refs Dvojice tabuľka, ID.
     * @return int Počet zmenených riadkov cenníka.
     */
    public function push(array $refs): int
    {
        return 0;
    }
}
