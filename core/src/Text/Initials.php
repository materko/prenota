<?php

/**
 * - Iniciály mena do kruhu (logo firmy v hlavičke verejnej stránky a v menu administrácie).
 * - Berie prvé písmená prvých dvoch slov a dá ich veľkými písmenami; oddeľovače sú medzery a znaky - – . , & +.
 */

declare(strict_types=1);

namespace Prenota\Core\Text;

final class Initials
{
    /**
     * Iniciály mena ('' pri prázdnom mene).
     */
    public static function of(string $name): string
    {
        $words = preg_split('/[\s\-–.,&+]+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out   = '';
        foreach (array_slice($words, 0, 2) as $w) {
            $out .= mb_substr($w, 0, 1, 'UTF-8');
        }
        return mb_strtoupper($out, 'UTF-8');
    }
}
