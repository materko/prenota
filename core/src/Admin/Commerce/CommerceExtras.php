<?php

/**
 * - Doplnky obrazoviek zľavových kódov a poukážok, ktoré dodá vrstva.
 * - Predvolene nie je nastavená stránka s predajom poukážok.
 * - Vrstva prepíše metódu v podtriede a zaregistruje ju cez Kernel::bind.
 * - WordPress tu dodá trvalý odkaz stránky z nastavenia voucher_page.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Commerce;

class CommerceExtras
{
    /**
     * Adresa stránky s predajom poukážok alebo prázdny reťazec, ak stránka nie je nastavená.
     */
    public function voucherPageUrl(): string
    {
        return '';
    }
}
