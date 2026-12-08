<?php

/**
 * - Strom kategórií a služieb pre editor „Služby a kategórie“: kategória → služby a podkategórie → služby.
 * - save() uloží celý strom naraz. Čo v strome chýba, sa zmaže alebo len deaktivuje.
 * - Revízia stromu (voľba rzv_tree_rev) odmietne zastarané uloženie z iného okna.
 * - Cenník a nálezy kontroly dodá vrstva cez CatalogExtras.
 */

declare(strict_types=1);

namespace Prenota\Core\Catalog;

use Prenota\Core\DomainError;
use Prenota\Core\Domain\Skills;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\CatalogRepository;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Text\Sanitize;

use function Prenota\Core\__;

final class Tree
{
    private const REV = 'rzv_tree_rev';

    public function __construct(private Kernel $k)
    {
    }

    /**
     * Celý strom.
     *
     * @return array<string,mixed> Kľúče rev, categories, uncategorized, cennik, counts, currency.
     */
    public function get(): array
    {
        $extras = $this->extras();
        $issues = $extras->issuesByService();
        $t      = $this->k->repo(Tables::class);
        $sw     = $t->pivotMap('service_worker', 'service_id', 'worker_id');
        $byCat  = [];
        foreach ($t->all('services', '1=1', 'priority DESC, name ASC, id ASC') as $s) {
            $byCat[(int) $s['category_id']][] = $this->serviceOut($s, $issues, $sw);
        }
        $cats = $t->all('categories', '1=1', 'priority DESC, name ASC, id ASC');
        $ids  = array_map('intval', array_column($cats, 'id'));
        $node = fn(array $c): array => [
            'id'         => (int) $c['id'],
            'name'       => $c['name'],
            'visible'    => (int) $c['visible'],
            'cennik_ref' => (string) $c['cennik_ref'],
            'services'   => $byCat[(int) $c['id']] ?? [],
        ];
        $top  = [];
        foreach ($cats as $c) {
            if (!$c['parent_id'] || !in_array((int) $c['parent_id'], $ids, true)) {
                $n             = $node($c);
                $n['children'] = [];
                foreach ($cats as $k) {
                    if ((int) $k['parent_id'] === (int) $c['id']) {
                        $n['children'][] = $node($k);
                    }
                }
                $top[] = $n;
            }
        }
        $orphans = [];
        foreach ($byCat as $cid => $list) {
            if (!$cid || !in_array($cid, $ids, true)) {
                $orphans = array_merge($orphans, $list);
            }
        }
        return [
            'rev'           => $this->rev(),
            'categories'    => $top,
            'uncategorized' => $orphans,
            'cennik'        => $extras->priceList(),
            'counts'        => $extras->counts(),
            'currency'      => $this->k->config()->get('currency'),
        ];
    }

    /**
     * Uloží celý strom naraz. Záznamy s id > 0 sa aktualizujú, ostatné sa vytvoria. Čo v strome chýba, sa odstráni
     * (služba s rezerváciami alebo z cenníka sa len deaktivuje).
     *
     * @param array<mixed> $tree Strom z editora.
     * @return array<string,mixed> Nový strom a kľúč notes.
     * @throws DomainError Pri neplatných údajoch (400) alebo zmenenej revízii (409).
     */
    public function save(array $tree): array
    {
        if (!isset($tree['categories']) || !is_array($tree['categories'])) {
            throw new DomainError('rzv_input', __('Invalid data.', 'rezervacie'), 400);
        }
        if ((int) ($tree['rev'] ?? 0) !== $this->rev()) {
            throw new DomainError(
                'rzv_conflict',
                __(
                    'Services were changed in the meantime by someone else (or another window, or a price list sync).'
                    . ' Reload the page - your changes were not saved.',
                    'rezervacie'
                ),
                409
            );
        }
        $extras = $this->extras();
        $repo   = $this->k->repo(CatalogRepository::class);
        $existC = $repo->categoryIds();
        $old    = [];
        foreach ($this->k->repo(Tables::class)->all('services', '1=1', 'id ASC') as $s) {
            $old[(int) $s['id']] = $s;
        }
        $price   = $extras->priceList();
        $twoWay  = $price['two_way'];
        $seenC   = [];
        $seenS   = [];
        $changed = [];
        $notes   = [];

        $saveServices = function (mixed $rows, int $catId) use ($repo, $old, &$seenS, &$changed, $twoWay): void {
            foreach (array_values((array) $rows) as $pos => $it) {
                $it   = (array) $it;
                $id   = (int) ($it['id'] ?? 0);
                $name = mb_substr(Sanitize::text((string) ($it['name'] ?? '')), 0, 190);
                if ('' === $name && !$id) {
                    continue; // Prázdny nový riadok.
                }
                $data = [
                    'category_id' => $catId ?: null,
                    'priority'    => 1000 - $pos,
                    'active'      => empty($it['active']) ? 0 : 1,
                ];
                if (isset($it['buffer'])) {
                    // Rezerva po službe – len v rezerváciách, do cenníka nejde.
                    $data['buffer_after'] = max(0, min(720, (int) $it['buffer']));
                }
                $core = [
                    'name'     => '' !== $name ? $name : __('Service', 'rezervacie'),
                    'duration' => max(0, min(1440, (int) ($it['duration'] ?? 0))),
                    'price'    => round(max(0, (float) str_replace(',', '.', (string) ($it['price'] ?? 0))), 2),
                ];
                if ($id && isset($old[$id]) && !in_array($id, $seenS, true)) {
                    $o = $old[$id];
                    // Prepojené s cenníkom: názov, cenu a trvanie možno meniť len pri obojsmernej synchronizácii.
                    if (!$o['cennik_id'] || $twoWay) {
                        $data += $core;
                        if (
                            $o['cennik_id'] && ($o['name'] !== $core['name']
                            || (int) $o['duration'] !== $core['duration']
                            || abs((float) $o['price'] - $core['price']) > 0.004)
                        ) {
                            $changed[] = ['services', $id];
                        }
                    }
                    $repo->updateService($id, $data);
                } else {
                    $id = $repo->insertService($data + $core + [
                        'kind'         => 'service',
                        'capacity'     => 1,
                        'auto_confirm' => 1,
                        'visible'      => 1,
                    ]);
                }
                $seenS[] = $id;
            }
        };

        $saveCat = function (array $c, int $parentId, int $pos) use ($repo, $existC, &$seenC): int {
            $name = mb_substr(Sanitize::text((string) ($c['name'] ?? '')), 0, 190);
            $data = [
                'name'      => '' !== $name ? $name : ($parentId
                    ? __('New subcategory', 'rezervacie')
                    : __('New category', 'rezervacie')),
                'parent_id' => $parentId ?: null,
                'priority'  => 1000 - $pos,
                'visible'   => isset($c['visible']) && !$c['visible'] ? 0 : 1,
            ];
            $id   = (int) ($c['id'] ?? 0);
            if ($id && in_array($id, $existC, true) && !in_array($id, $seenC, true)) {
                $repo->updateCategory($id, $data);
            } else {
                $id = $repo->insertCategory($data);
            }
            $seenC[] = $id;
            return $id;
        };

        foreach (array_values($tree['categories']) as $kpos => $c) {
            $c   = (array) $c;
            $cid = $saveCat($c, 0, $kpos);
            $saveServices($c['services'] ?? [], $cid);
            foreach (array_values((array) ($c['children'] ?? [])) as $ppos => $k) {
                $k   = (array) $k;
                $kid = $saveCat($k, $cid, $ppos);
                $saveServices($k['services'] ?? [], $kid);
            }
        }
        $saveServices($tree['uncategorized'] ?? [], 0);

        // Odstránené služby: bez rezervácií zmazať (riadok cenníka sa prestane preberať), inak deaktivovať.
        $skip    = [];
        $enabled = $price['enabled'];
        foreach (array_diff(array_keys($old), $seenS) as $sid) {
            $o      = $old[$sid];
            $has    = $repo->countBookingsForService($sid);
            $linked = (bool) $o['cennik_id'];
            if (!$has && $linked && $enabled) {
                $skip[] = (int) $o['cennik_id'];
                $notes[] = sprintf(
                    /* translators: %s: service name. */
                    __(
                        '"%s" is no longer synced from the price list (it stays in the price list).'
                        . ' You can restore it in Price List Link.',
                        'rezervacie'
                    ),
                    $o['name']
                );
            }
            if ($has || ($linked && !$enabled)) {
                $repo->updateService($sid, [
                    'active'      => 0,
                    'category_id' => in_array((int) $o['category_id'], $seenC, true) ? (int) $o['category_id'] : null,
                ]);
                $notes[] = sprintf(
                    /* translators: %1$s: service name, %2$s: reason it was deactivated instead of deleted. */
                    __('"%1$s" was not deleted, only deactivated (%2$s).', 'rezervacie'),
                    $o['name'],
                    $has ? __('has bookings', 'rezervacie') : __('is from the price list', 'rezervacie')
                );
            } else {
                $repo->deleteService($sid);
                $repo->deleteServicePivots($sid);
            }
        }
        foreach (array_diff($existC, $seenC) as $cid) {
            $repo->deleteCategory($cid);
        }

        if ($skip) {
            $extras->skip($skip);
        }
        $pushed = $extras->push($changed);
        if ($pushed) {
            /* translators: %d: number of rows. */
            $notes[] = sprintf(__('Changes to %d rows were written to the price list.', 'rezervacie'), $pushed);
        }
        $this->k->get(Skills::class)->rebuild();
        $this->bump();
        return $this->get() + ['notes' => $notes];
    }

    /**
     * Zvýši revíziu stromu (po každej zmene služieb mimo editora, aby editor odmietol zastarané uloženie).
     */
    public function bump(): void
    {
        $this->k->options()->set(self::REV, $this->rev() + 1);
    }

    /**
     * Aktuálna revízia stromu.
     */
    private function rev(): int
    {
        return (int) $this->k->options()->get(self::REV, 1);
    }

    private function extras(): CatalogExtras
    {
        return $this->k->get(CatalogExtras::class);
    }

    /**
     * Verejný tvar služby pre editor.
     *
     * @param array<string,mixed>  $s      Riadok služby.
     * @param array<int,mixed>     $issues Nálezy kontroly podľa ID služby.
     * @param array<int,list<int>> $sw     Mapa služba => pracovníci.
     * @return array<string,mixed>
     */
    private function serviceOut(array $s, array $issues, array $sw): array
    {
        $id = (int) $s['id'];
        return [
            'id'         => $id,
            'name'       => $s['name'],
            'duration'   => (int) $s['duration'],
            'buffer'     => (int) $s['buffer_after'],
            'price'      => (float) $s['price'],
            'price_from' => (int) $s['price_from'],
            'price_text' => (string) $s['price_text'],
            'active'     => (int) $s['active'],
            'visible'    => (int) $s['visible'],
            'kind'       => $s['kind'],
            'cennik_id'  => (int) $s['cennik_id'],
            'workers'    => count($sw[$id] ?? []),
            'issues'     => $issues[$id] ?? [],
        ];
    }
}
