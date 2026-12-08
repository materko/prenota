<?php

/**
 * - Obrazovky CRUD služieb (rzv-services), prenájmov (rzv-rentals), kategórií (rzv-categories) a doplnkov (rzv-addons).
 * - Ďalej obrazovky miestností a vybavenia (rzv-resources) a otázok formulára (rzv-fields).
 * - Texty, stĺpce, bunky, polia, možnosti a kontroly pred uložením sú rovnaké ako v Admin::cruds a Extras::cruds.
 * - Úprava, uloženie a zmazanie nepoužijú podmienku zoznamu, takže obrazovka služieb otvorí aj prenájom.
 * - Kontrola prenájmu číta surový vstup položiek, takže zoznam ['0', ''] dá chybu.
 * - Po uložení služby, prenájmu, doplnku a kategórie sa prepočítajú pracovníci a zvýši sa revízia stromu.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Records;

use Prenota\Core\Admin\Crud\Screen;
use Prenota\Core\Domain\Addons;
use Prenota\Core\Domain\Fields;
use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Text\Html;

use function Prenota\Core\__;

final class CatalogScreens
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Služby.
     */
    public function services(): Screen
    {
        $sup     = $this->k->get(Support::class);
        $cats    = null;
        $workers = null;
        return new Screen(
            slug: 'rzv-services',
            table: 'services',
            title: __('Services', 'rezervacie'),
            singular: __('service', 'rezervacie'),
            order: 'priority DESC, name ASC',
            search: ['name'],
            where: "kind = 'service'",
            intro: sprintf(
                /* translators: %s: link to the Services & categories page */
                __('Quick entry and ordering: %s. This is where you configure the details of a single service.', 'rezervacie'), // phpcs:ignore Generic.Files.LineLength.TooLong
                '<a href="admin.php?page=rzv-catalog">' . __('Services & categories', 'rezervacie') . '</a>'
            ),
            beforeSave: function (array $data, int $id) use ($sup): array {
                $data['kind'] = 'service';
                return $sup->guardLinked('services', $data, $id);
            },
            afterSave: function (int $id) use ($sup): void {
                $sup->saved('services', $id);
            },
            columns: [
                'name'         => [
                    __('Name', 'rezervacie'),
                    fn (array $r): string => Html::esc(Support::s($r['name'])) . Support::sourceBadge($r),
                ],
                'category_id'  => [
                    __('Category', 'rezervacie'),
                    function (array $r) use ($sup, &$cats): string {
                        $cats ??= $sup->opts('categories');
                        return Html::esc($cats[Support::i($r['category_id'])] ?? '—');
                    },
                ],
                'duration'     => [
                    __('Duration', 'rezervacie'),
                    fn (array $r): string => Support::i($r['duration'])
                        ? Support::i($r['duration']) . ' min'
                        : '<span style="color:#b32d2e">' . Html::esc(__('missing', 'rezervacie')) . '</span>',
                ],
                'price'        => [
                    __('Price', 'rezervacie'),
                    fn (array $r): string => ($r['price_from'] ? __('from', 'rezervacie') . ' ' : '')
                        . ($sup->money('price'))($r),
                ],
                'capacity'     => __('Capacity', 'rezervacie'),
                'workers'      => [
                    __('Staff', 'rezervacie'),
                    function (array $r) use ($sup, &$workers): string {
                        $workers ??= $sup->opts('workers');
                        $ids       = $sup->pivot('service_worker', 'service_id', Support::i($r['id']), 'worker_id');
                        return Html::esc(Support::names($workers, $ids)) ?: self::missing();
                    },
                ],
                'auto_confirm' => [__('Auto-confirm', 'rezervacie'), Support::yes('auto_confirm')],
                'active'       => [__('Active', 'rezervacie'), Support::yes('active')],
            ],
            fields: [
                [
                    'key'  => 'cennik_info',
                    'type' => 'html',
                    'html' => fn (array $row): string => $sup->linkedNotice('services', $row),
                ],
                [
                    'key'      => 'name',
                    'label'    => __('Name', 'rezervacie'),
                    'required' => true,
                ],
                [
                    'key'      => 'category_id',
                    'label'    => __('Category', 'rezervacie'),
                    'type'     => 'select',
                    'nullable' => true,
                    'options'  => fn (): array => $sup->categoryOptions(),
                ],
                [
                    'key'   => 'description',
                    'label' => __('Description', 'rezervacie'),
                    'type'  => 'textarea',
                    'rows'  => 3,
                ],
                [
                    'key'     => 'duration',
                    'label'   => __('Duration', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 60,
                    'min'     => 0,
                    'step'    => 5,
                    'suffix'  => 'min',
                ],
                [
                    'key'     => 'buffer_before',
                    'label'   => __('Buffer before', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 0,
                    'min'     => 0,
                    'step'    => 5,
                    'suffix'  => 'min',
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
                    'help'    => __('Preparation time – the staff member cannot have another booking during this time.', 'rezervacie'),
                ],
                [
                    'key'     => 'buffer_after',
                    'label'   => __('Buffer after', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 0,
                    'min'     => 0,
                    'step'    => 5,
                    'suffix'  => 'min',
                    'help'    => __('Cleaning / disinfection after the service.', 'rezervacie'),
                ],
                [
                    'key'     => 'price',
                    'label'   => __('Price', 'rezervacie'),
                    'type'    => 'money',
                    'default' => 0,
                ],
                [
                    'key'      => 'price_from',
                    'label'    => __('"From" price', 'rezervacie'),
                    'type'     => 'checkbox',
                    'cb_label' => __('Show as "from …" (final price determined on site)', 'rezervacie'),
                ],
                [
                    'key'     => 'deposit',
                    'label'   => __('Deposit required', 'rezervacie'),
                    'type'    => 'money',
                    'default' => 0,
                    'help'    => __('Deposit for online bookings (uses the payments module).', 'rezervacie'),
                ],
                [
                    'key'     => 'capacity',
                    'label'   => __('Capacity', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 1,
                    'min'     => 1,
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
                    'help'    => __('How many customers at once (group lessons, courses). 1 = individual service.', 'rezervacie'),
                ],
                [
                    'key'     => 'workers',
                    'label'   => __('Staff', 'rezervacie'),
                    'type'    => 'multi',
                    'options' => fn (): array => $sup->opts('workers'),
                    'pivot'   => ['service_worker', 'service_id', 'worker_id'],
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
                    'help'    => __('Applies to staff members with manually selected services. Others are assigned services based on the "What they do" rule on their profile.', 'rezervacie'),
                ],
                [
                    'key'     => 'addons',
                    'label'   => __('Add-ons', 'rezervacie'),
                    'type'    => 'multi',
                    'options' => fn (): array => $sup->opts('addons'),
                    'pivot'   => ['service_addon', 'service_id', 'addon_id'],
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
                    'help'    => __('Add-ons scoped to "all services" are offered even without being checked.', 'rezervacie'),
                ],
                [
                    'key'     => 'resources',
                    'label'   => __('Rooms / equipment', 'rezervacie'),
                    'type'    => 'multi',
                    'options' => fn (): array => $sup->opts('resources'),
                    'pivot'   => ['service_resource', 'service_id', 'resource_id'],
                    'help'    => __('The service occupies one unit of each selected resource.', 'rezervacie'),
                ],
                [
                    'key'     => 'fields',
                    'label'   => __('Form questions', 'rezervacie'),
                    'type'    => 'multi',
                    'options' => fn (): array => $sup->opts('fields', 'label', "applies = 'selected'"),
                    'pivot'   => ['service_field', 'service_id', 'field_id'],
                    'help'    => __('Questions scoped to "all services" are always shown.', 'rezervacie'),
                ],
                [
                    'key'      => 'auto_confirm',
                    'label'    => __('Automatic confirmation', 'rezervacie'),
                    'type'     => 'checkbox',
                    'default'  => 1,
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
                    'cb_label' => __('The booking is confirmed immediately (otherwise it awaits approval)', 'rezervacie'),
                ],
                [
                    'key'   => 'color',
                    'label' => __('Calendar color', 'rezervacie'),
                    'type'  => 'color',
                ],
                [
                    'key'     => 'priority',
                    'label'   => __('Priority (order)', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 0,
                    'help'    => __('Higher number = higher in the list.', 'rezervacie'),
                ],
                [
                    'key'     => 'visible',
                    'label'   => __('Show in online form', 'rezervacie'),
                    'type'    => 'checkbox',
                    'default' => 1,
                ],
                [
                    'key'     => 'active',
                    'label'   => __('Active', 'rezervacie'),
                    'type'    => 'checkbox',
                    'default' => 1,
                ],
            ],
        );
    }

    /**
     * Prenájmy (služby druhu rental).
     */
    public function rentals(): Screen
    {
        $sup   = $this->k->get(Support::class);
        $items = null;
        // Voľby prenájmu sú zoradené len podľa názvu (ako Extras::opts pluginu).
        $opts = fn (string $table, string $label = 'name', string $where = '1=1'): array
            => $sup->opts($table, $label, $where, $label . ' ASC');
        return new Screen(
            slug: 'rzv-rentals',
            table: 'services',
            title: __('Rentals', 'rezervacie'),
            singular: __('rental', 'rezervacie'),
            order: 'priority DESC, name ASC',
            search: ['name'],
            where: "kind = 'rental'",
            // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
            intro: __('Rental of a room or an item without a staff member. How many rentals can run at once is set by the number of units of the item (Rooms, equipment and items). Available during the business hours.', 'rezervacie'),
            columns: [
                'name'         => __('Name', 'rezervacie'),
                'duration'     => [
                    __('Duration', 'rezervacie'),
                    fn (array $r): string => (Support::i($r['buffer_before'])
                        ? Support::i($r['buffer_before']) . ' + '
                        : '') . Support::i($r['duration'])
                        . (Support::i($r['buffer_after']) ? ' + ' . Support::i($r['buffer_after']) : '') . ' min',
                ],
                'price'        => [__('Price', 'rezervacie'), $sup->money('price')],
                'items'        => [
                    __('Items', 'rezervacie'),
                    function (array $r) use ($sup, $opts, &$items): string {
                        $items ??= $opts('resources');
                        $ids     = $sup->pivot('service_resource', 'service_id', Support::i($r['id']), 'resource_id');
                        return Html::esc(Support::names($items, $ids)) ?: self::missing();
                    },
                ],
                'auto_confirm' => [__('Auto-confirm', 'rezervacie'), Support::yes('auto_confirm')],
                'active'       => [__('Active', 'rezervacie'), Support::yes('active')],
            ],
            fields: [
                [
                    'key'      => 'name',
                    'label'    => __('Name', 'rezervacie'),
                    'required' => true,
                ],
                [
                    'key'      => 'category_id',
                    'label'    => __('Category', 'rezervacie'),
                    'type'     => 'select',
                    'nullable' => true,
                    'options'  => fn (): array => $opts('categories'),
                ],
                [
                    'key'   => 'description',
                    'label' => __('Description', 'rezervacie'),
                    'type'  => 'textarea',
                    'rows'  => 3,
                ],
                [
                    'key'     => 'duration',
                    'label'   => __('Duration', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 60,
                    'min'     => 5,
                    'step'    => 5,
                    'suffix'  => 'min',
                ],
                [
                    'key'     => 'buffer_before',
                    'label'   => __('Setup before', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 0,
                    'min'     => 0,
                    'step'    => 5,
                    'suffix'  => 'min',
                ],
                [
                    'key'     => 'buffer_after',
                    'label'   => __('Cleanup after', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 0,
                    'min'     => 0,
                    'step'    => 5,
                    'suffix'  => 'min',
                ],
                [
                    'key'     => 'price',
                    'label'   => __('Price', 'rezervacie'),
                    'type'    => 'money',
                    'default' => 0,
                ],
                [
                    'key'     => 'deposit',
                    'label'   => __('Deposit', 'rezervacie'),
                    'type'    => 'money',
                    'default' => 0,
                ],
                [
                    'key'     => 'resources',
                    'label'   => __('Rental items', 'rezervacie'),
                    'type'    => 'multi',
                    'options' => fn (): array => $opts('resources'),
                    'pivot'   => ['service_resource', 'service_id', 'resource_id'],
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
                    'help'    => __('Required. E.g. "Lounge" with a unit count of 1 = one rental at a time.', 'rezervacie'),
                ],
                [
                    'key'     => 'addons',
                    'label'   => __('Add-ons', 'rezervacie'),
                    'type'    => 'multi',
                    'options' => fn (): array => $opts('addons'),
                    'pivot'   => ['service_addon', 'service_id', 'addon_id'],
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
                    'help'    => __('Add-ons with scope "for all rentals" are offered even when not checked.', 'rezervacie'),
                ],
                [
                    'key'     => 'fields',
                    'label'   => __('Form questions', 'rezervacie'),
                    'type'    => 'multi',
                    'options' => fn (): array => $opts('fields', 'label', "applies = 'selected'"),
                    'pivot'   => ['service_field', 'service_id', 'field_id'],
                    'help'    => __('Questions with scope "for all rentals" are always shown.', 'rezervacie'),
                ],
                [
                    'key'     => 'auto_confirm',
                    'label'   => __('Auto-confirmation', 'rezervacie'),
                    'type'    => 'checkbox',
                    'default' => 1,
                ],
                [
                    'key'   => 'color',
                    'label' => __('Calendar color', 'rezervacie'),
                    'type'  => 'color',
                ],
                [
                    'key'     => 'priority',
                    'label'   => __('Priority', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 0,
                ],
                [
                    'key'     => 'visible',
                    'label'   => __('Show in the online form', 'rezervacie'),
                    'type'    => 'checkbox',
                    'default' => 1,
                ],
                [
                    'key'     => 'active',
                    'label'   => __('Active', 'rezervacie'),
                    'type'    => 'checkbox',
                    'default' => 1,
                ],
            ],
            beforeSave: function (array $data, int $id, array $in) use ($sup): array {
                if (empty(array_filter((array) ($in['resources'] ?? [])))) {
                    throw self::error(
                        // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
                        __('Select at least one rental item (add it first in Rooms, equipment and items).', 'rezervacie')
                    );
                }
                $data['kind']     = 'rental';
                $data['capacity'] = 1;
                return $sup->guardLinked('services', $data, $id);
            },
            afterSave: function (int $id) use ($sup): void {
                $sup->saved('services', $id);
            },
        );
    }

    /**
     * Kategórie.
     */
    public function categories(): Screen
    {
        $sup  = $this->k->get(Support::class);
        $cats = null;
        return new Screen(
            slug: 'rzv-categories',
            table: 'categories',
            title: __('Categories', 'rezervacie'),
            singular: __('category', 'rezervacie'),
            order: 'priority DESC, name ASC',
            intro: sprintf(
                /* translators: %s: link to the Services & categories page */
                __('Order and quick edits: %s.', 'rezervacie'),
                '<a href="admin.php?page=rzv-catalog">' . __('Services & categories', 'rezervacie') . '</a>'
            ),
            afterSave: function () use ($sup): void {
                $sup->saved('categories', 0);
            },
            columns: [
                'name'      => [
                    __('Name', 'rezervacie'),
                    fn (array $r): string => ($r['parent_id'] ? '— ' : '') . Html::esc(Support::s($r['name']))
                        . ($r['cennik_ref'] ? sprintf(
                            ' <span class="rzv-src" title="%s">%s</span>',
                            Html::attr(__('Linked to the price list', 'rezervacie')),
                            Html::esc(__('price list', 'rezervacie'))
                        ) : ''),
                ],
                'parent_id' => [
                    __('Parent', 'rezervacie'),
                    function (array $r) use ($sup, &$cats): string {
                        if (!$r['parent_id']) {
                            return Html::esc('—');
                        }
                        $cats ??= $sup->opts('categories');
                        return Html::esc($cats[Support::i($r['parent_id'])] ?? '?');
                    },
                ],
                'priority'  => __('Priority', 'rezervacie'),
                'visible'   => [__('Show in form', 'rezervacie'), Support::yes('visible')],
                'services'  => [
                    __('Services', 'rezervacie'),
                    fn (array $r): string => Html::esc(implode(', ', array_map(
                        fn (array $s): string => Support::s($s['name']),
                        $this->k->repo(Tables::class)->all('services', 'category_id = ' . Support::i($r['id']))
                    ))),
                ],
            ],
            fields: [
                [
                    'key'      => 'name',
                    'label'    => __('Name', 'rezervacie'),
                    'required' => true,
                ],
                [
                    'key'      => 'parent_id',
                    'label'    => __('Parent category', 'rezervacie'),
                    'type'     => 'select',
                    'nullable' => true,
                    'options'  => fn (): array
                        => $sup->opts('categories', 'name', 'parent_id IS NULL OR parent_id = 0'),
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
                    'help'     => __('Empty = main category. Filled in = subcategory (shown in the form as a group heading for services).', 'rezervacie'),
                ],
                [
                    'key'   => 'description',
                    'label' => __('Description', 'rezervacie'),
                    'type'  => 'textarea',
                    'rows'  => 2,
                ],
                [
                    'key'     => 'priority',
                    'label'   => __('Priority', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 0,
                ],
                [
                    'key'     => 'visible',
                    'label'   => __('Show in online form', 'rezervacie'),
                    'type'    => 'checkbox',
                    'default' => 1,
                ],
            ],
            beforeSave: function (array $data, int $id): array {
                $parent            = Support::i($data['parent_id'] ?? 0);
                $data['parent_id'] = $parent && $parent !== $id ? $parent : null;
                return $data;
            },
        );
    }

    /**
     * Doplnky.
     */
    public function addons(): Screen
    {
        $sup      = $this->k->get(Support::class);
        $applies  = $this->k->get(Addons::class)->applies();
        $services = null;
        return new Screen(
            slug: 'rzv-addons',
            table: 'addons',
            title: __('Add-ons', 'rezervacie'),
            singular: __('add-on', 'rezervacie'),
            order: 'priority DESC, name ASC',
            // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
            intro: __('Customers add add-ons to the main service or rental (they extend the duration and increase the price). They can apply to all services, all rentals, or only selected ones.', 'rezervacie'),
            beforeSave: fn (array $data, int $id): array => $sup->guardLinked('addons', $data, $id),
            afterSave: function (int $id) use ($sup): void {
                $sup->saved('addons', $id);
            },
            columns: [
                'name'     => [
                    __('Name', 'rezervacie'),
                    fn (array $r): string => Html::esc(Support::s($r['name'])) . Support::sourceBadge($r),
                ],
                'duration' => [
                    __('Duration', 'rezervacie'),
                    fn (array $r): string => '+' . Support::i($r['duration']) . ' min',
                ],
                'price'    => [__('Price', 'rezervacie'), $sup->money('price')],
                'applies'  => [
                    __('Offered', 'rezervacie'),
                    function (array $r) use ($sup, $applies, &$services): string {
                        $a = Support::s($r['applies']);
                        if ('selected' !== $a) {
                            return Html::esc($applies[$a] ?? $a);
                        }
                        $services ??= $sup->opts('services');
                        $ids        = $sup->pivot('service_addon', 'addon_id', Support::i($r['id']), 'service_id');
                        return Html::esc(Support::names($services, $ids) ?: __('— nowhere —', 'rezervacie'));
                    },
                ],
                'active'   => [__('Active', 'rezervacie'), Support::yes('active')],
            ],
            fields: [
                [
                    'key'  => 'cennik_info',
                    'type' => 'html',
                    'html' => fn (array $row): string => $sup->linkedNotice('addons', $row),
                ],
                [
                    'key'      => 'name',
                    'label'    => __('Name', 'rezervacie'),
                    'required' => true,
                ],
                [
                    'key'   => 'description',
                    'label' => __('Description', 'rezervacie'),
                    'type'  => 'textarea',
                    'rows'  => 2,
                ],
                [
                    'key'     => 'applies',
                    'label'   => __('Offered', 'rezervacie'),
                    'type'    => 'select',
                    'options' => $applies,
                    'default' => 'selected',
                ],
                [
                    'key'     => 'duration',
                    'label'   => __('Extension', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 0,
                    'min'     => 0,
                    'step'    => 5,
                    'suffix'  => 'min',
                ],
                [
                    'key'     => 'price',
                    'label'   => __('Price', 'rezervacie'),
                    'type'    => 'money',
                    'default' => 0,
                ],
                [
                    'key'     => 'services',
                    'label'   => __('Selected services and rentals', 'rezervacie'),
                    'type'    => 'multi',
                    'options' => fn (): array => $sup->opts('services'),
                    'pivot'   => ['service_addon', 'addon_id', 'service_id'],
                ],
                [
                    'key'     => 'priority',
                    'label'   => __('Priority', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 0,
                ],
                [
                    'key'     => 'active',
                    'label'   => __('Active', 'rezervacie'),
                    'type'    => 'checkbox',
                    'default' => 1,
                ],
            ],
        );
    }

    /**
     * Miestnosti, vybavenie a predmety prenájmu.
     */
    public function resources(): Screen
    {
        $sup      = $this->k->get(Support::class);
        $services = null;
        return new Screen(
            slug: 'rzv-resources',
            table: 'resources',
            title: __('Rooms, equipment and rental items', 'rezervacie'),
            singular: __('room / equipment / item', 'rezervacie'),
            order: 'name ASC',
            // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
            intro: __('Service blocking: if two services use the same piece of equipment (e.g. 1 laser), they cannot be booked at the same time, even with different staff members.', 'rezervacie'),
            columns: [
                'name'     => __('Name', 'rezervacie'),
                'quantity' => __('Quantity', 'rezervacie'),
                'services' => [
                    __('Services', 'rezervacie'),
                    function (array $r) use ($sup, &$services): string {
                        $services ??= $sup->opts('services');
                        $ids        = $sup->pivot(
                            'service_resource',
                            'resource_id',
                            Support::i($r['id']),
                            'service_id'
                        );
                        return Html::esc(Support::names($services, $ids));
                    },
                ],
                'active'   => [__('Active', 'rezervacie'), Support::yes('active')],
            ],
            fields: [
                [
                    'key'      => 'name',
                    'label'    => __('Name', 'rezervacie'),
                    'required' => true,
                ],
                [
                    'key'     => 'quantity',
                    'label'   => __('Quantity', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 1,
                    'min'     => 1,
                ],
                [
                    'key'     => 'services',
                    'label'   => __('Services', 'rezervacie'),
                    'type'    => 'multi',
                    'options' => fn (): array => $sup->opts('services'),
                    'pivot'   => ['service_resource', 'resource_id', 'service_id'],
                ],
                [
                    'key'     => 'active',
                    'label'   => __('Active', 'rezervacie'),
                    'type'    => 'checkbox',
                    'default' => 1,
                ],
            ],
        );
    }

    /**
     * Otázky formulára.
     */
    public function fields(): Screen
    {
        $sup     = $this->k->get(Support::class);
        $types   = $this->k->get(Fields::class)->types();
        $applies = $this->k->get(Fields::class)->applies();
        // phpcs:disable Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
        /* translators: %s: example answer formatted as code, illustrating the required-answer format */
        $expect = __('Optional, for choice / radio / yes-no types. Enter exactly one of the options (e.g. %s). A different answer stops the online booking.', 'rezervacie');
        // phpcs:enable Generic.Files.LineLength.TooLong
        return new Screen(
            slug: 'rzv-fields',
            table: 'fields',
            title: __('Form questions', 'rezervacie'),
            singular: __('question', 'rezervacie'),
            order: 'priority DESC, id ASC',
            // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
            intro: __('Questions the customer fills in when booking a service or rental: open-ended (text, number, date), choice-based (list, radio, checkbox, yes/no), and verification questions – confirmation via checkbox, or a choice question with a required answer (a different answer stops the booking and shows the customer your message).', 'rezervacie'),
            beforeSave: function (array $data): array {
                $data['all_services'] = 'selected' === ($data['applies'] ?? null) ? 0 : 1;
                return $data;
            },
            columns: [
                'label'    => __('Question', 'rezervacie'),
                'type'     => [
                    __('Type', 'rezervacie'),
                    fn (array $r): string => Html::esc($types[Support::s($r['type'])] ?? Support::s($r['type']))
                        . ('' !== Support::s($r['expect']) || 'confirm' === $r['type'] ? sprintf(
                            ' <span class="rzv-src rzv-src--verify">%s</span>',
                            Html::esc(__('verification', 'rezervacie'))
                        ) : ''),
                ],
                'required' => [
                    __('Required', 'rezervacie'),
                    fn (array $r): string => $r['required'] || 'confirm' === $r['type'] ? '✓' : '—',
                ],
                'applies'  => [
                    __('Shown', 'rezervacie'),
                    fn (array $r): string => Html::esc(
                        $applies[Support::s($r['applies'])] ?? Support::s($r['applies'])
                    ),
                ],
                'active'   => [__('Active', 'rezervacie'), Support::yes('active')],
            ],
            fields: [
                [
                    'key'      => 'label',
                    'label'    => __('Question', 'rezervacie'),
                    'required' => true,
                ],
                [
                    'key'     => 'type',
                    'label'   => __('Type', 'rezervacie'),
                    'type'    => 'select',
                    'options' => $types,
                ],
                [
                    'key'   => 'options',
                    'label' => __('Options', 'rezervacie'),
                    'type'  => 'textarea',
                    'rows'  => 4,
                    'help'  => __('For choice-based questions – one option per line.', 'rezervacie'),
                ],
                [
                    'key'   => 'help',
                    'label' => __('Explanation', 'rezervacie'),
                    'help'  => __('Small text below the question (optional).', 'rezervacie'),
                ],
                [
                    'key'   => 'required',
                    'label' => __('Required', 'rezervacie'),
                    'type'  => 'checkbox',
                    'help'  => __('The "Checkbox confirmation" type is always required.', 'rezervacie'),
                ],
                [
                    'key'   => 'expect',
                    'label' => __('Required answer (verification)', 'rezervacie'),
                    'help'  => sprintf($expect, '<code>' . __('No', 'rezervacie') . '</code>'),
                ],
                [
                    'key'   => 'fail_message',
                    'label' => __('Message for incorrect answer', 'rezervacie'),
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
                    'help'  => __('For example: "We don\'t perform this treatment during pregnancy. Please call us and we\'ll suggest another option."', 'rezervacie'),
                ],
                [
                    'key'     => 'applies',
                    'label'   => __('Shown', 'rezervacie'),
                    'type'    => 'select',
                    'options' => $applies,
                    'default' => 'all',
                ],
                [
                    'key'     => 'services',
                    'label'   => __('Selected services and rentals', 'rezervacie'),
                    'type'    => 'multi',
                    'options' => fn (): array => $sup->opts('services'),
                    'pivot'   => ['service_field', 'field_id', 'service_id'],
                ],
                [
                    'key'     => 'priority',
                    'label'   => __('Priority', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 0,
                ],
                [
                    'key'     => 'active',
                    'label'   => __('Active', 'rezervacie'),
                    'type'    => 'checkbox',
                    'default' => 1,
                ],
            ],
        );
    }

    /**
     * Červený text „nikto – nedá sa rezervovať“ v zozname služieb a prenájmov.
     */
    private static function missing(): string
    {
        return '<span style="color:#b32d2e">' . Html::esc(__('none – cannot be booked', 'rezervacie')) . '</span>';
    }

    private static function error(string $message): DomainError
    {
        return new DomainError('rzv_input', $message, 400);
    }
}
