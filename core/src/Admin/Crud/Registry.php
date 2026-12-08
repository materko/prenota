<?php

/**
 * - Zoznam obrazoviek CRUD, ktoré obsluhuje jadro (trasy /admin/crud/{slug}).
 * - Sú to služby, kategórie, pracovníci, doplnky, miestnosti, otázky, blokované časy, zákazníci a štítky (Records).
 * - Ďalej zľavové kódy, ponuka poukážok, predané poukážky (CommerceScreens) a prenájmy (Records).
 * - Poradie obrazoviek je poradie položiek v menu administrácie.
 * - Obrazovky jadra nejdú cez filter rezervacie_admin_cruds, lebo filter čaká definície v tvare pluginu.
 * - Obrazovky sa zostavia pri každom volaní, aby texty boli v aktuálnom jazyku.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Crud;

use Prenota\Core\Admin\Commerce\CommerceScreens;
use Prenota\Core\Admin\Records\CatalogScreens;
use Prenota\Core\Admin\Records\CustomerScreens;
use Prenota\Core\Admin\Records\StaffScreens;
use Prenota\Core\DomainError;
use Prenota\Core\Kernel;

use function Prenota\Core\__;

final class Registry
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Všetky obrazovky jadra podľa slugu v poradí menu.
     *
     * @return array<string,Screen>
     */
    public function all(): array
    {
        $catalog   = $this->k->get(CatalogScreens::class);
        $staff     = $this->k->get(StaffScreens::class);
        $customers = $this->k->get(CustomerScreens::class);
        return [
            'rzv-services'   => $catalog->services(),
            'rzv-categories' => $catalog->categories(),
            'rzv-workers'    => $staff->workers(),
            'rzv-addons'     => $catalog->addons(),
            'rzv-resources'  => $catalog->resources(),
            'rzv-fields'     => $catalog->fields(),
            'rzv-blocked'    => $staff->blocked(),
            'rzv-customers'  => $customers->customers(),
            'rzv-tags'       => $customers->tags(),
        ] + $this->k->get(CommerceScreens::class)->all() + [
            'rzv-rentals'    => $catalog->rentals(),
        ];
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
