<?php

/**
 * - Uloží jednu záložku nastavení rovnako ako SettingsPage::save() pluginu.
 * - Vstup má tvar formulára: checkbox je "1" alebo chýba, hours je {days: {1: {open, intervals}}}.
 * - Pole levels je zoznam {name, min, discount}.
 * - Každé pole záložky sa očistí podľa typu.
 * - Výber bez platnej hodnoty dostane prvú možnosť a farba bez platnej hodnoty dostane #c2185b.
 * - Pri záložke payments sa overí IBAN a kľúč Stripe.
 * - Pri chybe platieb sa záložka uloží s vypnutou QR alebo online platbou a save() vráti správu.
 * - Po uložení vyšle udalosť rezervacie_settings_saved so záložkou a vstupom.
 */

declare(strict_types=1);

namespace Prenota\Core\Settings;

use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Payment\PayBySquare;

use function Prenota\Core\__;

final class Saver
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Očistí a uloží polia záložky.
     *
     * @param array<string,mixed> $in Hodnoty podľa kľúča poľa.
     * @return array{values:array<string,mixed>,error:string|null} Všetky nastavenia po uložení a chyba platieb.
     * @throws DomainError Pri neznámej záložke (rzv_input, 400).
     */
    public function save(string $tab, array $in): array
    {
        $fields = $this->k->get(Tabs::class)->fields($tab);
        if (null === $fields) {
            throw new DomainError('rzv_input', __('Invalid request.', 'rezervacie'), 400);
        }
        $config = $this->k->config();
        $all    = $config->all();
        foreach ($fields as $f) {
            $k       = (string) ($f['key'] ?? '');
            $all[$k] = $this->value($f, $in[$k] ?? null);
        }
        $error = null;
        if ('payments' === $tab) {
            $all['iban'] = strtoupper((string) preg_replace('/\s+/', '', self::str($all['iban'] ?? '')));
            if ('' !== $all['iban'] && !PayBySquare::ibanValid($all['iban'])) {
                $error             = __('The IBAN is not valid – please check it.', 'rezervacie');
                $all['qr_enabled'] = 0;
            }
            $secret = self::str($all['stripe_secret'] ?? '');
            if (!empty($all['online_enabled']) && !preg_match('/^(sk|rk)_(test|live)_/', $secret)) {
                $error                 = __(
                    'The Stripe Secret key must start with sk_test_ or sk_live_.',
                    'rezervacie'
                );
                $all['online_enabled'] = 0;
            }
        }
        $config->save($all);
        $this->k->events()->dispatch('rezervacie_settings_saved', $tab, $in);
        return ['values' => $config->all(), 'error' => $error];
    }

    /**
     * Očistená hodnota jedného poľa podľa jeho typu.
     *
     * @param array<string,mixed> $f Definícia poľa.
     */
    private function value(array $f, mixed $v): mixed
    {
        $s = $this->k->get(Sanitizer::class);
        switch ($f['type'] ?? 'text') {
            case 'checkbox':
                return $v ? 1 : 0;
            case 'number':
                $num = is_scalar($v) ? (float) $v : 0.0;
                return (float) (int) $num === $num ? (int) $num : $num;
            case 'textarea':
                return $s->textarea(self::str($v));
            case 'select':
                $options = is_array($f['options'] ?? null) ? $f['options'] : [];
                return isset($options[self::str($v)]) ? self::str($v) : (string) array_key_first($options);
            case 'email':
                return $s->email(self::str($v));
            case 'url':
                return $s->url(self::str($v));
            case 'color':
                return $s->hexColor(self::str($v)) ?: '#c2185b';
            case 'hours':
                $days = is_array($v) && is_array($v['days'] ?? null) ? $v['days'] : [];
                return Hours::parseDays($days);
            case 'levels':
                $levels = [];
                foreach (is_array($v) ? $v : [] as $l) {
                    if (!is_array($l)) {
                        continue;
                    }
                    $name = self::str($l['name'] ?? '');
                    $min  = is_scalar($l['min'] ?? null) ? (float) $l['min'] : 0.0;
                    $disc = is_scalar($l['discount'] ?? null) ? (float) $l['discount'] : 0.0;
                    if ('' !== trim($name) && $min > 0) {
                        $levels[] = [
                            'name'     => $s->text($name),
                            'min'      => $min,
                            'discount' => min(100, max(0, $disc)),
                        ];
                    }
                }
                return $levels;
            default:
                return $s->text(self::str($v));
        }
    }

    /**
     * Skalár ako reťazec, iné hodnoty ako prázdny reťazec.
     */
    private static function str(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }
}
