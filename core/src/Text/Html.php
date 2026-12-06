<?php

/**
 * - Escapovanie textu do HTML rovnako ako esc_html a esc_attr vo WordPresse.
 * - Platné entity (&amp;, &#39;) sa druhýkrát neescapujú. Neplatné UTF-8 dá prázdny reťazec.
 */

declare(strict_types=1);

namespace Prenota\Core\Text;

final class Html
{
    /**
     * Text do obsahu HTML (esc_html).
     */
    public static function esc(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            return '';
        }
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8', false);
    }

    /**
     * Text do atribútu HTML (esc_attr).
     */
    public static function attr(string $text): string
    {
        return self::esc($text);
    }
}
