<?php

/**
 * - Spoločné časti obrazoviek služieb, prenájmov, kategórií, pracovníkov, zákazníkov a ďalších číselníkov.
 * - Voľby výberu, mená z väzieb a bunky áno/nie a so sumou robia to isté ako Admin::opts a definície pluginu.
 * - Prepojenie s cenníkom robí to isté ako Catalog::saved, guard_linked, source_badge a linked_notice pluginu.
 * - Stav cenníka a zápis do neho dodá Catalog\CatalogExtras, odkaz na odpojenie dodá RecordExtras.
 * - Strom pravidiel pracovníka a výber kategórie služby robia to isté ako Catalog::skills_tree a category_options.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Records;

use Prenota\Core\Catalog\CatalogExtras;
use Prenota\Core\Catalog\Tree;
use Prenota\Core\Domain\Format;
use Prenota\Core\Domain\Skills;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Text\Html;

use function Prenota\Core\__;

final class Support
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Riadky tabuľky ako voľby výberu: ID => hodnota stĺpca $label.
     *
     * @param string      $where Pevná podmienka WHERE z kódu.
     * @param string|null $order Radenie; predvolene podľa $label a ID.
     * @return array<int,string>
     */
    public function opts(string $table, string $label = 'name', string $where = '1=1', ?string $order = null): array
    {
        $out = [];
        foreach ($this->k->repo(Tables::class)->all($table, $where, $order ?? $label . ' ASC, id ASC') as $r) {
            $out[self::i($r['id'])] = self::s($r[$label] ?? '');
        }
        return $out;
    }

    /**
     * Mená z volieb pre ID z väzby, spojené čiarkou v poradí volieb (neescapované).
     *
     * @param array<int,string> $opts Voľby ID => meno.
     * @param list<int>         $ids  ID z väzby.
     */
    public static function names(array $opts, array $ids): string
    {
        return implode(', ', array_intersect_key($opts, array_flip($ids)));
    }

    /**
     * ID druhej strany väzby.
     *
     * @return list<int>
     */
    public function pivot(string $table, string $key, int $id, string $other): array
    {
        return $this->k->repo(Tables::class)->pivot($table, $key, $id, $other);
    }

    /**
     * Bunka áno/nie pre stĺpec $key.
     *
     * @return \Closure(array<string,mixed>):string
     */
    public static function yes(string $key): \Closure
    {
        return fn (array $r): string => !empty($r[$key]) ? '✓' : '—';
    }

    /**
     * Bunka so sumou zo stĺpca $key.
     *
     * @return \Closure(array<string,mixed>):string
     */
    public function money(string $key): \Closure
    {
        return fn (array $r): string => Html::esc($this->k->get(Format::class)->money($r[$key] ?? 0));
    }

    /**
     * Po uložení záznamu: zápis do cenníka, prepočet pracovníkov a nová revízia stromu.
     *
     * @param string $table Tabuľka: services, addons, categories alebo workers.
     */
    public function saved(string $table, int $id): void
    {
        if ($id && in_array($table, ['services', 'addons'], true)) {
            $this->k->get(CatalogExtras::class)->push([[$table, $id]]);
        }
        $this->k->get(Skills::class)->rebuild();
        $this->k->get(Tree::class)->bump();
    }

    /**
     * Pri jednosmernom preberaní z cenníka nedovolí zmeniť názov, cenu a trvanie prepojeného záznamu.
     *
     * @param string              $table Tabuľka: services alebo addons.
     * @param array<string,mixed> $data  Ukladané údaje.
     * @return array<string,mixed>
     */
    public function guardLinked(string $table, array $data, int $id): array
    {
        $row = $id ? $this->k->repo(Tables::class)->row($table, $id) : null;
        if (!$row || empty($row['cennik_id'])) {
            return $data;
        }
        $pl = $this->k->get(CatalogExtras::class)->priceList();
        if (!$pl['enabled'] || $pl['two_way']) {
            return $data;
        }
        foreach (['name', 'price', 'price_from'] as $key) {
            if (array_key_exists($key, $data) && array_key_exists($key, $row)) {
                $data[$key] = $row[$key];
            }
        }
        if ($this->k->get(RecordExtras::class)->priceListDuration(self::i($row['cennik_id']))) {
            $data['duration'] = $row['duration'];
        }
        return $data;
    }

    /**
     * Značka „cenník“ pri zázname prepojenom s cenníkom.
     *
     * @param array<string,mixed> $row Riadok služby alebo doplnku.
     */
    public static function sourceBadge(array $row): string
    {
        if (empty($row['cennik_id'])) {
            return '';
        }
        /* translators: %d: price list row number */
        $title = sprintf(__('Linked to price list, row %d', 'rezervacie'), self::i($row['cennik_id']));
        return ' <span class="rzv-src" title="' . Html::attr($title) . '">'
            . Html::esc(__('price list', 'rezervacie')) . '</span>';
    }

    /**
     * Oznam vo formulári záznamu prepojeného s cenníkom (pri novom zázname prázdny).
     *
     * @param string              $table Tabuľka: services alebo addons.
     * @param array<string,mixed> $row   Riadok záznamu.
     */
    public function linkedNotice(string $table, array $row): string
    {
        if (empty($row['cennik_id'])) {
            return '';
        }
        $pl     = $this->k->get(CatalogExtras::class)->priceList();
        $unlink = $this->k->get(RecordExtras::class)->unlinkUrl($table, self::i($row['id'] ?? 0));
        $text   = $pl['two_way']
            ? __('A change to the name, price, or duration also writes to the price list on the site.', 'rezervacie')
            : ($pl['enabled']
                // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
                ? __('The name and price come from the price list. Change them there. Add the duration here while it is missing from the price list.', 'rezervacie')
                : __('The connection to the price list is off.', 'rezervacie'));
        /* translators: %d: price list row number */
        $note = sprintf(__('row %d', 'rezervacie'), self::i($row['cennik_id']));
        if ('' !== self::s($row['price_text'] ?? '')) {
            $note = sprintf(
                /* translators: 1: row note (e.g. "row 12"), 2: price shown in the price list */
                __('%1$s, price in price list: "%2$s"', 'rezervacie'),
                $note,
                Html::esc(self::s($row['price_text']))
            );
        }
        $confirm = __('Unlink from the price list? The record stays as its own and stops updating.', 'rezervacie');
        return '<div class="notice notice-info inline"><p><strong>'
            . Html::esc(__('Linked to price list', 'rezervacie')) . '</strong> (' . $note . '). ' . Html::esc($text)
            . ' <a href="' . Html::url($unlink) . '" onclick="return confirm(\'' . Html::js($confirm) . '\')">'
            . Html::esc(__('Unlink', 'rezervacie')) . '</a></p></div>';
    }

    /**
     * Kategórie pre výber v službe: hlavné a pod nimi odsadené podkategórie, potom ostatné.
     *
     * @return array<int,string>
     */
    public function categoryOptions(): array
    {
        $cats = $this->k->repo(Tables::class)->all('categories', '1=1', 'priority DESC, name ASC');
        $out  = [];
        foreach ($cats as $c) {
            if (!$c['parent_id']) {
                $out[self::i($c['id'])] = self::s($c['name']);
                foreach ($cats as $k) {
                    if (self::i($k['parent_id']) === self::i($c['id'])) {
                        $out[self::i($k['id'])] = '— ' . self::s($k['name']);
                    }
                }
            }
        }
        foreach ($cats as $c) {
            $out += [self::i($c['id']) => self::s($c['name'])];
        }
        return $out;
    }

    /**
     * Strom kategórií a služieb so zaškrtávaním pre pravidlo „čo pracovník robí“.
     *
     * @param array<string,mixed> $row Riadok pracovníka (prázdny pri novom).
     */
    public function skillsTree(array $row): string
    {
        $rules = !empty($row['id'])
            ? $this->k->get(Skills::class)->rules(self::i($row['id']))
            : ['cat' => [], 'svc' => []];
        $tree  = $this->k->get(Tree::class)->get();
        $h     = '<div class="rzv-skills" data-mode="#rzv-f-skill_mode"><p class="rzv-skills__legend"></p><ul>';
        foreach (is_array($tree['categories'] ?? null) ? $tree['categories'] : [] as $c) {
            $h .= $this->skillsCategory($c, $rules);
        }
        $orphans = is_array($tree['uncategorized'] ?? null) ? $tree['uncategorized'] : [];
        if ($orphans) {
            $h .= '<li class="rzv-skills__cat"><strong>' . Html::esc(__('No category', 'rezervacie')) . '</strong><ul>'
                . $this->skillsServices($orphans, $rules) . '</ul></li>';
        }
        return $h . '</ul></div>';
    }

    /**
     * Položka kategórie v strome pravidiel aj s podkategóriami.
     *
     * @param mixed                                $c     Uzol kategórie zo stromu.
     * @param array{cat:list<int>,svc:list<int>} $rules Pravidlá pracovníka.
     */
    private function skillsCategory(mixed $c, array $rules): string
    {
        $c     = is_array($c) ? $c : [];
        $inner = $this->skillsServices(is_array($c['services'] ?? null) ? $c['services'] : [], $rules);
        foreach (is_array($c['children'] ?? null) ? $c['children'] : [] as $k) {
            $inner .= $this->skillsCategory($k, $rules);
        }
        $id = self::i($c['id'] ?? 0);
        return '<li class="rzv-skills__cat"><label><input type="checkbox" class="rzv-skills__catbox"'
            . ' name="f[rules][cat][]" value="' . $id . '"' . self::checked(in_array($id, $rules['cat'], true)) . '>'
            . ' <strong>' . Html::esc(self::s($c['name'] ?? '')) . '</strong> <span class="rzv-muted">'
            . Html::esc(__('– whole category', 'rezervacie')) . '</span></label><ul>' . $inner . '</ul></li>';
    }

    /**
     * Služby (nie prenájmy) v strome pravidiel.
     *
     * @param array<mixed>                         $rows  Služby zo stromu.
     * @param array{cat:list<int>,svc:list<int>} $rules Pravidlá pracovníka.
     */
    private function skillsServices(array $rows, array $rules): string
    {
        $h = '';
        foreach ($rows as $s) {
            if (!is_array($s) || 'service' !== ($s['kind'] ?? null)) {
                continue;
            }
            $id = self::i($s['id'] ?? 0);
            $h .= '<li><label><input type="checkbox" name="f[rules][svc][]" value="' . $id . '"'
                . self::checked(in_array($id, $rules['svc'], true)) . '> ' . Html::esc(self::s($s['name'] ?? ''))
                . (!empty($s['active']) ? '' : ' <em>' . Html::esc(__('(inactive)', 'rezervacie')) . '</em>')
                . '</label></li>';
        }
        return $h;
    }

    /**
     * Atribút checked ako funkcia checked() WordPressu.
     */
    private static function checked(bool $on): string
    {
        return $on ? " checked='checked'" : '';
    }

    public static function s(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    /**
     * Celé číslo ako (int) v PHP (nie skalárna hodnota = 0).
     */
    public static function i(mixed $v): int
    {
        return is_scalar($v) ? (int) $v : 0;
    }
}
