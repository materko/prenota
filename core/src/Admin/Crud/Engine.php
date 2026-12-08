<?php

/**
 * - Všeobecný CRUD obrazoviek administrácie nad tabuľkou jadra (zoznam, formulár, uloženie, zmazanie, akcie).
 * - Robí to isté ako Crud pluginu, výsledok však vracia ako dáta pre admin-ui (trasy /admin/crud/{slug}).
 * - Zoznam má hľadanie a stránkovanie cez AdminListRepository, bunky a akcie riadkov dodá obrazovka (Screen).
 * - Formulár vráti popis polí, hodnoty (aj väzby a predvolené hodnoty), HTML polí typu html a HTML pod formulárom.
 * - Uloženie očistí polia podľa typu (Fields), zavolá beforeSave, uloží riadok, väzby a zavolá afterSave.
 * - Chyba z beforeSave je DomainError so správou pre používateľa.
 * - Zmazanie zmaže riadok aj väzby a zavolá afterDelete.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Crud;

use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\AdminListRepository;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Text\Html;

use function Prenota\Core\__;

final class Engine
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Zoznam záznamov: nadpis, stĺpce, riadky s bunkami a akciami, počet a stránkovanie.
     *
     * @return array<string,mixed>
     */
    public function list(Screen $s, string $q, int $page): array
    {
        $per   = max(1, $s->perPage);
        $page  = max(1, $page);
        $repo  = $this->k->repo(AdminListRepository::class);
        $rows  = $repo->rows($s->table, $s->where, [], $s->order, $s->search, $q, $per, ($page - 1) * $per);
        $total = $repo->count($s->table, $s->where, [], $s->search, $q);
        $out   = [];
        foreach ($rows as $r) {
            $cells = [];
            foreach ($s->columns as $key => $col) {
                if (is_array($col) && isset($col[1])) {
                    $cells[] = ($col[1])($r);
                    continue;
                }
                $v       = $r[$key] ?? '';
                $cells[] = Html::esc(is_scalar($v) ? (string) $v : '');
            }
            $out[] = [
                'id'      => is_numeric($r['id'] ?? null) ? (int) $r['id'] : 0,
                'cells'   => $cells,
                'actions' => $s->rowActions ? ($s->rowActions)($r) : [],
            ];
        }
        return [
            'slug'        => $s->slug,
            'title'       => $s->title,
            'singular'    => $s->singular,
            'can_add'     => $s->canAdd,
            'search'      => [] !== $s->search,
            'q'           => $q,
            'intro'       => $s->intro,
            'header_html' => $s->headerHtml ? ($s->headerHtml)() : '',
            'columns'     => array_values(array_map(fn ($c): string => is_array($c) ? $c[0] : $c, $s->columns)),
            'rows'        => $out,
            'total'       => $total,
            'page'        => $page,
            'pages'       => (int) ceil($total / $per),
        ];
    }

    /**
     * Formulár nového (ID 0) alebo existujúceho záznamu.
     *
     * @return array<string,mixed>
     */
    public function form(Screen $s, int $id): array
    {
        $row = $id ? $this->k->repo(Tables::class)->row($s->table, $id) : [];
        /* translators: %s: record type, e.g. Staff member */
        $title = $id ? __('Edit: %s', 'rezervacie') : __('Add: %s', 'rezervacie');
        $out   = [
            'slug'       => $s->slug,
            'title'      => sprintf($title, $s->singular),
            'not_found'  => null === $row,
            'fields'     => [],
            'values'     => new \stdClass(),
            'html'       => new \stdClass(),
            'form_after' => '',
        ];
        if (null === $row) {
            return $out;
        }
        $fields = $this->k->get(Fields::class);
        $values = [];
        $html   = [];
        foreach ($s->fields as $f) {
            $key = Fields::key($f);
            if ('html' === Fields::type($f)) {
                $cb         = $f['html'] ?? null;
                $html[$key] = $cb instanceof \Closure ? (string) $cb($row) : '';
            } else {
                $values[$key] = $fields->value($f, $row);
            }
            $out['fields'][] = $fields->meta($f);
        }
        $out['values']     = $values ?: new \stdClass();
        $out['html']       = $html ?: new \stdClass();
        $out['form_after'] = $s->formAfter ? ($s->formAfter)($row) : '';
        return $out;
    }

    /**
     * Uloží záznam z odoslaných hodnôt (tvar $_POST['f'] starého formulára) a vráti jeho ID.
     *
     * @param array<string,mixed> $in Odoslané hodnoty podľa kľúča poľa.
     * @throws DomainError Keď beforeSave údaje odmietne.
     */
    public function save(Screen $s, int $id, array $in): int
    {
        $fields = $this->k->get(Fields::class);
        $data   = [];
        $pivots = [];
        foreach ($s->fields as $f) {
            if (!Fields::stored($f)) {
                continue;
            }
            $key   = Fields::key($f);
            $v     = $fields->sanitize($f, $in[$key] ?? null);
            $pivot = Fields::pivot($f);
            if ($pivot) {
                $pivots[] = [$pivot, (array) $v];
                continue;
            }
            $data[$key] = $v;
        }
        if ($s->beforeSave) {
            $data = ($s->beforeSave)($data, $id, $in);
        }
        /** @var array<string,scalar|null> $data */
        $id = $this->k->repo(AdminListRepository::class)->save($s->table, $data, $id);
        foreach ($pivots as [[$table, $key, $other], $ids]) {
            $this->k->repo(Tables::class)->setPivot($table, $key, $id, $other, $ids);
        }
        if ($s->afterSave) {
            ($s->afterSave)($id, $data, $in);
        }
        return $id;
    }

    /**
     * Zmaže záznam a jeho väzby.
     */
    public function delete(Screen $s, int $id): void
    {
        $repo = $this->k->repo(AdminListRepository::class);
        $repo->delete($s->table, ['id' => $id]);
        foreach ($s->fields as $f) {
            $pivot = Fields::pivot($f);
            if ($pivot) {
                $repo->delete($pivot[0], [$pivot[1] => $id]);
            }
        }
        if ($s->afterDelete) {
            ($s->afterDelete)($id);
        }
    }

    /**
     * Spustí akciu op nad existujúcim záznamom.
     *
     * @throws DomainError Pri neznámej akcii (400) alebo neexistujúcom zázname (404).
     */
    public function action(Screen $s, int $id, string $op): void
    {
        if (!isset($s->actions[$op])) {
            throw new DomainError('rzv_input', __('Invalid request.', 'rezervacie'), 400);
        }
        if (!$id || !$this->k->repo(Tables::class)->row($s->table, $id)) {
            throw new DomainError('rzv_404', __('Does not exist.', 'rezervacie'), 404);
        }
        ($s->actions[$op])($id);
    }
}
