<?php

/**
 * - Štítky zákazníkov (VIP, zábudlivý, alergia…): číselník so farbou a priradenie k zákazníkom.
 * - Číselník sa za behu jadra prečíta raz a uloží do medzipamäte.
 */

declare(strict_types=1);

namespace Prenota\Core\Domain;

use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\CustomerRepository;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Text\Html;
use Prenota\Core\Text\Sanitize;

final class Tags
{
    /**
     * Medzipamäť číselníka štítkov podľa ID.
     *
     * @var array<int,array<string,mixed>>|null
     */
    private ?array $cache = null;

    public function __construct(private Kernel $k)
    {
    }

    /**
     * Všetky štítky podľa ID.
     *
     * @return array<int,array<string,mixed>> Štítky (id, name, color, alert, note).
     */
    public function all(): array
    {
        if (null === $this->cache) {
            $this->cache = [];
            foreach ($this->k->repo(Tables::class)->all('tags', '1=1', 'priority DESC, name ASC') as $t) {
                $this->cache[(int) $t['id']] = [
                    'id'    => (int) $t['id'],
                    'name'  => $t['name'],
                    'color' => $t['color'] ?: '#646970',
                    'alert' => (bool) $t['alert'],
                    'note'  => (string) $t['note'],
                ];
            }
        }
        return $this->cache;
    }

    /**
     * Zneplatní medzipamäť (po zmene číselníka).
     */
    public function flush(): void
    {
        $this->cache = null;
    }

    /**
     * Štítky jedného zákazníka.
     *
     * @return list<array<string,mixed>> Zoznam štítkov.
     */
    public function forCustomer(int $customerId): array
    {
        $all = $this->all();
        $out = [];
        foreach ($this->k->repo(Tables::class)->pivot('customer_tag', 'customer_id', $customerId, 'tag_id') as $tid) {
            if (isset($all[$tid])) {
                $out[] = $all[$tid];
            }
        }
        return $out;
    }

    /**
     * Mapa zákazník => štítky (pre kalendár a zoznamy).
     *
     * @return array<int,list<array<string,mixed>>> Mapa ID zákazníka => zoznam štítkov.
     */
    public function map(): array
    {
        $all = $this->all();
        $out = [];
        foreach ($this->k->repo(Tables::class)->pivotMap('customer_tag', 'customer_id', 'tag_id') as $cid => $tids) {
            foreach ($tids as $tid) {
                if (isset($all[$tid])) {
                    $out[$cid][] = $all[$tid];
                }
            }
        }
        return $out;
    }

    /**
     * Priradí zákazníkovi štítky podľa názvov; chýbajúce štítky založí.
     *
     * @param list<string> $names Názvy štítkov.
     */
    public function setNames(int $customerId, array $names): void
    {
        $repo = $this->k->repo(CustomerRepository::class);
        $ids  = [];
        foreach ($names as $name) {
            $name = Sanitize::text($name);
            if ('' === $name) {
                continue;
            }
            $id = $repo->findTagIdByName($name);
            if (!$id) {
                $id = $repo->insertTag($name, '#646970');
            }
            $ids[] = $id;
        }
        $this->k->repo(Tables::class)->setPivot('customer_tag', 'customer_id', $customerId, 'tag_id', $ids);
        $this->flush();
    }

    /**
     * HTML farebných štítkov.
     *
     * @param array<int,array<string,mixed>> $tags Zoznam štítkov.
     * @return string HTML (escapované).
     */
    public function badges(array $tags): string
    {
        $h = '';
        foreach ($tags as $t) {
            $h .= sprintf(
                '<span class="rzv-tag%s" style="--tag:%s" title="%s">%s</span> ',
                $t['alert'] ? ' rzv-tag--alert' : '',
                Html::attr($t['color']),
                Html::attr($t['note']),
                Html::esc($t['name'])
            );
        }
        return $h;
    }
}
