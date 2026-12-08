<?php

/**
 * - Administrácia katalógu: strom kategórií a služieb pre editor „Služby a kategórie“.
 * - Prístup k trase (správca) kontroluje Route::allows.
 */

declare(strict_types=1);

namespace Prenota\Core\Api;

use Prenota\Core\Catalog\Tree;
use Prenota\Core\DomainError;
use Prenota\Core\Kernel;

final class CatalogApi
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Celý strom s revíziou.
     *
     * @return array<string,mixed>
     */
    public function tree(Request $r): array
    {
        return $this->k->get(Tree::class)->get();
    }

    /**
     * Uloží celý strom a vráti nový (s kľúčom notes).
     *
     * @return array<string,mixed>
     * @throws DomainError Pri neplatných údajoch (400) alebo zmenenej revízii (409).
     */
    public function saveTree(Request $r): array
    {
        return $this->k->get(Tree::class)->save($r->input());
    }
}
