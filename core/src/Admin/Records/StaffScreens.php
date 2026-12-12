<?php

/**
 * - Obrazovky CRUD pracovníkov (rzv-workers) a blokovaných časov (rzv-blocked).
 * - Texty, stĺpce, bunky, polia, možnosti a kontroly pred uložením sú rovnaké ako v Admin::cruds pluginu.
 * - Pracovník po uložení dostane pravidlá zo stromu (vstup rules) a prepočítajú sa väzby služba–pracovník.
 * - Používateľov na priradenie k pracovníkovi dodá vrstva cez RecordExtras::users().
 * - Zoznam blokovaných časov ukáže len časy, ktoré skončili najviac pred 30 dňami, alebo sa opakujú každý týždeň.
 * - Neplatný začiatok blokovaného času dá chybu „Koniec musí byť po začiatku“ a sekundy sa zahodia.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Records;

use Prenota\Core\Admin\Crud\Screen;
use Prenota\Core\Domain\Mailer;
use Prenota\Core\Domain\Skills;
use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Text\Html;

use function Prenota\Core\__;

final class StaffScreens
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Pracovníci.
     */
    public function workers(): Screen
    {
        $sup    = $this->k->get(Support::class);
        $skills = $this->k->get(Skills::class);
        return new Screen(
            slug: 'rzv-workers',
            table: 'workers',
            title: __('Staff', 'rezervacie'),
            singular: __('staff member', 'rezervacie'),
            order: 'priority DESC, name ASC',
            search: ['name', 'email', 'phone'],
            columns: [
                'name'     => __('Name', 'rezervacie'),
                'email'    => __('Email', 'rezervacie'),
                'phone'    => __('Phone', 'rezervacie'),
                'services' => [
                    __('What they do', 'rezervacie'),
                    fn (array $r): string => Html::esc($skills->describe($r)),
                ],
                'hours'    => [
                    __('Working hours', 'rezervacie'),
                    function (array $r): string {
                        $h = json_decode(Support::s($r['hours']), true);
                        return !empty(is_array($h) ? $h['custom'] ?? null : null)
                            ? __('custom', 'rezervacie')
                            : __('business', 'rezervacie');
                    },
                ],
                'active'   => [__('Active', 'rezervacie'), Support::yes('active')],
            ],
            fields: [
                [
                    'key'      => 'name',
                    'label'    => __('Full name', 'rezervacie'),
                    'required' => true,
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
                    'key'   => 'description',
                    'label' => __('Description (shown to customers)', 'rezervacie'),
                    'type'  => 'textarea',
                    'rows'  => 2,
                ],
                [
                    'key'   => 'photo',
                    'label' => __('Photo', 'rezervacie'),
                    'type'  => 'media',
                ],
                [
                    'key'      => 'user_id',
                    'label'    => $this->k->get(RecordExtras::class)->userLabel(),
                    'type'     => 'select',
                    'nullable' => true,
                    'options'  => fn (): array => $this->k->get(RecordExtras::class)->users(),
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
                    'help'     => __('A user with the "Staff member (bookings)" role sees only their own calendar and bookings after logging in.', 'rezervacie'),
                ],
                [
                    'key'     => 'skill_mode',
                    'label'   => __('What they do', 'rezervacie'),
                    'type'    => 'select',
                    'options' => $skills->modes(),
                    'default' => 'all',
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
                    'help'    => __('"Only selected" = whitelist, "Everything except" = blacklist. A checked category also applies to services added to it later (e.g. from the price list).', 'rezervacie'),
                ],
                [
                    'key'  => 'rules',
                    'type' => 'html',
                    'html' => fn (array $row): string => $sup->skillsTree($row),
                ],
                [
                    'key'     => 'services',
                    'label'   => __('Services (manual selection)', 'rezervacie'),
                    'type'    => 'multi',
                    'options' => fn (): array => $sup->opts('services', 'name', "kind = 'service'"),
                    'pivot'   => ['service_worker', 'worker_id', 'service_id'],
                ],
                [
                    'key'   => 'hours',
                    'label' => __('Working hours', 'rezervacie'),
                    'type'  => 'hours',
                ],
                [
                    'key'   => 'color',
                    'label' => __('Calendar color', 'rezervacie'),
                    'type'  => 'color',
                ],
                [
                    'key'     => 'notify',
                    'label'   => __('Email on new booking', 'rezervacie'),
                    'type'    => 'checkbox',
                    'default' => 1,
                ],
                [
                    'key'     => 'priority',
                    'label'   => __('Priority', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 0,
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
                    'help'    => __('When "anyone" is selected, the booking goes to the staff member with higher priority.', 'rezervacie'),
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
            afterSave: function (int $id, array $data, array $in) use ($sup, $skills): void {
                $rules = (array) ($in['rules'] ?? []);
                $skills->setRules($id, (array) ($rules['cat'] ?? []), (array) ($rules['svc'] ?? []));
                $sup->saved('workers', $id);
            },
        );
    }

    /**
     * Blokované časy (dovolenky, sviatky, prestávky).
     */
    public function blocked(): Screen
    {
        $sup       = $this->k->get(Support::class);
        $mailer    = $this->k->get(Mailer::class);
        $workers   = null;
        $resources = null;
        return new Screen(
            slug: 'rzv-blocked',
            table: 'blocked',
            title: __('Blocked times', 'rezervacie'),
            singular: __('blocked time', 'rezervacie'),
            order: 'start_at DESC',
            where: '(end_at >= ' . $this->k->db()->dialect()->daysAgo(30) . ' OR repeat_weekly = 1)',
            // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
            intro: __('Vacations, holidays, lunch breaks, training. No staff member = blocks the whole business. Weekly repeat repeats the time slot every week on the same day.', 'rezervacie'),
            columns: [
                'start_at'      => [
                    __('From', 'rezervacie'),
                    fn (array $r): string => Html::esc($mailer->date(Support::s($r['start_at']))),
                ],
                'end_at'        => [
                    __('To', 'rezervacie'),
                    fn (array $r): string => Html::esc($mailer->date(Support::s($r['end_at']))),
                ],
                'worker_id'     => [
                    __('Staff member', 'rezervacie'),
                    function (array $r) use ($sup, &$workers): string {
                        if (!$r['worker_id']) {
                            return Html::esc(__('Whole business', 'rezervacie'));
                        }
                        $workers ??= $sup->opts('workers');
                        return Html::esc($workers[Support::i($r['worker_id'])] ?? '?');
                    },
                ],
                'resource_id'   => [
                    __('Room/equipment', 'rezervacie'),
                    function (array $r) use ($sup, &$resources): string {
                        if (!$r['resource_id']) {
                            return Html::esc('—');
                        }
                        $resources ??= $sup->opts('resources');
                        return Html::esc($resources[Support::i($r['resource_id'])] ?? '?');
                    },
                ],
                'repeat_weekly' => [
                    __('Repeat', 'rezervacie'),
                    fn (array $r): string => $r['repeat_weekly']
                        ? __('every week', 'rezervacie') . ($r['repeat_until'] ? ' ' . sprintf(
                            /* translators: %s: date when the weekly repeat ends */
                            __('until %s', 'rezervacie'),
                            Html::esc(Support::s($r['repeat_until']))
                        ) : '')
                        : '—',
                ],
                'note'          => __('Note', 'rezervacie'),
            ],
            fields: [
                [
                    'key'      => 'worker_id',
                    'label'    => __('Staff member', 'rezervacie'),
                    'type'     => 'select',
                    'nullable' => true,
                    'options'  => fn (): array => $sup->opts('workers'),
                    'help'     => __('Empty = whole business.', 'rezervacie'),
                ],
                [
                    'key'      => 'resource_id',
                    'label'    => __('Room / equipment', 'rezervacie'),
                    'type'     => 'select',
                    'nullable' => true,
                    'options'  => fn (): array => $sup->opts('resources'),
                    'help'     => __('E.g. equipment servicing – blocks only the services that use it.', 'rezervacie'),
                ],
                [
                    'key'      => 'start_at',
                    'label'    => __('From', 'rezervacie'),
                    'type'     => 'datetime',
                    'required' => true,
                ],
                [
                    'key'      => 'end_at',
                    'label'    => __('To', 'rezervacie'),
                    'type'     => 'datetime',
                    'required' => true,
                ],
                [
                    'key'   => 'repeat_weekly',
                    'label' => __('Repeat every week', 'rezervacie'),
                    'type'  => 'checkbox',
                ],
                [
                    'key'   => 'repeat_until',
                    'label' => __('Repeat until', 'rezervacie'),
                    'type'  => 'date',
                ],
                [
                    'key'      => 'buffer_before',
                    'label'    => __('Buffer before', 'rezervacie'),
                    'type'     => 'number',
                    'nullable' => true,
                    'min'      => 0,
                    'step'     => 5,
                    'suffix'   => 'min',
                    'help'     => __(
                        'Free time before the block, e.g. travel. Empty = calendar events use the value '
                        . 'from Settings, other blocks 0.',
                        'rezervacie'
                    ),
                ],
                [
                    'key'      => 'buffer_after',
                    'label'    => __('Buffer after', 'rezervacie'),
                    'type'     => 'number',
                    'nullable' => true,
                    'min'      => 0,
                    'step'     => 5,
                    'suffix'   => 'min',
                ],
                [
                    'key'   => 'note',
                    'label' => __('Note', 'rezervacie'),
                ],
            ],
            beforeSave: fn (array $data): array => self::beforeBlocked($data),
        );
    }

    /**
     * Kontrola blokovaného času pred uložením: koniec po začiatku, prázdny pracovník, miestnosť a rezerva ako null.
     *
     * @param array<string,mixed> $data Očistené údaje.
     * @return array<string,mixed>
     * @throws DomainError So správou pre používateľa.
     */
    private static function beforeBlocked(array $data): array
    {
        $start = $data['start_at'] ?? null;
        $end   = $data['end_at'] ?? null;
        if (!$start || !$end || $end <= $start) {
            throw new DomainError('rzv_input', __('The end must be after the start.', 'rezervacie'), 400);
        }
        foreach (['resource_id', 'worker_id'] as $key) {
            if ('' === ($data[$key] ?? null) || null === ($data[$key] ?? null)) {
                $data[$key] = null;
            }
        }
        foreach (['buffer_before', 'buffer_after'] as $key) {
            // Prázdna rezerva ostane null (platí nastavenie), inak 0 až 720 minút.
            if (isset($data[$key]) && '' !== $data[$key]) {
                $data[$key] = max(0, min(720, (int) $data[$key]));
            } elseif (array_key_exists($key, $data)) {
                $data[$key] = null;
            }
        }
        return $data;
    }
}
