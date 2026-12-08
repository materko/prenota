<?php

/**
 * - Zoznam obrazoviek CRUD, ktoré obsluhuje jadro (trasy /admin/crud/{slug}).
 * - Teraz sú to len obrazovky zľavových kódov, ponuky poukážok a predaných poukážok (CommerceScreens).
 * - Ostatné obrazovky CRUD má zatiaľ starý Crud pluginu a filter rezervacie_admin_cruds.
 * - Obrazovky jadra nejdú cez filter rezervacie_admin_cruds, lebo filter čaká definície v tvare pluginu.
 * - Obrazovky sa zostavia pri každom volaní, aby texty boli v aktuálnom jazyku.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Crud;

use Prenota\Core\Admin\Commerce\CommerceScreens;
use Prenota\Core\DomainError;
use Prenota\Core\Kernel;

use function Prenota\Core\__;

final class Registry
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Všetky obrazovky jadra podľa slugu.
     *
     * @return array<string,Screen>
     */
    public function all(): array
    {
        return $this->k->get(CommerceScreens::class)->all();
    }

    /**
     * Obrazovka podľa slugu.
     *
     * @throws DomainError Pri neznámom slugu (404).
     */
    public function get(string $slug): Screen
    {
        $all = $this->all();
        if (!isset($all[$slug])) {
            throw new DomainError('rzv_404', __('Does not exist.', 'rezervacie'), 404);
        }
        return $all[$slug];
    }
}
