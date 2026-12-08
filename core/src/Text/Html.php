<?php

/**
 * - Escapovanie textu do HTML rovnako ako esc_html a esc_attr vo WordPresse.
 * - Platné entity (&amp;, &#39;) sa druhýkrát neescapujú. Neplatné UTF-8 dá prázdny reťazec.
 * - url() čistí adresu rovnako ako esc_url. Povolené schémy: http, https, mailto, tel a relatívne adresy.
 * - js() pripraví text do reťazca JS v úvodzovkách v atribúte HTML rovnako ako esc_js.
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

    /**
     * Text do reťazca JS v atribúte HTML (esc_js): entity HTML, spätné lomky pred úvodzovkami, nový riadok ako \n.
     */
    public static function js(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            return '';
        }
        $s = htmlspecialchars($text, ENT_COMPAT, 'UTF-8', false);
        $s = (string) preg_replace('/&#(x)?0*(?(1)27|39);?/i', "'", stripslashes($s));
        return str_replace("\n", '\\n', addslashes(str_replace("\r", '', $s)));
    }

    /**
     * Adresa do atribútu href/src (esc_url). Povolené schémy: http, https, mailto, tel; inak prázdny reťazec.
     * Relatívna adresa (začína /, # alebo ?) ostáva bez schémy.
     */
    public static function url(string $url): string
    {
        if ('' === $url) {
            return '';
        }
        $url = str_replace(' ', '%20', ltrim($url));
        $url = (string) preg_replace('/[^a-z0-9\-~+_.?#=!&;,\/:%@$|*\'()\[\]\x80-\xff]/i', '', $url);
        if ('' === $url) {
            return '';
        }
        do {
            $before = $url;
            $url    = str_replace(['%0d', '%0a', '%0D', '%0A'], '', $url);
        } while ($before !== $url);
        $url = str_replace(';//', '://', $url);
        if (
            false === strpos($url, ':')
            && !in_array($url[0], ['/', '#', '?'], true)
            && !preg_match('/^[a-z0-9-]+?\.php/i', $url)
        ) {
            $url = 'http://' . $url;
        }
        if (
            preg_match('/^([a-zA-Z][a-zA-Z0-9+.\-]*):/', $url, $m)
            && !in_array(strtolower($m[1]), ['http', 'https', 'mailto', 'tel'], true)
        ) {
            return '';
        }
        $url = str_replace('&amp;', '&#038;', $url);
        $url = (string) preg_replace('/&(?!#?[0-9a-zA-Z]+;)/', '&#038;', $url);
        return str_replace("'", '&#039;', $url);
    }
}
