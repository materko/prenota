<?php

/**
 * - Doplnky zoznamov administrácie, ktoré dodá vrstva: adresa exportu CSV a texty stránkovania.
 * - Predvolene adresa exportu nie je a admin-ui stiahne CSV cez trasu GET /admin/export.
 * - Predvolené texty stránkovania sú anglické.
 * - Vrstva prepíše metódy v podtriede a zaregistruje ju cez Kernel::bind.
 * - WordPress tu dodá odkaz admin-post s nonce a texty stránkovania z prekladu WordPressu.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Lists;

class ListsExtras
{
    /**
     * Adresa na stiahnutie CSV s parametrami $query (what a filtre) alebo prázdny reťazec.
     *
     * @param array<string,string|int> $query Parametre exportu v poradí odkazu.
     */
    public function exportUrl(array $query): string
    {
        return '';
    }

    /**
     * Texty odkazov na predchádzajúcu a ďalšiu stranu.
     *
     * @return array{0:string,1:string}
     */
    public function pager(): array
    {
        return ['« Previous', 'Next »'];
    }
}
