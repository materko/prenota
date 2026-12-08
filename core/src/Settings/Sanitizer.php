<?php

/**
 * - Čistenie hodnôt formulára nastavení podľa typu poľa: text, textarea, email, url a farba.
 * - Predvolené metódy sú v čistom PHP a napodobňujú funkcie WordPressu s rovnakým účelom.
 * - text() a textarea() napodobňujú sanitize_text_field a sanitize_textarea_field, email() sanitize_email.
 * - url() napodobňuje esc_url_raw a hexColor() sanitize_hex_color s prázdnym reťazcom namiesto null.
 * - WordPress zaregistruje podtriedu so skutočnými funkciami cez Kernel::bind, aby výsledok ostal presne rovnaký.
 */

declare(strict_types=1);

namespace Prenota\Core\Settings;

class Sanitizer
{
    /**
     * Protokoly, ktoré url() prepustí (ako wp_allowed_protocols).
     */
    private const PROTOCOLS = [
        'http', 'https', 'ftp', 'ftps', 'mailto', 'news', 'irc', 'irc6', 'ircs', 'gopher', 'nntp', 'feed',
        'telnet', 'mms', 'rtsp', 'sms', 'svn', 'tel', 'fax', 'xmpp', 'webcal', 'urn',
    ];

    /**
     * Jeden riadok textu bez značiek HTML, zlomov riadkov a nadbytočných medzier.
     */
    public function text(string $value): string
    {
        return $this->clean($value, false);
    }

    /**
     * Viacriadkový text bez značiek HTML (zlomy riadkov ostanú).
     */
    public function textarea(string $value): string
    {
        return $this->clean($value, true);
    }

    /**
     * E-mailová adresa bez nepovolených znakov alebo prázdny reťazec, ak adresa nie je platná.
     */
    public function email(string $value): string
    {
        if (strlen($value) < 6 || !str_contains(substr($value, 1), '@')) {
            return '';
        }
        [$local, $domain] = explode('@', $value, 2);
        $local = (string) preg_replace('/[^a-zA-Z0-9!#$%&\'*+\/=?^_`{|}~\.-]/', '', $local);
        if ('' === $local) {
            return '';
        }
        $domain = trim((string) preg_replace('/\.{2,}/', '', $domain), " \t\n\r\0\x0B.");
        if ('' === $domain) {
            return '';
        }
        $subs = [];
        foreach (explode('.', $domain) as $sub) {
            $sub = (string) preg_replace('/[^a-z0-9-]+/i', '', trim($sub, " \t\n\r\0\x0B-"));
            if ('' !== $sub) {
                $subs[] = $sub;
            }
        }
        if (count($subs) < 2) {
            return '';
        }
        return $local . '@' . implode('.', $subs);
    }

    /**
     * Adresa na uloženie: bez nepovolených znakov a s povoleným protokolom, inak prázdny reťazec.
     *
     * @param list<string>|null $protocols Povolené protokoly; null znamená zoznam WordPressu.
     */
    public function url(string $value, ?array $protocols = null): string
    {
        $url = str_replace(' ', '%20', ltrim($value));
        $url = (string) preg_replace('|[^a-z0-9-~+_.?#=!&;,/:%@$\|*\'()\[\]\x80-\xff]|i', '', $url);
        if ('' === $url) {
            return '';
        }
        if (0 !== stripos($url, 'mailto:')) {
            do {
                $before = $url;
                $url    = str_ireplace(['%0d', '%0a'], '', $url);
            } while ($before !== $url);
        }
        $url = str_replace(';//', '://', $url);
        if (!str_contains($url, ':') && !in_array($url[0], ['/', '#', '?'], true)) {
            if (!preg_match('/^[a-z0-9-]+?\.php/i', $url)) {
                $url = 'http://' . $url;
            }
        }
        if ('/' === $url[0]) {
            return $url;
        }
        $allowed = $protocols ?? self::PROTOCOLS;
        if (preg_match('/^([^:\/?#]+):/', $url, $m) && !in_array(strtolower($m[1]), $allowed, true)) {
            return '';
        }
        return $url;
    }

    /**
     * Farba v tvare #rgb alebo #rrggbb, inak prázdny reťazec.
     */
    public function hexColor(string $value): string
    {
        return preg_match('|^#([A-Fa-f0-9]{3}){1,2}$|', $value) ? $value : '';
    }

    /**
     * Spoločné čistenie textu (postup sanitize_text_field).
     */
    private function clean(string $value, bool $keepNewlines): string
    {
        if (!preg_match('//u', $value)) {
            return '';
        }
        if (str_contains($value, '<')) {
            $value = (string) preg_replace_callback(
                '%<[^>]*?((?=<)|>|$)%',
                fn(array $m): string => str_contains($m[0], '>')
                    ? $m[0]
                    : htmlspecialchars($m[0], ENT_QUOTES, 'UTF-8', false),
                $value
            );
            $value = (string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $value);
            $value = trim(strip_tags($value));
            $value = str_replace("<\n", "&lt;\n", $value);
        }
        if (!$keepNewlines) {
            $value = (string) preg_replace('/[\r\n\t ]+/', ' ', $value);
        }
        $value = trim($value);
        $found = false;
        while (preg_match('/%[a-f0-9]{2}/i', $value, $m)) {
            $value = str_replace($m[0], '', $value);
            $found = true;
        }
        return $found ? trim((string) preg_replace('/ +/', ' ', $value)) : $value;
    }
}
