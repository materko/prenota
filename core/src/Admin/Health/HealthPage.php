<?php

/**
 * - Stránka Kontrola v administrácii: nálezy kontroly katalógu v skupinách podľa úrovne.
 * - Robí to isté ako Catalog::render_health pluginu, výsledok však vracia ako dáta pre admin-ui.
 * - Riadok má typ, názov, problém, rýchlu opravu trvania alebo ceny a odkaz na úpravu.
 * - Texty sú surové; admin-ui ich zobrazí ako text po escapovaní HTML (entity sa zobrazia ako znaky).
 * - Rýchlu opravu ukladá trasa POST /admin/quickfix, ktorú zatiaľ obsluhuje vrstva.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Health;

use Prenota\Core\Kernel;

use function Prenota\Core\__;

final class HealthPage
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Dáta stránky: nadpis, popis, hláška bez nálezov, stĺpce a skupiny nálezov.
     *
     * @return array{title:string,description:string,ok:string|null,columns:list<array{0:string,1:string}>,
     *     groups:list<array<string,mixed>>}
     */
    public function data(): array
    {
        $health = $this->k->get(Health::class);
        $issues = $health->issues(true);
        $types  = [
            'service'  => __('Service', 'rezervacie'),
            'addon'    => __('Add-on', 'rezervacie'),
            'worker'   => __('Staff member', 'rezervacie'),
            'field'    => __('Question', 'rezervacie'),
            'category' => __('Category', 'rezervacie'),
            'cennik'   => __('Price list', 'rezervacie'),
            'settings' => __('Setting', 'rezervacie'),
        ];
        $unit   = (string) $this->k->config()->get('currency', '€');
        $save   = __('Save', 'rezervacie');
        $groups = [];
        foreach ($health->levels() as $level => $label) {
            $rows = [];
            foreach ($issues as $i) {
                if ($i['level'] !== $level) {
                    continue;
                }
                $type   = (string) $i['type'];
                $quick  = (string) $i['quick'];
                $rows[] = [
                    'what'    => $types[$type] ?? $type,
                    'title'   => (string) $i['title'],
                    'problem' => (string) $i['msg'],
                    'quick'   => '' === $quick ? null : [
                        'type'   => $type,
                        'id'     => (int) $i['id'],
                        'field'  => $quick,
                        'step'   => 'duration' === $quick ? '5' : '0.01',
                        'unit'   => 'duration' === $quick ? 'min' : $unit,
                        'button' => $save,
                    ],
                    'link'    => '' === (string) $i['url'] ? null : [
                        'url'   => (string) $i['url'],
                        'label' => 'not_in_cennik' === $i['code']
                            ? __('Add to price list', 'rezervacie')
                            : __('Open', 'rezervacie'),
                    ],
                ];
            }
            if ($rows) {
                $groups[] = ['level' => $level, 'label' => $label, 'rows' => $rows];
            }
        }
        return [
            'title'       => __('Check – what is missing', 'rezervacie'),
            'description' => __(
                'The system continuously checks services, rentals, add-ons, questions, staff members, and the price '
                . 'list connection. Add a missing duration or price here.',
                'rezervacie'
            ),
            'ok'          => $issues ? null : __('Everything is fine. Nothing is missing.', 'rezervacie'),
            'columns'     => [
                [__('What', 'rezervacie'), 'width:110px'],
                [__('Name', 'rezervacie'), 'width:28%'],
                [__('Problem', 'rezervacie'), ''],
                [__('Fix', 'rezervacie'), 'width:230px'],
            ],
            'groups'      => $groups,
        ];
    }
}
