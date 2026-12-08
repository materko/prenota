<?php

/**
 * - Skratka firmy (slug) je subdoména a meno priečinka údajov firmy.
 * - Platný slug má 2 až 31 znakov a-z, 0-9 a pomlčku a začína písmenom alebo číslicou.
 * - Slug bez lomky a bodky nedovolí cestu mimo priečinka data/tenants/.
 * - Predpona tabuliek MySQL je t_<slug s podčiarkovníkmi>_rzv_; najdlhší názov tabuľky má najviac 64 znakov.
 */

declare(strict_types=1);

namespace Prenota\App;

final class Slug
{
    public const PATTERN = '/^[a-z0-9][a-z0-9-]{1,30}$/D';

    /**
     * Slová, ktoré nie sú skratkou firmy (subdomény platformy).
     */
    public const RESERVED = [
        'www', 'api', 'admin', 'app', 'mail', 'smtp', 'static', 'assets', 'cdn', 'status',
        'signup', 'login', 'billing', 'help', 'support', 'docs', 'blog', 'prenota', 'platform', 'root',
        'webmail', 'imap', 'pop', 'pop3', 'ns1', 'ns2', 'mx', 'autodiscover', 'autoconfig', 'dev', 'staging',
    ];

    /**
     * Či je reťazec platný slug.
     */
    public static function valid(string $slug): bool
    {
        return 1 === preg_match(self::PATTERN, $slug) && !in_array($slug, self::RESERVED, true);
    }

    /**
     * Overený slug.
     *
     * @throws \InvalidArgumentException Pri neplatnom slugu.
     */
    public static function check(string $slug): string
    {
        if (!self::valid($slug)) {
            throw new \InvalidArgumentException(
                'Invalid tenant slug: use 2-31 characters a-z, 0-9 and "-", starting with a letter or digit.'
            );
        }
        return $slug;
    }

    /**
     * Predpona tabuliek firmy v MySQL, napr. t_moj_salon_rzv_.
     */
    public static function mysqlPrefix(string $slug): string
    {
        return 't_' . str_replace('-', '_', self::check($slug)) . '_rzv_';
    }
}
