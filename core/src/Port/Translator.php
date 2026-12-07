<?php

/**
 * - Port pre preklad textov jadra (doména rezervacie).
 * - Jadro volá funkcie z functions.php, ktoré použijú tento port.
 */

declare(strict_types=1);

namespace Prenota\Core\Port;

interface Translator
{
    /**
     * Preloží text, voliteľne s kontextom.
     */
    public function translate(string $text, string $context = ''): string;

    /**
     * Preloží text s tvarom podľa čísla.
     */
    public function plural(string $single, string $plural, int $number, string $context = ''): string;

    /**
     * Aktuálny jazyk textov, napr. sk_SK.
     */
    public function locale(): string;

    /**
     * Jazyk webu (nastavenie prevádzky), napr. sk_SK.
     */
    public function siteLocale(): string;

    /**
     * Spustí $callback s textami v danom jazyku a potom vráti pôvodný jazyk.
     *
     * @param string   $locale   Jazyk; prázdny = bez zmeny.
     * @param callable $callback Funkcia bez argumentov.
     * @return mixed Výsledok $callback.
     */
    public function withLocale(string $locale, callable $callback): mixed;
}
