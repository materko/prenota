<?php

/**
 * - Doplnkové služby: ktoré doplnky patria ku ktorej službe alebo prenájmu.
 * - Doplnok sa ponúka pri službe, ak je k nej priradený alebo ak má rozsah „všetky služby / prenájmy / všetko“.
 */

declare(strict_types=1);

namespace Prenota\Core\Domain;

use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\Tables;

use function Prenota\Core\__;

final class Addons
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Popisy rozsahov (stĺpec applies) v jazyku používateľa.
     *
     * @return array<string,string>
     */
    public function applies(): array
    {
        return [
            'selected' => __('Only for selected services and rentals', 'rezervacie'),
            'service'  => __('For all services', 'rezervacie'),
            'rental'   => __('For all rentals', 'rezervacie'),
            'all'      => __('For everything (services and rentals)', 'rezervacie'),
        ];
    }

    /**
     * Mapa služba => ID doplnkov (priradené + podľa rozsahu). Len aktívne doplnky.
     *
     * @return array<int,list<int>>
     */
    public function map(): array
    {
        $t      = $this->k->repo(Tables::class);
        $map    = $t->pivotMap('service_addon', 'service_id', 'addon_id');
        $global = ['service' => [], 'rental' => []];
        $active = [];
        foreach ($t->all('addons', 'active = 1') as $a) {
            $active[(int) $a['id']] = true;
            foreach (['service', 'rental'] as $kind) {
                if ('all' === $a['applies'] || $kind === $a['applies']) {
                    $global[$kind][] = (int) $a['id'];
                }
            }
        }
        $out = [];
        foreach ($t->all('services', '1=1', 'id ASC') as $s) {
            $kind = 'rental' === $s['kind'] ? 'rental' : 'service';
            $ids  = array_merge($map[(int) $s['id']] ?? [], $global[$kind]);
            $ids  = array_values(array_unique(array_filter($ids, fn(int $i): bool => isset($active[$i]))));
            if ($ids) {
                $out[(int) $s['id']] = $ids;
            }
        }
        return $out;
    }

    /**
     * ID doplnkov povolených pri jednej službe.
     *
     * @return list<int>
     */
    public function forService(int $serviceId): array
    {
        $t   = $this->k->repo(Tables::class);
        $svc = $t->row('services', $serviceId);
        if (!$svc) {
            return [];
        }
        $kind = 'rental' === $svc['kind'] ? 'rental' : 'service';
        $ids  = $t->pivot('service_addon', 'service_id', $serviceId, 'addon_id');
        foreach ($t->all('addons', 'active = 1') as $a) {
            if ('all' === $a['applies'] || $kind === $a['applies']) {
                $ids[] = (int) $a['id'];
            }
        }
        return array_values(array_unique($ids));
    }
}
