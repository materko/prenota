<?php

/**
 * - Doplnky obrazovky Nastavenia, ktoré dodá vrstva: zoznam stránok webu a poznámky pod záložkami.
 * - Predvolene nie sú žiadne stránky ani poznámky.
 * - Vrstva prepíše metódy v podtriede a zaregistruje ju cez Kernel::bind.
 * - WordPress tu dodá stránky z get_pages a poznámku o vložení formulára skratkou.
 */

declare(strict_types=1);

namespace Prenota\Core\Settings;

class SettingsExtras
{
    /**
     * Stránky webu pre polia booking_page a voucher_page: ID => názov (prvá položka je „žiadna“).
     *
     * @return array<int|string,string>
     */
    public function pages(): array
    {
        return [];
    }

    /**
     * Poznámky pod formulárom záložky: kľúč záložky => {title: čistý text, html: HTML}.
     *
     * @return array<string,array{title:string,html:string}>
     */
    public function notes(): array
    {
        return [];
    }
}
