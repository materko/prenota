<?php

/**
 * - Obrazovky CRUD zákazníkov (rzv-customers) a štítkov zákazníkov (rzv-tags).
 * - Texty, stĺpce, bunky, polia, možnosti a kontroly pred uložením sú rovnaké ako v Admin::cruds pluginu.
 * - Riadok zákazníka má akciu História (odkaz na zoznam rezervácií zákazníka od roku 2000).
 * - Adresu exportu zákazníkov do CSV dodá vrstva cez RecordExtras::customersExportUrl().
 * - Telefón sa pri uložení zákazníka upraví na medzinárodný tvar, e-mail ostane s veľkými písmenami.
 * - Posledná návšteva v štatistike je posledná rezervácia v akomkoľvek stave, tržba zahŕňa aj potvrdené rezervácie.
 * - Zmazanie štítku zmaže jeho väzby na zákazníkov.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Records;

use Prenota\Core\Admin\Crud\Screen;
use Prenota\Core\Domain\Customers;
use Prenota\Core\Domain\Format;
use Prenota\Core\Domain\Loyalty;
use Prenota\Core\Domain\Mailer;
use Prenota\Core\Domain\Tags;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Text\Html;

use function Prenota\Core\__;

final class CustomerScreens
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Zákazníci.
     */
    public function customers(): Screen
    {
        $tags      = $this->k->get(Tags::class);
        $customers = $this->k->get(Customers::class);
        return new Screen(
            slug: 'rzv-customers',
            table: 'customers',
            title: __('Customers', 'rezervacie'),
            singular: __('customer', 'rezervacie'),
            order: 'last_name ASC, first_name ASC',
            search: ['first_name', 'last_name', 'email', 'phone'],
            headerHtml: function (): string {
                $u = $this->k->get(RecordExtras::class)->customersExportUrl();
                return '' === $u ? '' : ' <a class="page-title-action" href="' . Html::url($u) . '">'
                    . Html::esc(__('Export CSV', 'rezervacie')) . '</a>';
            },
            columns: [
                'name'      => [
                    __('Name', 'rezervacie'),
                    fn (array $r): string => Html::esc(
                        trim(Support::s($r['first_name']) . ' ' . Support::s($r['last_name']))
                    )
                        . ($r['blocked'] ? sprintf(
                            ' <span class="rzv-badge rzv-badge--cancelled">%s</span>',
                            Html::esc(__('blocked', 'rezervacie'))
                        ) : ''),
                ],
                'email'     => __('Email', 'rezervacie'),
                'phone'     => __('Phone', 'rezervacie'),
                'tags'      => [
                    __('Tags', 'rezervacie'),
                    fn (array $r): string => $tags->badges($tags->forCustomer(Support::i($r['id']))),
                ],
                'visits'    => [
                    __('Bookings', 'rezervacie'),
                    function (array $r) use ($customers): string {
                        $s = $customers->stats(Support::i($r['id']));
                        return Support::i($s['total'] ?? 0) . (!empty($s['no_show'])
                            ? ' <span class="rzv-badge rzv-badge--no_show">' . sprintf(
                                /* translators: %d: number of no-shows */
                                Html::esc(__('%d× no-show', 'rezervacie')),
                                Support::i($s['no_show'])
                            ) . '</span>'
                            : '');
                    },
                ],
                'marketing' => [__('Marketing', 'rezervacie'), Support::yes('marketing')],
            ],
            rowActions: fn (array $r): array => [[
                'label' => __('History', 'rezervacie'),
                'href'  => $this->k->urls()->admin('rzv-bookings', [
                    'customer_id' => Support::i($r['id']),
                    'from'        => '2000-01-01',
                ]),
            ]],
            fields: [
                [
                    'key'      => 'first_name',
                    'label'    => __('First name', 'rezervacie'),
                    'required' => true,
                ],
                [
                    'key'   => 'last_name',
                    'label' => __('Last name', 'rezervacie'),
                ],
                [
                    'key'   => 'email',
                    'label' => __('Email', 'rezervacie'),
                    'type'  => 'email',
                ],
                [
                    'key'   => 'phone',
                    'label' => __('Phone', 'rezervacie'),
                    'type'  => 'tel',
                ],
                [
                    'key'     => 'tag_ids',
                    'label'   => __('Tags', 'rezervacie'),
                    'type'    => 'multi',
                    'options' => fn (): array => array_column($tags->all(), 'name', 'id'),
                    'pivot'   => ['customer_tag', 'customer_id', 'tag_id'],
                    'help'    => sprintf(
                        /* translators: %s: link to the Customer tags page */
                        __('Manage the list of tags on %s.', 'rezervacie'),
                        '<a href="admin.php?page=rzv-tags">' . __('Bookings → Customer tags', 'rezervacie') . '</a>'
                    ),
                ],
                [
                    'key'   => 'note',
                    'label' => __('Internal note', 'rezervacie'),
                    'type'  => 'textarea',
                    'rows'  => 3,
                ],
                [
                    'key'   => 'marketing',
                    'label' => __('Marketing consent', 'rezervacie'),
                    'type'  => 'checkbox',
                ],
                [
                    'key'   => 'blocked',
                    'label' => __('Block online bookings', 'rezervacie'),
                    'type'  => 'checkbox',
                ],
                [
                    'key'  => 'stats',
                    'type' => 'html',
                    'html' => fn (array $row): string => $this->customerStats($row),
                ],
            ],
            beforeSave: function (array $data, int $id) use ($customers): array {
                $data['phone'] = $customers->phone(Support::s($data['phone'] ?? ''));
                if (!$id) {
                    $data['created_at'] = $this->k->localNow();
                }
                return $data;
            },
        );
    }

    /**
     * Štítky zákazníkov.
     */
    public function tags(): Screen
    {
        $tags = $this->k->get(Tags::class);
        return new Screen(
            slug: 'rzv-tags',
            table: 'tags',
            title: __('Customer tags', 'rezervacie'),
            singular: __('tag', 'rezervacie'),
            order: 'priority DESC, name ASC',
            // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
            intro: __('Assign tags on the customer\'s profile (VIP, forgetful, allergy…). They appear in the calendar and when booking; a tag with an alert is highlighted.', 'rezervacie'),
            afterSave: function () use ($tags): void {
                $tags->flush();
            },
            afterDelete: function (int $id): void {
                $this->k->repo(Tables::class)->setPivot('customer_tag', 'tag_id', $id, 'customer_id', []);
            },
            columns: [
                'name'  => [
                    __('Tag', 'rezervacie'),
                    fn (array $r): string => $tags->badges([
                        $tags->all()[Support::i($r['id'])] ?? [
                            'name'  => $r['name'],
                            'color' => $r['color'] ?: '#646970',
                            'alert' => (bool) $r['alert'],
                            'note'  => '',
                        ],
                    ]),
                ],
                'note'  => __('Note', 'rezervacie'),
                'alert' => [__('Alert', 'rezervacie'), Support::yes('alert')],
                'count' => [
                    __('Customers', 'rezervacie'),
                    fn (array $r): string => (string) count(
                        $this->k->repo(Tables::class)
                            ->pivot('customer_tag', 'tag_id', Support::i($r['id']), 'customer_id')
                    ),
                ],
            ],
            fields: [
                [
                    'key'      => 'name',
                    'label'    => __('Name', 'rezervacie'),
                    'required' => true,
                ],
                [
                    'key'   => 'color',
                    'label' => __('Color', 'rezervacie'),
                    'type'  => 'color',
                ],
                [
                    'key'      => 'alert',
                    'label'    => __('Alert', 'rezervacie'),
                    'type'     => 'checkbox',
                    'cb_label' => __('Highlight when booking (warning tag)', 'rezervacie'),
                ],
                [
                    'key'   => 'note',
                    'label' => __('Note', 'rezervacie'),
                    'help'  => __('What the tag means – shown on hover.', 'rezervacie'),
                ],
                [
                    'key'     => 'priority',
                    'label'   => __('Priority', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 0,
                ],
            ],
        );
    }

    /**
     * HTML so štatistikou rezervácií a vernostným programom zákazníka (pri novom zákazníkovi prázdne).
     *
     * @param array<string,mixed> $row Riadok zákazníka.
     */
    private function customerStats(array $row): string
    {
        if (empty($row['id'])) {
            return '';
        }
        $id      = Support::i($row['id']);
        $s       = $this->k->get(Customers::class)->stats($id);
        $loyalty = $this->k->get(Loyalty::class);
        $last    = Support::s($s['last_visit'] ?? '');
        // phpcs:disable Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
        /* translators: 1: total bookings 2: completed count 3: no-show count 4: cancelled count 5: revenue amount 6: last visit date */
        $text = __('<p><strong>Bookings:</strong> %1$d · completed %2$d · no-show %3$d · cancelled %4$d · revenue %5$s · last visit %6$s</p>', 'rezervacie');
        // phpcs:enable Generic.Files.LineLength.TooLong
        return sprintf(
            $text,
            Support::i($s['total'] ?? 0),
            Support::i($s['completed'] ?? 0),
            Support::i($s['no_show'] ?? 0),
            Support::i($s['cancelled'] ?? 0),
            Html::esc($this->k->get(Format::class)->money($s['revenue'] ?? 0)),
            Html::esc('' !== $last ? $this->k->get(Mailer::class)->date($last) : '—')
        ) . ($loyalty->enabled() ? sprintf(
            /* translators: %s: loyalty program description */
            __('<p><strong>Loyalty program:</strong> %s</p>', 'rezervacie'),
            Html::esc($loyalty->describe($loyalty->forCustomer($id)))
        ) : '');
    }
}
