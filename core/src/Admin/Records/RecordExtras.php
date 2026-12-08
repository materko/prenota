<?php

/**
 * - Doplnky obrazoviek služieb, pracovníkov a zákazníkov, ktoré dodá vrstva.
 * - Predvolene nie sú používatelia na priradenie pracovníka, odkaz na odpojenie od cenníka ani export zákazníkov.
 * - Predvolene žiadna položka cenníka nemá trvanie.
 * - Predvolený popis poľa používateľa pracovníka je text WordPressu.
 * - Vrstva prepíše metódy v podtriede a zaregistruje ju cez Kernel::bind.
 * - WordPress tu dodá používateľov WordPressu, odkazy admin-post s nonce a položky pluginu Listino.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Records;

use function Prenota\Core\__;

class RecordExtras
{
    /**
     * Popis poľa používateľa vo formulári pracovníka (vrstva bez WordPressu ho môže nahradiť).
     */
    public function userLabel(): string
    {
        return __('WordPress user', 'rezervacie');
    }

    /**
     * Používatelia na priradenie k pracovníkovi: ID => „meno (e-mail)“.
     *
     * @return array<int,string>
     */
    public function users(): array
    {
        return [];
    }

    /**
     * Adresa, ktorá odpojí službu alebo doplnok od cenníka, alebo prázdny reťazec.
     *
     * @param string $table Tabuľka: services alebo addons.
     */
    public function unlinkUrl(string $table, int $id): string
    {
        return '';
    }

    /**
     * Či má položka cenníka vyplnené trvanie (vtedy sa trvanie prepojeného záznamu nemení).
     */
    public function priceListDuration(int $cennikId): bool
    {
        return false;
    }

    /**
     * Adresa exportu zákazníkov do CSV alebo prázdny reťazec.
     */
    public function customersExportUrl(): string
    {
        return '';
    }
}
