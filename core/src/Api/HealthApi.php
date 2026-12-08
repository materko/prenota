<?php

/**
 * - Stránka Kontrola pre admin-ui: GET /admin/health vráti HealthPage::data.
 * - Rýchlu opravu trvania alebo ceny ukladá existujúca trasa POST /admin/quickfix.
 * - Prístup (správca, Route::MANAGER) kontroluje Route::allows.
 */

declare(strict_types=1);

namespace Prenota\Core\Api;

use Prenota\Core\Admin\Health\HealthPage;
use Prenota\Core\Kernel;

final class HealthApi
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Nálezy kontroly v skupinách podľa úrovne.
     *
     * @return array<string,mixed>
     */
    public function get(Request $r): array
    {
        return $this->k->get(HealthPage::class)->data();
    }
}
