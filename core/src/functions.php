<?php

/**
 * - Funkcie prekladu pre jadro s rovnakým menom ako vo WordPresse.
 * - Súbor jadra ich musí importovať (use function Prenota\Core\__;), inak PHP zavolá globálnu funkciu.
 * - wp i18n make-pot ich nájde podľa mena. Druhý argument je vždy doména 'rezervacie'.
 * - Bez zostaveného jadra vrátia pôvodný text v angličtine.
 */

declare(strict_types=1);

namespace Prenota\Core;

if (!function_exists(__NAMESPACE__ . '\\__')) {
    /**
     * Preloží text.
     */
    function __(string $text, string $domain = 'rezervacie'): string
    {
        return Kernel::booted() ? Kernel::instance()->translator()->translate($text) : $text;
    }

    /**
     * Preloží text s kontextom.
     */
    function _x(string $text, string $context, string $domain = 'rezervacie'): string
    {
        return Kernel::booted() ? Kernel::instance()->translator()->translate($text, $context) : $text;
    }

    /**
     * Preloží text s tvarom podľa čísla.
     */
    function _n(string $single, string $plural, int $number, string $domain = 'rezervacie'): string
    {
        if (Kernel::booted()) {
            return Kernel::instance()->translator()->plural($single, $plural, $number);
        }
        return 1 === $number ? $single : $plural;
    }

    /**
     * Preloží text s tvarom podľa čísla a s kontextom.
     */
    function _nx(string $single, string $plural, int $number, string $context, string $domain = 'rezervacie'): string
    {
        if (Kernel::booted()) {
            return Kernel::instance()->translator()->plural($single, $plural, $number, $context);
        }
        return 1 === $number ? $single : $plural;
    }
}
