<?php

/**
 * - Doplňujúce otázky vo formulári rezervácie.
 * - Otvorené (text), výberové (select/radio/checkbox/áno-nie) a overovacie otázky.
 * - Overovacia otázka je potvrdenie zaškrtnutím alebo výberová otázka s požadovanou odpoveďou.
 */

declare(strict_types=1);

namespace Prenota\Core\Domain;

use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Text\Sanitize;

use function Prenota\Core\__;

final class Fields
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Popisy hodnôt (TYPES) v jazyku používateľa.
     *
     * @return array<string,string>
     */
    public function types(): array
    {
        return [
            'text'     => __('Short text', 'rezervacie'),
            'textarea' => __('Long text', 'rezervacie'),
            'number'   => __('Number', 'rezervacie'),
            'date'     => __('Date', 'rezervacie'),
            'select'   => __('Choice from options (drop-down list)', 'rezervacie'),
            'radio'    => __('One option (radio buttons)', 'rezervacie'),
            'checkbox' => __('Several options (checkboxes)', 'rezervacie'),
            'yesno'    => __('Yes / No', 'rezervacie'),
            'confirm'  => __('Confirmation by ticking (required check)', 'rezervacie'),
        ];
    }

    /**
     * Popisy hodnôt (APPLIES) v jazyku používateľa.
     *
     * @return array<string,string>
     */
    public function applies(): array
    {
        return [
            'all'      => __('For everything (services and rentals)', 'rezervacie'),
            'service'  => __('For all services', 'rezervacie'),
            'rental'   => __('For all rentals', 'rezervacie'),
            'selected' => __('Only for selected services and rentals', 'rezervacie'),
        ];
    }

    /**
     * Aktívne otázky, ktoré sa zobrazia pri danej službe (podľa rozsahu + priradené).
     *
     * @return list<array<string,mixed>> Zoznam otázok vo verejnom tvare.
     */
    public function forService(int $serviceId): array
    {
        $t      = $this->k->repo(Tables::class);
        $svc    = $t->row('services', $serviceId);
        $kind   = $svc && 'rental' === $svc['kind'] ? 'rental' : 'service';
        $linked = $t->pivot('service_field', 'service_id', $serviceId, 'field_id');
        $out    = [];
        foreach ($t->all('fields', 'active = 1') as $f) {
            $applies = $f['applies'] ?: 'all';
            if ('all' === $applies || $kind === $applies || in_array((int) $f['id'], $linked, true)) {
                $out[] = $this->public($f);
            }
        }
        return $out;
    }

    /**
     * Prevedie riadok otázky na tvar pre formulár.
     *
     * @param array<string,mixed> $f Riadok otázky z databázy.
     * @return array<string,mixed> Verejný tvar otázky.
     */
    public function public(array $f): array
    {
        return [
            'id'       => (int) $f['id'],
            'label'    => $f['label'],
            'type'     => $f['type'],
            'required' => (bool) $f['required'] || 'confirm' === $f['type'],
            'options'  => array_values(array_filter(array_map(
                'trim',
                preg_split('/\r?\n/', (string) $f['options']) ?: []
            ))),
            'help'     => (string) ($f['help'] ?? ''),
            'expect'   => (string) ($f['expect'] ?? ''),
            'fail'     => (string) ($f['fail_message'] ?? '') ?: __(
                'Unfortunately, online booking is not possible with this answer. Please contact us.',
                'rezervacie'
            ),
        ];
    }

    /**
     * Overí a vyčistí odpovede zákazníka na otázky služby.
     *
     * @param array<int|string,mixed> $answers Odpovede podľa ID otázky.
     * @param bool                $admin   Admin môže vynechať povinné aj overovacie otázky.
     * @return list<array<string,mixed>> Zoznam [{id,label,value}].
     * @throws DomainError Ak chýba povinná odpoveď alebo odpoveď nesplnila overenie.
     */
    public function validate(int $serviceId, array $answers, bool $admin): array
    {
        $out = [];
        foreach ($this->forService($serviceId) as $f) {
            $raw = $answers[$f['id']] ?? $answers[(string) $f['id']] ?? '';
            if ('checkbox' === $f['type']) {
                $val   = array_values(array_intersect(
                    array_map(static fn ($v): string => Sanitize::text((string) $v), (array) $raw),
                    $f['options']
                ));
                $empty = !$val;
                $val   = implode(', ', $val);
            } else {
                $raw = is_array($raw) ? reset($raw) : $raw;
                $val = 'textarea' === $f['type'] ? Sanitize::textarea((string) $raw) : Sanitize::text((string) $raw);
                $choice = in_array($f['type'], ['select', 'radio'], true);
                if ($choice && '' !== $val && !in_array($val, $f['options'], true)) {
                    $val = '';
                }
                if ('yesno' === $f['type'] && '' !== $val) {
                    $val = '1' === $val || 'Áno' === $val ? 'Áno' : 'Nie';
                }
                if ('confirm' === $f['type']) {
                    $val = in_array($val, ['1', 'on', 'true', 'Áno'], true) ? 'Áno' : '';
                }
                if ('number' === $f['type'] && '' !== $val) {
                    $val = is_numeric(str_replace(',', '.', $val)) ? str_replace(',', '.', $val) : '';
                }
                if ('date' === $f['type'] && '' !== $val && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
                    $val = '';
                }
                $empty = '' === $val;
            }
            if ($f['required'] && $empty && !$admin) {
                /* translators: %s: field label. */
                throw new DomainError(
                    'rzv_input',
                    'confirm' === $f['type']
                        ? sprintf(__('Confirmation required: %s', 'rezervacie'), $f['label'])
                        : sprintf(__('Please fill in: %s', 'rezervacie'), $f['label'])
                );
            }
            // Overovacia otázka: iná než požadovaná odpoveď rezerváciu zastaví.
            $verifiable = in_array($f['type'], ['select', 'radio', 'yesno'], true);
            if (!$admin && !$empty && '' !== $f['expect'] && $verifiable && $val !== $f['expect']) {
                throw new DomainError('rzv_verify', $f['label'] . ' – ' . $f['fail']);
            }
            if (!$empty) {
                $out[] = [
                    'id'    => $f['id'],
                    'label' => $f['label'],
                    'value' => $val,
                ];
            }
        }
        return $out;
    }
}
