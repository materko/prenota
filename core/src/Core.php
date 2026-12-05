<?php

/**
 * - Základné údaje o jadre Prenota.
 * - Jadro nepoužíva žiadnu funkciu WordPressu, Gravu ani iného frameworku.
 * - Plán prestavby je v JADRO-PLAN.md v koreni repozitára.
 */

declare(strict_types=1);

namespace Prenota\Core;

final class Core
{
    /**
     * Verzia jadra. Zvyšuje sa spolu s verziou pluginu.
     */
    public const VERSION = '0.6.0';

    /**
     * Najnižšia podporovaná verzia PHP.
     */
    public const MIN_PHP = '8.0.0';

    /**
     * Zistí, či beží podporovaná verzia PHP.
     */
    public static function supported(string $php = PHP_VERSION): bool
    {
        return version_compare($php, self::MIN_PHP, '>=');
    }
}
