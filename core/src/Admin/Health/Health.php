<?php

/**
 * - Kontrola úplnosti katalógu: čo v nastavení služieb, prenájmov, doplnkov, otázok a pracovníkov chýba.
 * - Úrovne nálezov: error znamená, že sa nedá rezervovať, warn treba skontrolovať a info je odporúčanie.
 * - Nález má kľúče level, code, type, id, title, msg, url, quick a value v rovnakom tvare ako Health pluginu.
 * - Napojenie na cenník a stav stránky rezervácie dodá HealthExtras, ostatné údaje číta jadro z databázy.
 * - Nálezy sa počas jednej požiadavky pamätajú; issues(true) ich zostaví nanovo.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Health;

use Prenota\Core\Domain\Format;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\Tables;

use function Prenota\Core\__;

final class Health
{
    /**
     * Medzipamäť nálezov počas jednej požiadavky.
     *
     * @var list<array<string,mixed>>|null
     */
    private ?array $cache = null;

    public function __construct(private Kernel $k)
    {
    }

    /**
     * Popisy úrovní v poradí závažnosti.
     *
     * @return array<string,string>
     */
    public function levels(): array
    {
        return [
            'error' => __('Booking is not possible', 'rezervacie'),
            'warn'  => __('Needs completing / checking', 'rezervacie'),
            'info'  => __('Recommendation', 'rezervacie'),
        ];
    }

    /**
     * Nálezy zoradené podľa úrovne, typu a názvu.
     *
     * @param bool $fresh Ignorovať medzipamäť.
     * @return list<array<string,mixed>>
     */
    public function issues(bool $fresh = false): array
    {
        if (null !== $this->cache && !$fresh) {
            return $this->cache;
        }
        $out  = [];
        $add  = function (
            string $level,
            string $code,
            string $type,
            int $id,
            string $title,
            string $msg,
            string $url = '',
            string $quick = ''
        ) use (&$out): void {
            $out[] = [
                'level' => $level,
                'code'  => $code,
                'type'  => $type,
                'id'    => $id,
                'title' => $title,
                'msg'   => $msg,
                'url'   => $url,
                'quick' => $quick,
                'value' => '',
            ];
        };
        $urls = $this->k->urls();
        $edit = fn (string $page, int $id): string => $urls->admin($page, ['edit' => $id]);
        $db   = $this->k->repo(Tables::class);
        $x    = $this->k->get(HealthExtras::class);
        $pl   = $x->priceList();

        $services = $db->all('services', '1=1', 'priority DESC, name ASC');
        $sw       = $db->pivotMap('service_worker', 'service_id', 'worker_id');
        $sr       = $db->pivotMap('service_resource', 'service_id', 'resource_id');
        $activeW  = array_map('intval', array_column($db->all('workers', 'active = 1'), 'id'));
        $cats     = [];
        foreach ($db->all('categories') as $c) {
            $cats[(int) $c['id']] = $c;
        }
        $linked   = $pl['enabled'];
        $items    = $linked ? $x->priceListItems() : [];
        $bookable = [];
        $seen     = [];

        foreach ($services as $s) {
            $id     = (int) $s['id'];
            $name   = self::s($s['name']);
            $rental = 'rental' === $s['kind'];
            $page   = $rental ? 'rzv-rentals' : 'rzv-services';
            $cid    = (int) $s['cennik_id'];
            if ($cid) {
                $seen[$cid] = true;
            }
            if (!$s['active']) {
                continue;
            }
            $ok = true;
            if ((int) $s['duration'] <= 0) {
                $ok = false;
                $add('error', 'no_duration', 'service', $id, $name, __('Duration is missing', 'rezervacie') . ($cid
                    ? __(' – it is not filled in the price list. Fill it in here', 'rezervacie')
                        . ($pl['two_way'] ? __(' (it will also be written to the price list)', 'rezervacie') : '')
                        . __(' or in the price list.', 'rezervacie')
                    : '.'), $edit($page, $id), 'duration');
            }
            if ($rental && empty($sr[$id])) {
                $ok = false;
                $msg = __('The rental has no item / room assigned.', 'rezervacie');
                $add('error', 'no_resource', 'service', $id, $name, $msg, $edit($page, $id));
            }
            if (!$rental && !array_intersect($sw[$id] ?? [], $activeW)) {
                $ok = false;
                // Bez jediného pracovníka stačí jedno spoločné upozornenie (nižšie), nie riadok pri každej službe.
                if ($activeW) {
                    $add('error', 'no_worker', 'service', $id, $name, __(
                        'No active staff member performs this service. '
                        . 'Assign it under the staff member (What they do).',
                        'rezervacie'
                    ), $urls->admin('rzv-workers'));
                }
            }
            $priceText = self::s($s['price_text']);
            [$parsed]  = self::parsePrice($priceText);
            if ($cid && null === $parsed && (float) $s['price'] <= 0 && '' !== trim($priceText)) {
                $add('warn', 'no_price', 'service', $id, $name, sprintf(
                    /* translators: %s: price text from the price list. */
                    __(
                        'The price in the price list is not a number ("%s"). '
                        . 'Fill in the amount the booking should use.',
                        'rezervacie'
                    ),
                    $priceText
                ), $edit($page, $id), 'price');
            } elseif ((float) $s['price'] <= 0 && !$cid) {
                $msg = __('The price is 0 – if the service is free, that is fine.', 'rezervacie');
                $add('info', 'zero_price', 'service', $id, $name, $msg, $edit($page, $id), 'price');
            }
            if ($s['price_from']) {
                $add('info', 'price_from', 'service', $id, $name, sprintf(
                    /* translators: %s: starting price. */
                    __('The price is "from %s" – the booking uses this base amount.', 'rezervacie'),
                    $this->k->get(Format::class)->money($s['price'])
                ), $edit($page, $id));
            }
            if (!$s['category_id'] || !isset($cats[(int) $s['category_id']])) {
                $msg = __('Has no category – it will show in the "Other" group on the form.', 'rezervacie');
                $add('info', 'no_category', 'service', $id, $name, $msg, $urls->admin('rzv-catalog'));
            }
            if ($linked && $cid && !isset($items[$cid])) {
                $add('warn', 'orphan', 'service', $id, $name, __(
                    'The row is no longer in the price list (deleted). The service will be removed at the next sync; '
                    . 'disconnect it if you want to keep it as a custom service.',
                    'rezervacie'
                ), $edit($page, $id));
            } elseif ($linked && $cid && 'skip' === $items[$cid]['mode']) {
                $add('info', 'skipped', 'service', $id, $name, sprintf(
                    /* translators: %s: price list group name. */
                    __(
                        'The price list group "%s" is set to "Do not import" – the service is no longer updated '
                        . 'from the price list.',
                        'rezervacie'
                    ),
                    self::s($items[$cid]['group'] ?? '')
                ), $urls->admin('rzv-cennik'));
            }
            if ($ok && $s['visible']) {
                $bookable[(int) $s['category_id']] = true;
            }
        }

        // Cenník: nové riadky, ktoré ešte nie sú prebraté, a vlastné služby v prepojených kategóriách.
        if ($linked) {
            foreach ($db->all('addons', 'cennik_id IS NOT NULL', 'id ASC') as $a) {
                $seen[(int) $a['cennik_id']] = true;
                if (!isset($items[(int) $a['cennik_id']]) && $a['active']) {
                    $add('warn', 'orphan', 'addon', (int) $a['id'], self::s($a['name']), __(
                        'The row is no longer in the price list. Deactivate or edit the add-on.',
                        'rezervacie'
                    ), $edit('rzv-addons', (int) $a['id']));
                }
            }
            $missing = [];
            foreach ($items as $it) {
                if ('skip' !== $it['mode'] && empty($seen[(int) $it['id']])) {
                    $missing[] = self::itemName($it);
                }
            }
            if ($missing) {
                $add('warn', 'not_imported', 'cennik', 0, __('Price list', 'rezervacie'), sprintf(
                    /* translators: 1: number of rows, 2: list of names, 3: ellipsis if the list is truncated. */
                    __('The price list has %1$d rows not yet in bookings: %2$s%3$s. Run the sync.', 'rezervacie'),
                    count($missing),
                    implode(', ', array_slice($missing, 0, 5)),
                    count($missing) > 5 ? '…' : ''
                ), $urls->admin('rzv-cennik'));
            }
            if (!$pl['writable']) {
                $add('warn', 'cennik_old', 'cennik', 0, __('Price list', 'rezervacie'), __(
                    'The Listino (BS Cenník) plugin is an older version (no duration or write-back). '
                    . 'Update it to 2.3 or newer.',
                    'rezervacie'
                ), $x->priceListUpdateUrl());
            }
            if ($pl['two_way']) {
                foreach ($services as $s) {
                    $c = $cats[(int) $s['category_id']] ?? null;
                    if (!$s['active'] || $s['cennik_id'] || !$c || !$c['cennik_ref'] || 'service' !== $s['kind']) {
                        continue;
                    }
                    $url = $x->priceListAddUrl((int) $s['id']);
                    if ('' === $url) {
                        // Cenník nevie pridať riadok, vlastná služba sa preto nehlási.
                        break;
                    }
                    $add('info', 'not_in_cennik', 'service', (int) $s['id'], self::s($s['name']), __(
                        'Custom service in a category linked to the price list – '
                        . 'it is not in the price list on the site.',
                        'rezervacie'
                    ), $url);
                }
            }
        } elseif ($pl['available']) {
            $add('info', 'cennik_off', 'cennik', 0, __('Price list', 'rezervacie'), __(
                'The Listino plugin is active on the site – categories, services, prices and duration '
                . 'can be imported from it.',
                'rezervacie'
            ), $urls->admin('rzv-cennik'));
        }

        foreach ($db->all('addons', 'active = 1') as $a) {
            $aid = (int) $a['id'];
            if ('selected' === $a['applies'] && !$db->pivot('service_addon', 'addon_id', $aid, 'service_id')) {
                $add('warn', 'addon_unused', 'addon', $aid, self::s($a['name']), __(
                    'The add-on is not assigned to any service – the customer will not see it.',
                    'rezervacie'
                ), $edit('rzv-addons', $aid));
            }
            $priceText = self::s($a['price_text']);
            [$parsed]  = self::parsePrice($priceText);
            if ($a['cennik_id'] && null === $parsed && (float) $a['price'] <= 0 && '' !== trim($priceText)) {
                $add('warn', 'no_price', 'addon', $aid, self::s($a['name']), sprintf(
                    /* translators: %s: price text from the price list. */
                    __('The price in the price list is not a number ("%s"). Fill in the amount.', 'rezervacie'),
                    $priceText
                ), $edit('rzv-addons', $aid), 'price');
            }
        }

        foreach ($db->all('fields', 'active = 1') as $f) {
            $fid   = (int) $f['id'];
            $label = self::s($f['label']);
            $lines = preg_split('/\r?\n/', self::s($f['options'])) ?: [];
            $opts  = array_values(array_filter(array_map('trim', $lines)));
            if (in_array($f['type'], ['select', 'radio', 'checkbox'], true) && count($opts) < 2) {
                $msg = __('A choice question needs at least two options.', 'rezervacie');
                $add('error', 'field_options', 'field', $fid, $label, $msg, $edit('rzv-fields', $fid));
            }
            $valid  = 'yesno' === $f['type'] ? ['Áno', 'Nie'] : $opts;
            $expect = self::s($f['expect']);
            if (
                '' !== $expect && in_array($f['type'], ['select', 'radio', 'yesno'], true)
                && !in_array($expect, $valid, true)
            ) {
                $add('error', 'field_expect', 'field', $fid, $label, sprintf(
                    /* translators: %s: required answer value. */
                    __(
                        'The required answer ("%s") is not among the options – nobody could pass this question.',
                        'rezervacie'
                    ),
                    $expect
                ), $edit('rzv-fields', $fid));
            }
            if ('selected' === $f['applies'] && !$db->pivot('service_field', 'field_id', $fid, 'service_id')) {
                $msg = __('The question is not assigned to any service.', 'rezervacie');
                $add('warn', 'field_unused', 'field', $fid, $label, $msg, $edit('rzv-fields', $fid));
            }
        }

        $ws = $db->pivotMap('service_worker', 'worker_id', 'service_id');
        foreach ($db->all('workers', 'active = 1') as $w) {
            if (empty($ws[(int) $w['id']])) {
                $add('warn', 'worker_idle', 'worker', (int) $w['id'], self::s($w['name']), __(
                    'The staff member does not perform any service – set what they do.',
                    'rezervacie'
                ), $edit('rzv-workers', (int) $w['id']));
            }
        }
        if (!$activeW && array_filter($services, fn (array $s): bool => 'service' === $s['kind'] && $s['active'])) {
            $msg = __('No active staff member is set.', 'rezervacie');
            $add('error', 'no_workers', 'worker', 0, __('Staff', 'rezervacie'), $msg, $urls->admin('rzv-workers', [
                'new' => 1,
            ]));
        }

        foreach ($cats as $c) {
            $kids = array_filter(
                $cats,
                fn (array $k): bool => (int) $k['parent_id'] === (int) $c['id'] && !empty($bookable[(int) $k['id']])
            );
            if ($c['visible'] && empty($bookable[(int) $c['id']]) && !$kids) {
                $add('info', 'cat_empty', 'category', (int) $c['id'], self::s($c['name']), __(
                    'The category has no bookable service – it will not show on the form.',
                    'rezervacie'
                ), $urls->admin('rzv-catalog'));
            }
        }

        $pageId = (int) $this->k->config()->get('booking_page');
        $state  = $x->bookingPage($pageId);
        if (null !== $state && (!$pageId || !$state['published'])) {
            $add('warn', 'no_page', 'settings', 0, __('Booking page', 'rezervacie'), __(
                'The page with the [rezervacie] form is not published – links from e-mails will not work.',
                'rezervacie'
            ), $pageId ? $state['edit'] : $urls->admin('rzv-settings'));
        }

        $rank = array_flip(array_keys($this->levels()));
        usort($out, fn (array $a, array $b): int => $rank[$a['level']] <=> $rank[$b['level']]
            ?: strcmp((string) $a['type'], (string) $b['type'])
            ?: strcasecmp((string) $a['title'], (string) $b['title']));
        $this->cache = $out;
        return $out;
    }

    /**
     * Počty čerstvých nálezov podľa úrovne.
     *
     * @return array{error:int,warn:int,info:int}
     */
    public function counts(): array
    {
        $n = ['error' => 0, 'warn' => 0, 'info' => 0];
        foreach ($this->issues(true) as $i) {
            $level = (string) $i['level'];
            if (isset($n[$level])) {
                ++$n[$level];
            }
        }
        return ['error' => $n['error'], 'warn' => $n['warn'], 'info' => $n['info']];
    }

    /**
     * Chyby a upozornenia pre služby podľa ID (do editora Služby a kategórie), z medzipamäte.
     *
     * @return array<int,list<array{level:string,msg:string}>>
     */
    public function byService(): array
    {
        $out = [];
        foreach ($this->issues() as $i) {
            if ('service' === $i['type'] && 'info' !== $i['level']) {
                $out[$i['id']][] = ['level' => $i['level'], 'msg' => $i['msg']];
            }
        }
        return $out;
    }

    /**
     * Číslo z textu ceny („od 50 €“, „1 200 €“, „50 – 80 €“, „dohodou“) ako Cennik::parse_price pluginu.
     *
     * @return array{0:float|null,1:bool} Suma (null, ak sa nedá určiť) a príznak „cena od“.
     */
    public static function parsePrice(string $text): array
    {
        $t = trim(str_replace("\xc2\xa0", ' ', strtolower($text)));
        if ('' === $t) {
            return [null, false];
        }
        if (preg_match('/zdarma|zadarmo|bezplat|gratis/', $t)) {
            return [0.0, false];
        }
        $t    = (string) preg_replace('/(?<=\d) (?=\d{3}(\D|$))/', '', $t);
        $from = (bool) preg_match('/^od\b|\d\s*[-–—]\s*\d|\d\s*\+/u', $t);
        if (preg_match('/(\d+(?:[.,]\d{1,2})?)/', $t, $m)) {
            return [(float) str_replace(',', '.', $m[1]), $from];
        }
        return [null, false];
    }

    /**
     * Názov služby z riadku cenníka (tučná časť a doplnok, najviac 190 znakov).
     *
     * @param array<string,mixed> $it Riadok cenníka.
     */
    private static function itemName(array $it): string
    {
        return mb_substr(trim(self::s($it['nazov'] ?? '') . ' ' . self::s($it['popis'] ?? '')), 0, 190);
    }

    /**
     * Hodnota ako reťazec (null a polia sú prázdny reťazec).
     */
    private static function s(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }
}
