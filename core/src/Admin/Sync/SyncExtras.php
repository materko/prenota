<?php

/**
 * - Doplnky synchronizácie kalendárov, ktoré dodá vrstva: návratová adresa prihlásenia Google.
 * - Predvolene návratová adresa nie je a pripojenie Google sa preto nedá dokončiť.
 * - Vrstva prepíše metódu v podtriede a zaregistruje ju cez Kernel::bind.
 * - WordPress tu dodá koncový bod admin-post rezervacie_google_oauth, ktorý ostal vo WordPresse.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Sync;

class SyncExtras
{
    /**
     * Adresa, na ktorú Google vráti správcu po udelení súhlasu.
     */
    public function redirectUri(): string
    {
        return '';
    }
}
