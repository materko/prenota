<?php

/**
 * - Čistenie vstupu rovnako ako funkcie WordPressu (sanitize_text_field, is_email a ďalšie).
 * - Výsledky overuje test proti hodnotám z WordPressu (fixtures/text.json).
 */

declare(strict_types=1);

namespace Prenota\Core\Text;

final class Sanitize
{
    private const EMAIL_LOCAL = '/^[a-zA-Z0-9!#$%&\'*+\/=?^_`{|}~\.-]+$/';
    private const EMAIL_LOCAL_BAD = '/[^a-zA-Z0-9!#$%&\'*+\/=?^_`{|}~\.-]/';
    private const TRIM = " \t\n\r\0\x0B";

    /**
     * Jednoriadkový text bez HTML (sanitize_text_field).
     */
    public static function text(string $s): string
    {
        return self::fields($s, false);
    }

    /**
     * Viacriadkový text bez HTML (sanitize_textarea_field).
     */
    public static function textarea(string $s): string
    {
        return self::fields($s, true);
    }

    /**
     * Text bez značiek HTML (wp_strip_all_tags).
     */
    public static function stripTags(string $s, bool $removeBreaks = false): string
    {
        $s = (string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $s);
        $s = strip_tags($s);
        if ($removeBreaks) {
            $s = (string) preg_replace('/[\r\n\t ]+/', ' ', $s);
        }
        return trim($s);
    }

    /**
     * Kľúč: malé písmená, číslice, _ a - (sanitize_key).
     */
    public static function key(string $key): string
    {
        return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($key));
    }

    /**
     * Farba #abc alebo #aabbcc; prázdny vstup = '', neplatná farba = null (sanitize_hex_color).
     */
    public static function hexColor(string $color): ?string
    {
        if ('' === $color) {
            return '';
        }
        return preg_match('|^#([A-Fa-f0-9]{3}){1,2}$|', $color) ? $color : null;
    }

    /**
     * Platná adresa e-mailu alebo false (is_email).
     */
    public static function isEmail(string $email): string|false
    {
        if (strlen($email) < 6 || false === strpos($email, '@', 1)) {
            return false;
        }
        [$local, $domain] = explode('@', $email, 2);
        if (!preg_match(self::EMAIL_LOCAL, $local) || preg_match('/\.{2,}/', $domain)) {
            return false;
        }
        if (trim($domain, self::TRIM . '.') !== $domain) {
            return false;
        }
        $subs = explode('.', $domain);
        if (count($subs) < 2) {
            return false;
        }
        foreach ($subs as $sub) {
            if (trim($sub, self::TRIM . '-') !== $sub || !preg_match('/^[a-z0-9-]+$/i', $sub)) {
                return false;
            }
        }
        return $email;
    }

    /**
     * Adresa e-mailu bez nepovolených znakov alebo '' (sanitize_email).
     */
    public static function email(string $email): string
    {
        if (strlen($email) < 6 || false === strpos($email, '@', 1)) {
            return '';
        }
        [$local, $domain] = explode('@', $email, 2);
        $local = (string) preg_replace(self::EMAIL_LOCAL_BAD, '', $local);
        if ('' === $local) {
            return '';
        }
        $domain = trim((string) preg_replace('/\.{2,}/', '', $domain), self::TRIM . '.');
        if ('' === $domain) {
            return '';
        }
        $subs = [];
        foreach (explode('.', $domain) as $sub) {
            $sub = (string) preg_replace('/[^a-z0-9-]+/i', '', trim($sub, self::TRIM . '-'));
            if ('' !== $sub) {
                $subs[] = $sub;
            }
        }
        return count($subs) < 2 ? '' : $local . '@' . implode('.', $subs);
    }

    /**
     * Spoločný postup sanitize_text_field a sanitize_textarea_field.
     */
    private static function fields(string $s, bool $keepNewlines): string
    {
        if (!mb_check_encoding($s, 'UTF-8')) {
            return '';
        }
        if (str_contains($s, '<')) {
            $s = (string) preg_replace_callback(
                '%<[^>]*?((?=<)|>|$)%',
                static fn (array $m): string => str_contains($m[0], '>') ? $m[0] : Html::esc($m[0]),
                $s
            );
            $s = self::stripTags($s);
            $s = str_replace("<\n", "&lt;\n", $s);
        }
        if (!$keepNewlines) {
            $s = (string) preg_replace('/[\r\n\t ]+/', ' ', $s);
        }
        $s     = trim($s);
        $found = false;
        while (preg_match('/%[a-f0-9]{2}/i', $s, $m)) {
            $s     = str_replace($m[0], '', $s);
            $found = true;
        }
        if ($found) {
            $s = trim((string) preg_replace('/ +/', ' ', $s));
        }
        return $s;
    }
}
