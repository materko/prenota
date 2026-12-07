<?php

/**
 * - Výpočet voľných termínov: príprava plánu (Schedule) pre službu, jej pracovníkov a zdroje.
 * - Termín je voľný, ak leží v pracovnom čase, neprekrýva blokáciu ani rezerváciu okrem skupinovej kapacity a má zdroj.
 * - Trvanie doplnkov a pracovný čas pracovníka sú aj samostatné verejné metódy, používa ich aj REST a štatistiky.
 */

declare(strict_types=1);

namespace Prenota\Core\Domain;

use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\Tables;

final class Slots
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Pripraví plán voľných termínov pre službu, jej pracovníkov a zdroje.
     *
     * @param int[] $addonIds ID vybraných doplnkov (predlžujú trvanie).
     * @return Schedule|null Plán, alebo null, ak služba neexistuje alebo nie je dostupná.
     */
    public function make(
        int $serviceId,
        array $addonIds = [],
        int $workerId = 0,
        int $excludeBooking = 0,
        bool $admin = false
    ): ?Schedule {
        $t   = $this->k->repo(Tables::class);
        $svc = $t->row('services', $serviceId);
        if (!$svc || (!$admin && (!$svc['active'] || !$svc['visible']))) {
            return null;
        }
        if ((int) $svc['duration'] <= 0) {
            // Služba bez trvania (napr. prebratá z cenníka, kde chýba) sa nedá rezervovať.
            return null;
        }
        $bb       = (int) $svc['buffer_before'];
        $ba       = (int) $svc['buffer_after'];
        $capacity = max(1, (int) $svc['capacity']);
        $duration = (int) $svc['duration'] + $this->addonsDuration($serviceId, $addonIds);

        $workers = [];
        if ('rental' === ($svc['kind'] ?? 'service')) {
            // Prenájom: bez pracovníka (ID 0), čas prevádzky, kapacitu určujú predmety.
            $workers[0] = [
                'id'       => 0,
                'priority' => 0,
                'active'   => 1,
                '_hours'   => (array) $this->k->config()->get('hours', []),
            ];
            $ids = [];
        } else {
            $ids = $t->pivot('service_worker', 'service_id', $serviceId, 'worker_id');
        }
        if ($workerId && empty($workers)) {
            // Pri prenájme sa pracovník ignoruje.
            $ids = $admin ? [$workerId] : array_values(array_intersect($ids, [$workerId]));
        }
        foreach ($ids as $wid) {
            $w = $t->row('workers', $wid);
            if ($w && ($admin || $w['active'])) {
                $w['_hours']    = $this->workerHours($w);
                $workers[$wid] = $w;
            }
        }
        uasort(
            $workers,
            fn(array $a, array $b): int => ((int) $b['priority'] <=> (int) $a['priority'])
                ?: ((int) $a['id'] <=> (int) $b['id'])
        );

        $resources = [];
        foreach ($t->pivot('service_resource', 'service_id', $serviceId, 'resource_id') as $rid) {
            $r = $t->row('resources', $rid);
            if ($r && $r['active']) {
                $resources[$rid] = max(1, (int) $r['quantity']);
            }
        }

        return new Schedule(
            $this->k,
            $svc,
            $duration,
            $bb,
            $ba,
            $capacity,
            $workers,
            array_keys($resources),
            $resources,
            $admin,
            $excludeBooking
        );
    }

    /**
     * Súčet trvania povolených a aktívnych doplnkov služby.
     *
     * @param int[] $addonIds ID vybraných doplnkov.
     * @return int Predĺženie trvania v minútach.
     */
    public function addonsDuration(int $serviceId, array $addonIds): int
    {
        if (!$addonIds) {
            return 0;
        }
        $allowed = $this->k->get(Addons::class)->forService($serviceId);
        $t       = $this->k->repo(Tables::class);
        $sum     = 0;
        foreach (array_intersect(array_map('intval', $addonIds), $allowed) as $aid) {
            $a = $t->row('addons', $aid);
            if ($a && $a['active']) {
                $sum += (int) $a['duration'];
            }
        }
        return $sum;
    }

    /**
     * Pracovný čas pracovníka: vlastný, ak je nastavený, inak čas prevádzky.
     *
     * @param array<string,mixed> $w Riadok pracovníka.
     * @return array<int|string,mixed> Pracovné hodiny podľa dňa v týždni (1 = pondelok … 7 = nedeľa).
     */
    public function workerHours(array $w): array
    {
        $h = $w['hours'] ? json_decode((string) $w['hours'], true) : null;
        if (is_array($h) && !empty($h['custom'])) {
            return $h['days'] ?? [];
        }
        return (array) $this->k->config()->get('hours', []);
    }
}
