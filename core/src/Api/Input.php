<?php

/**
 * - Pomocné prevody vstupu trás API.
 */

declare(strict_types=1);

namespace Prenota\Core\Api;

final class Input
{
    /**
     * Zoznam ID (pole alebo reťazec oddelený čiarkami) ako celé čísla bez núl.
     * Kľúče poľa ostávajú ako pri array_filter.
     *
     * @return array<int,int>
     */
    public static function ids(mixed $v): array
    {
        if (is_array($v)) {
            return array_filter(array_map('intval', $v));
        }
        return array_filter(array_map('intval', explode(',', is_scalar($v) ? (string) $v : '')));
    }
}
