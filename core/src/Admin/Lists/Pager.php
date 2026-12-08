<?php

/**
 * - Odkazy stránkovania zoznamu v poradí a s pravidlami paginate_links WordPressu.
 * - Okolo aktuálnej strany sú dve strany, na začiatku a na konci jedna, medzery sú bodky.
 * - Odkaz na predchádzajúcu stranu je od strany 2, na ďalšiu stranu do predposlednej strany.
 * - Aktuálna strana za poslednou stranou sa neopraví (rovnako ako vo WordPresse).
 * - Adresu odkazu doplní admin-ui: aktuálna adresa s parametrom paged.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Lists;

final class Pager
{
    private const END = 1;
    private const MID = 2;

    /**
     * Položky stránkovania alebo prázdny zoznam pre menej ako dve strany.
     *
     * - kind: prev, page, current, dots alebo next.
     * - page: číslo strany odkazu (null pri bodkách).
     * - text: text položky.
     *
     * @param array{0:string,1:string} $texts Texty odkazov na predchádzajúcu a ďalšiu stranu.
     * @return list<array{kind:string,page:int|null,text:string}>
     */
    public static function links(int $current, int $total, array $texts): array
    {
        if ($total < 2) {
            return [];
        }
        $out = [];
        if ($current > 1) {
            $out[] = ['kind' => 'prev', 'page' => $current - 1, 'text' => $texts[0]];
        }
        $dots = false;
        for ($n = 1; $n <= $total; $n++) {
            if ($n === $current) {
                $out[] = ['kind' => 'current', 'page' => $n, 'text' => (string) $n];
                $dots  = true;
            } elseif (
                $n <= self::END
                || ($n >= $current - self::MID && $n <= $current + self::MID)
                || $n > $total - self::END
            ) {
                $out[] = ['kind' => 'page', 'page' => $n, 'text' => (string) $n];
                $dots  = true;
            } elseif ($dots) {
                $out[] = ['kind' => 'dots', 'page' => null, 'text' => '…'];
                $dots  = false;
            }
        }
        if ($current < $total) {
            $out[] = ['kind' => 'next', 'page' => $current + 1, 'text' => $texts[1]];
        }
        return $out;
    }
}
