<?php

/**
 * - Administrácia obrazoviek CRUD jadra (Admin\Crud\Registry) a stránky Platby pre admin-ui.
 * - GET /admin/crud/{slug} vráti zoznam s hľadaním (s) a stránkovaním (paged).
 * - GET /admin/crud/{slug}/form vráti formulár záznamu id (0 = nový).
 * - POST /admin/crud/{slug}/save prijme {id, values, stay} a vráti {id}.
 * - Chyba kontroly pred uložením je DomainError so stavom 400 a správou pre používateľa.
 * - POST /admin/crud/{slug}/delete prijme {id} a vráti {deleted: true}.
 * - POST /admin/crud/{slug}/action prijme {id, op} a vráti {done: true}.
 * - GET /admin/payments vráti platby pre stav status (PaymentsPage).
 * - Neznámy slug vráti chybu rzv_404 so stavom 404, prístup (správca) kontroluje Route::allows.
 */

declare(strict_types=1);

namespace Prenota\Core\Api;

use Prenota\Core\Admin\Commerce\PaymentsPage;
use Prenota\Core\Admin\Crud\Engine;
use Prenota\Core\Admin\Crud\Registry;
use Prenota\Core\Admin\Crud\Screen;
use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Settings\Sanitizer;

final class CrudApi
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Zoznam záznamov obrazovky.
     *
     * @return array<string,mixed>
     * @throws DomainError Pri neznámom slugu.
     */
    public function list(Request $r): array
    {
        $q = is_scalar($r->param('s')) ? $this->k->get(Sanitizer::class)->text((string) $r->param('s')) : '';
        return $this->k->get(Engine::class)->list($this->screen($r), $q, self::int($r->param('paged')));
    }

    /**
     * Formulár nového alebo existujúceho záznamu.
     *
     * @return array<string,mixed>
     * @throws DomainError Pri neznámom slugu.
     */
    public function form(Request $r): array
    {
        return $this->k->get(Engine::class)->form($this->screen($r), self::int($r->param('id')));
    }

    /**
     * Uloží záznam.
     *
     * @return array{id:int}
     * @throws DomainError Pri neznámom slugu alebo neplatných údajoch.
     */
    public function save(Request $r): array
    {
        $in     = $r->input();
        $values = is_array($in['values'] ?? null) ? $in['values'] : [];
        /** @var array<string,mixed> $values */
        return ['id' => $this->k->get(Engine::class)->save($this->screen($r), self::int($in['id'] ?? 0), $values)];
    }

    /**
     * Zmaže záznam.
     *
     * @return array{deleted:bool}
     * @throws DomainError Pri neznámom slugu.
     */
    public function delete(Request $r): array
    {
        $this->k->get(Engine::class)->delete($this->screen($r), self::int($r->input()['id'] ?? 0));
        return ['deleted' => true];
    }

    /**
     * Spustí akciu nad záznamom.
     *
     * @return array{done:bool}
     * @throws DomainError Pri neznámom slugu, akcii alebo zázname.
     */
    public function action(Request $r): array
    {
        $in = $r->input();
        $op = is_string($in['op'] ?? null) ? $in['op'] : '';
        $this->k->get(Engine::class)->action($this->screen($r), self::int($in['id'] ?? 0), $op);
        return ['done' => true];
    }

    /**
     * Platby pre stránku Platby.
     *
     * @return array<string,mixed>
     */
    public function payments(Request $r): array
    {
        $status = is_scalar($r->param('status')) ? (string) $r->param('status') : '';
        return $this->k->get(PaymentsPage::class)->data($status);
    }

    /**
     * Obrazovka podľa parametra slug z cesty.
     *
     * @throws DomainError Pri neznámom slugu.
     */
    private function screen(Request $r): Screen
    {
        $slug = $r->param('slug');
        return $this->k->get(Registry::class)->get(is_string($slug) ? $slug : '');
    }

    /**
     * Nezáporné celé číslo (ako absint).
     */
    private static function int(mixed $v): int
    {
        return is_numeric($v) ? abs((int) $v) : 0;
    }
}
