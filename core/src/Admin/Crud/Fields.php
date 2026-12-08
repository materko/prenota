<?php

/**
 * - Polia obrazovky CRUD: čistenie odoslanej hodnoty podľa typu, popis poľa pre API a hodnota vo formulári.
 * - sanitize() robí to isté ako Crud::sanitize pluginu pre všetky typy polí.
 * - Typy: text (predvolený), textarea, number, money, decimal, checkbox, select, multi, color, datetime, date.
 * - Ďalšie typy: email, tel, url, hours, media a html (pole html sa neukladá).
 * - Čistenie textu, e-mailu, adresy a farby robí Settings\Sanitizer (WordPress ho nahradí podtriedou).
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Crud;

use Prenota\Core\Kernel;
use Prenota\Core\Settings\Hours;
use Prenota\Core\Settings\Sanitizer;
use Prenota\Core\Storage\Repository\Tables;

use function Prenota\Core\__;

final class Fields
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Typ poľa (predvolene text).
     *
     * @param array<string,mixed> $f Definícia poľa.
     */
    public static function type(array $f): string
    {
        return is_string($f['type'] ?? null) ? $f['type'] : 'text';
    }

    /**
     * Kľúč poľa.
     *
     * @param array<string,mixed> $f Definícia poľa.
     */
    public static function key(array $f): string
    {
        return is_scalar($f['key'] ?? null) ? (string) $f['key'] : '';
    }

    /**
     * Väzobná tabuľka poľa [tabuľka, kľúč, druhý kľúč] alebo null.
     *
     * @param array<string,mixed> $f Definícia poľa.
     * @return array{0:string,1:string,2:string}|null
     */
    public static function pivot(array $f): ?array
    {
        $p = $f['pivot'] ?? null;
        if (!is_array($p) || !isset($p[0], $p[1], $p[2])) {
            return null;
        }
        return [(string) $p[0], (string) $p[1], (string) $p[2]];
    }

    /**
     * Či sa pole ukladá (pole html a pole len na čítanie nie).
     *
     * @param array<string,mixed> $f Definícia poľa.
     */
    public static function stored(array $f): bool
    {
        return 'html' !== self::type($f) && empty($f['readonly']);
    }

    /**
     * Očistí odoslanú hodnotu poľa podľa jeho typu.
     *
     * @param array<string,mixed> $f Definícia poľa.
     * @param mixed               $v Surová hodnota z formulára.
     * @return mixed Hodnota na uloženie do databázy.
     */
    public function sanitize(array $f, mixed $v): mixed
    {
        $s        = $this->k->get(Sanitizer::class);
        $nullable = !empty($f['nullable']);
        $str      = is_scalar($v) ? (string) $v : '';
        switch (self::type($f)) {
            case 'textarea':
                return $s->textarea($str);
            case 'number':
                return '' === $v || null === $v ? ($nullable ? null : 0) : (int) $str;
            case 'money':
            case 'decimal':
                return round((float) str_replace(',', '.', $str), 2);
            case 'checkbox':
                return $v ? 1 : 0;
            case 'select':
                return '' === $v || null === $v ? ($nullable ? null : '') : $s->text($str);
            case 'multi':
                return array_map(fn (mixed $x): int => is_scalar($x) ? (int) $x : 0, (array) $v);
            case 'color':
                $c = $s->hexColor($str);
                return '' === $c ? null : $c;
            case 'email':
                return $s->email($str);
            case 'url':
            case 'media':
                return $s->url($str);
            case 'datetime':
                $str = str_replace('T', ' ', $str);
                return preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/', $str) ? substr($str, 0, 16) . ':00' : null;
            case 'date':
                return preg_match('/^\d{4}-\d{2}-\d{2}$/', $str) ? $v : null;
            case 'hours':
                return self::hours(is_array($v) ? $v : []);
            default:
                return $s->text($str);
        }
    }

    /**
     * Pracovný čas z editora hodín ako JSON {custom, days} (ako Crud::parse_hours).
     *
     * @param array<mixed> $v Odoslané hodnoty editora (custom, days).
     */
    public static function hours(array $v): string
    {
        $days = is_array($v['days'] ?? null) ? $v['days'] : [];
        return (string) json_encode(['custom' => !empty($v['custom']), 'days' => Hours::parseDays($days)]);
    }

    /**
     * Možnosti výberu ako zoznam dvojíc [hodnota, text].
     *
     * @param array<string,mixed> $f Definícia poľa.
     * @return list<array{0:string,1:string}>
     */
    public function options(array $f): array
    {
        $opts = $f['options'] ?? [];
        if ($opts instanceof \Closure) {
            $opts = $opts();
        }
        $out = [];
        foreach (is_array($opts) ? $opts : [] as $value => $label) {
            $out[] = [(string) $value, is_scalar($label) ? (string) $label : ''];
        }
        return $out;
    }

    /**
     * Popis poľa pre formulár v API (bez funkcií, s možnosťami výberu a menou).
     *
     * @param array<string,mixed> $f Definícia poľa.
     * @return array<string,mixed>
     */
    public function meta(array $f): array
    {
        $type = self::type($f);
        $m    = [
            'key'   => self::key($f),
            'label' => is_scalar($f['label'] ?? null) ? (string) $f['label'] : '',
            'type'  => $type,
        ];
        foreach (['required', 'nullable', 'readonly'] as $flag) {
            if (!empty($f[$flag])) {
                $m[$flag] = true;
            }
        }
        foreach (['help', 'step', 'min', 'suffix'] as $key) {
            if (isset($f[$key]) && is_scalar($f[$key])) {
                $m[$key] = (string) $f[$key];
            }
        }
        if (isset($f['rows']) && is_numeric($f['rows'])) {
            $m['rows'] = (int) $f['rows'];
        }
        if ('select' === $type || 'multi' === $type) {
            $m['options'] = $this->options($f);
        }
        if ('checkbox' === $type) {
            $m['cb_label'] = is_scalar($f['cb_label'] ?? null) ? (string) $f['cb_label'] : __('Yes', 'rezervacie');
        }
        if ('money' === $type) {
            $m['currency'] = (string) $this->k->config()->get('currency', '€');
        }
        return $m;
    }

    /**
     * Hodnota poľa vo formulári: uložená hodnota, inak predvolená (väzba = zoznam ID, hodiny = objekt).
     *
     * @param array<string,mixed> $f   Definícia poľa.
     * @param array<string,mixed> $row Riadok záznamu (prázdny pri novom).
     */
    public function value(array $f, array $row): mixed
    {
        $key   = self::key($f);
        $pivot = self::pivot($f);
        if ($pivot) {
            return !empty($row['id'])
                ? $this->k->repo(Tables::class)->pivot($pivot[0], $pivot[1], (int) $row['id'], $pivot[2])
                : ($f['default'] ?? []);
        }
        $val = $row[$key] ?? ($f['default'] ?? '');
        if ('hours' === self::type($f)) {
            $data = is_array($val) ? $val : json_decode(is_string($val) ? $val : '', true);
            $data = is_array($data) ? $data : [];
            return [
                'custom' => !empty($data['custom']),
                'days'   => $data['days'] ?? $this->k->config()->get('hours', []),
            ];
        }
        return $val;
    }
}
