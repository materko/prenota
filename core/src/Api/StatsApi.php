<?php

/**
 * - Administrácia štatistík pre admin-ui: GET /admin/stats s parametrami preset, from a to.
 * - Odpoveď je jeden dokument StatsPage::data so všetkými textami, číslami a odkazmi stránky.
 * - Prístup (správca, Route::MANAGER) kontroluje Route::allows.
 */

declare(strict_types=1);

namespace Prenota\Core\Api;

use Prenota\Core\Admin\Stats\StatsPage;
use Prenota\Core\Kernel;

final class StatsApi
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Štatistiky obdobia z parametrov preset, from a to.
     *
     * @return array<string,mixed>
     */
    public function get(Request $r): array
    {
        return $this->k->get(StatsPage::class)->data(
            self::str($r->param('preset')),
            self::str($r->param('from')),
            self::str($r->param('to'))
        );
    }

    /**
     * Parameter ako reťazec; pole alebo chýbajúci parameter je prázdny reťazec.
     */
    private static function str(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }
}
