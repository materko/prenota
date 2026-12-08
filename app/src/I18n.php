<?php

/**
 * - Preklad textov app mimo jadra firmy: registrácia, správa platformy a e-maily platformy.
 * - with() nastaví prekladač na dobu volania (napr. jazyk inštalácie alebo jazyk firmy pri e-maile).
 * - Bez nastaveného prekladača preloží text jadro firmy (Kernel), inak ostane anglický text.
 * - Texty sú v doméne rezervacie; wp i18n make-pot ich nájde vo funkciách Prenota\App\__ a _x.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Kernel;
use Prenota\Core\Port\Translator;
use Prenota\Core\Support\L10nTranslator;

final class I18n
{
    private static ?Translator $current = null;

    /**
     * Prekladač pre jazyk zo súborov rezervacie/languages.
     */
    public static function translator(string $locale): Translator
    {
        return new L10nTranslator(App::file('languages'), $locale, $locale);
    }

    /**
     * Zavolá funkciu s prekladačom a vráti jej výsledok; potom vráti pôvodný prekladač.
     *
     * @template T
     * @param callable():T $callback
     * @return T
     */
    public static function with(Translator $translator, callable $callback): mixed
    {
        $before        = self::$current;
        self::$current = $translator;
        try {
            return $callback();
        } finally {
            self::$current = $before;
        }
    }

    /**
     * Jazyk aktuálneho prekladača, napr. sk_SK.
     */
    public static function locale(): string
    {
        if (null !== self::$current) {
            return self::$current->locale();
        }
        return Kernel::booted() ? Kernel::instance()->translator()->locale() : 'en_US';
    }

    public static function translate(string $text, string $context = ''): string
    {
        if (null !== self::$current) {
            return self::$current->translate($text, $context);
        }
        return Kernel::booted() ? Kernel::instance()->translator()->translate($text, $context) : $text;
    }

    /**
     * Dátum v tvare jazyka (j. n. Y v slovenčine) z času v sekundách v danom pásme.
     */
    public static function date(int $ts, string $timezone = 'UTC'): string
    {
        $tz = in_array($timezone, \DateTimeZone::listIdentifiers(), true) ? $timezone : 'UTC';
        $dt = (new \DateTimeImmutable('@' . $ts))->setTimezone(new \DateTimeZone($tz));
        return $dt->format(_x('n/j/Y', 'date format', 'rezervacie'));
    }
}
