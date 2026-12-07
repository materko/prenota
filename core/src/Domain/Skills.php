<?php

/**
 * - Čo ktorý pracovník robí – pravidlá (všetko / len vybrané / všetko okrem) nad kategóriami a službami.
 * - Pravidlá sa prepočítavajú do väzby služba–pracovník, z ktorej číta zvyšok systému.
 * - Režimy pracovníka: manual (ručne zaškrtnuté), all (všetko), allow (whitelist), deny (blacklist).
 */

declare(strict_types=1);

namespace Prenota\Core\Domain;

use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\SkillRepository;
use Prenota\Core\Storage\Repository\Tables;

use function Prenota\Core\__;

final class Skills
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Popisy hodnôt (MODES) v jazyku používateľa.
     *
     * @return array<string,string>
     */
    public function modes(): array
    {
        return [
            'all'    => __('Does all services (including new ones)', 'rezervacie'),
            'allow'  => __('Does only selected categories and services', 'rezervacie'),
            'deny'   => __('Does everything except the selected ones', 'rezervacie'),
            'manual' => __('Manually – tick individual services', 'rezervacie'),
        ];
    }

    /**
     * Pravidlá pracovníka.
     *
     * @return array{cat:list<int>,svc:list<int>} ID kategórií a služieb.
     */
    public function rules(int $workerId): array
    {
        $out = [
            'cat' => [],
            'svc' => [],
        ];
        foreach ($this->k->repo(SkillRepository::class)->rulesFor($workerId) as $r) {
            if (isset($out[$r['kind']])) {
                $out[$r['kind']][] = (int) $r['ref_id'];
            }
        }
        return $out;
    }

    /**
     * Uloží pravidlá pracovníka.
     *
     * @param array<mixed> $cats ID kategórií.
     * @param array<mixed> $svcs ID služieb.
     */
    public function setRules(int $workerId, array $cats, array $svcs): void
    {
        $this->k->repo(SkillRepository::class)->setRules($workerId, $cats, $svcs);
    }

    /**
     * Prepočíta väzby služba–pracovník pre pracovníkov s pravidlami (nie ručný režim).
     *
     * Volá sa po uložení pracovníka, služby, kategórie, stromu aj po synchronizácii s cenníkom.
     */
    public function rebuild(): void
    {
        $t        = $this->k->repo(Tables::class);
        $services = $t->all('services', "kind = 'service'", 'id ASC');
        $parent   = [];
        foreach ($t->all('categories', '1=1', 'id ASC') as $c) {
            $parent[(int) $c['id']] = (int) $c['parent_id'];
        }
        foreach ($t->all('workers', "skill_mode <> 'manual'", 'id ASC') as $w) {
            $rules = $this->rules((int) $w['id']);
            $ids   = [];
            foreach ($services as $s) {
                $cat    = (int) $s['category_id'];
                $listed = in_array((int) $s['id'], $rules['svc'], true)
                    || ($cat && in_array($cat, $rules['cat'], true))
                    || ($cat && !empty($parent[$cat]) && in_array($parent[$cat], $rules['cat'], true));
                $does   = 'all' === $w['skill_mode'] || ('allow' === $w['skill_mode'] ? $listed : !$listed);
                if ($does) {
                    $ids[] = (int) $s['id'];
                }
            }
            $t->setPivot('service_worker', 'worker_id', (int) $w['id'], 'service_id', $ids);
        }
    }

    /**
     * Krátky popis toho, čo pracovník robí (do zoznamu pracovníkov).
     *
     * @param array<string,mixed> $w Riadok pracovníka.
     * @return string Popis (neescapovaný text).
     */
    public function describe(array $w): string
    {
        $n = count($this->k->repo(Tables::class)->pivot('service_worker', 'worker_id', (int) $w['id'], 'service_id'));
        switch ($w['skill_mode'] ?? 'manual') {
            case 'all':
                /* translators: %d: number of services. */
                return sprintf(__('everything (%d)', 'rezervacie'), $n);
            case 'allow':
                /* translators: %d: number of services. */
                return sprintf(__('only selected (%d)', 'rezervacie'), $n);
            case 'deny':
                /* translators: %d: number of services. */
                return sprintf(__('everything except selected (%d)', 'rezervacie'), $n);
            default:
                /* translators: %d: number of services. */
                return sprintf(__('manual (%d)', 'rezervacie'), $n);
        }
    }
}
