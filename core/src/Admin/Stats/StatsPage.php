<?php

/**
 * - Stránka Štatistiky v administrácii: KPI, rezervácie po dňoch, pracovníci, služby, heatmapa, stavy a zákazníci.
 * - Robí to isté ako Stats::render pluginu pred F8e, výsledok však vracia ako dáta pre admin-ui.
 * - Obdobie určí vlastný rozsah od – do alebo predvoľba; bez platného rozsahu platí predvoľba „This month“.
 * - Čísla, sumy a dátumy sformátuje server v jazyku webu, admin-ui ich len vypíše.
 * - Čísla a sumy sú čistý text: entity HTML z formátu webu (WordPress: medzera tisícov &nbsp;) sa dekódujú.
 * - Tlačidlo „Last 30 days“ nie je zvýraznené nikdy, lebo kľúč 30 je v poli PHP celé číslo (rovnako ako pred F8e).
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Stats;

use Prenota\Core\Domain\Booking;
use Prenota\Core\Domain\Format;
use Prenota\Core\Domain\Slots;
use Prenota\Core\Kernel;
use Prenota\Core\Settings\Sanitizer;
use Prenota\Core\Storage\Repository\StatsRepository;
use Prenota\Core\Storage\Repository\Tables;

use function Prenota\Core\__;
use function Prenota\Core\_n;
use function Prenota\Core\_x;

final class StatsPage
{
    /** Najviac dní v grafe po dňoch. */
    private const MAX_DAYS = 400;

    /** Popis pod stĺpcom grafu je len pri období s najviac toľkými dňami. */
    private const LABEL_DAYS = 45;

    public function __construct(private Kernel $k)
    {
    }

    /**
     * Obdobie z parametrov adresy (preset, from, to) ako Stats::range pluginu.
     *
     * Vlastný rozsah platí, ak sú obe hodnoty dátum Y-m-d; opačné poradie sa vymení.
     * custom je true, ak parameter from nie je prázdny (vtedy nie je zvýraznená žiadna predvoľba).
     *
     * @return array{from:string,to:string,preset:string,custom:bool,
     *     presets:array<int|string,array{0:string,1:\DateTimeImmutable,2:\DateTimeImmutable}>}
     */
    public function range(string $preset, string $from, string $to): array
    {
        $tz      = $this->k->clock()->timezone();
        $today   = new \DateTimeImmutable($this->k->localNow('Y-m-d'), $tz);
        $year    = (int) $today->format('Y');
        $presets = [
            'month'      => [
                __('This month', 'rezervacie'),
                $today->modify('first day of this month'),
                $today->modify('last day of this month'),
            ],
            'last_month' => [
                __('Last month', 'rezervacie'),
                $today->modify('first day of last month'),
                $today->modify('last day of last month'),
            ],
            '30'         => [__('Last 30 days', 'rezervacie'), $today->modify('-29 days'), $today],
            'next30'     => [__('Next 30 days', 'rezervacie'), $today, $today->modify('+29 days')],
            'year'       => [
                __('This year', 'rezervacie'),
                $today->setDate($year, 1, 1),
                $today->setDate($year, 12, 31),
            ],
        ];
        $custom = '' !== $from && '0' !== $from;
        $p      = (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($preset));
        $san    = $this->k->get(Sanitizer::class);
        $f      = $san->text($from);
        $t      = $san->text($to);
        $f      = preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) ? $f : null;
        $t      = preg_match('/^\d{4}-\d{2}-\d{2}$/', $t) ? $t : null;
        if (null === $f || null === $t) {
            $p = isset($presets[$p]) ? $p : 'month';
            $f = $presets[$p][1]->format('Y-m-d');
            $t = $presets[$p][2]->format('Y-m-d');
        }
        if ($t < $f) {
            [$f, $t] = [$t, $f];
        }
        return ['from' => $f, 'to' => $t, 'preset' => $p, 'custom' => $custom, 'presets' => $presets];
    }

    /**
     * Všetko pre stránku Štatistiky ako hotové texty.
     *
     * @return array<string,mixed>
     */
    public function data(string $preset, string $from, string $to): array
    {
        $range = $this->range($preset, $from, $to);
        $from  = $range['from'];
        $to    = $range['to'];
        $start = $from . ' 00:00:00';
        $end   = $this->day($to)->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
        $repo  = $this->k->repo(StatsRepository::class);

        $byStatus = [];
        foreach ($repo->statusCounts($start, $end) as $r) {
            $byStatus[(string) $r['status']] = self::i($r['n']);
        }
        $buttons = [];
        foreach ($range['presets'] as $key => [$label]) {
            $buttons[] = [
                'key'     => (string) $key,
                'label'   => $label,
                'query'   => ['preset' => (string) $key],
                // Ako pred F8e: kľúč 30 je celé číslo a s reťazcom predvoľby sa nezhoduje nikdy.
                'primary' => is_string($key) && $key === $range['preset'] && !$range['custom'],
            ];
        }
        return [
            'title'     => __('Statistics', 'rezervacie'),
            'page'      => 'rzv-stats',
            'presets'   => $buttons,
            'from'      => $from,
            'to'        => $to,
            'labels'    => [
                'from' => __('From', 'rezervacie'),
                'to'   => __('To', 'rezervacie'),
                'show' => __('Show', 'rezervacie'),
            ],
            'kpis'      => $this->kpis($repo, $start, $end, $byStatus),
            'bars'      => $this->bars($repo, $from, $to, $start, $end),
            'staff'     => $this->staff($repo, $from, $to, $start, $end),
            'services'  => $this->services($repo, $start, $end),
            'heat'      => $this->heat($repo, $start, $end),
            'statuses'  => $this->statuses($byStatus),
            'customers' => $this->customers($repo, $start, $end),
        ];
    }

    /**
     * Minúty pracovného času pracovníka v období od – do vrátane (bez blokácií, orientačne).
     *
     * Pracovný čas je vlastný čas pracovníka alebo čas prevádzky (Slots::workerHours).
     */
    public function availableMinutes(int $workerId, string $from, string $to): int
    {
        $w = $this->k->repo(Tables::class)->row('workers', $workerId);
        if (!$w) {
            return 0;
        }
        $hours = $this->k->get(Slots::class)->workerHours($w);
        $sum   = 0;
        $d     = $this->day($from);
        $last  = $this->day($to);
        while ($d <= $last) {
            $day = $hours[(int) $d->format('N')] ?? null;
            if (is_array($day) && !empty($day['open'])) {
                foreach ((array) ($day['intervals'] ?? []) as $iv) {
                    if (is_array($iv)) {
                        $sum += max(0, self::minutes($iv[1] ?? '') - self::minutes($iv[0] ?? ''));
                    }
                }
            }
            $d = $d->modify('+1 day');
        }
        return $sum;
    }

    /**
     * Karty KPI ako trojice [popis, hodnota, poznámka].
     *
     * @param array<string,int> $byStatus Počet rezervácií podľa stavu.
     * @return list<array{0:string,1:string,2:string}>
     */
    private function kpis(StatsRepository $repo, string $start, string $end, array $byStatus): array
    {
        $total     = array_sum($byStatus);
        $kpi       = $repo->kpi($start, $end) ?? [];
        $n         = self::i($kpi['n'] ?? 0);
        $rev       = self::f($kpi['rev'] ?? 0);
        $vouchers  = $repo->vouchers($start, $end) ?? [];
        $rating    = $repo->ratings($start, $end) ?? [];
        $ratings   = self::i($rating['n'] ?? 0);
        $cancelled = $byStatus['cancelled'] ?? 0;
        $noShow    = $byStatus['no_show'] ?? 0;
        $held      = $noShow + ($byStatus['completed'] ?? 0) + ($byStatus['confirmed'] ?? 0);
        $cancel    = $total ? round(100 * $cancelled / $total, 1) : 0;
        $noShowPct = $total ? round(100 * $noShow / max(1, $held), 1) : 0;
        $online    = $n ? (int) round(100 * self::f($kpi['web'] ?? 0) / $n) : 0;
        return [
            [
                __('Bookings', 'rezervacie'),
                (string) $n,
                /* translators: %d: total number of bookings, including cancelled */
                sprintf(__('%d including cancelled', 'rezervacie'), $total),
            ],
            [
                __('Revenue (after discounts)', 'rezervacie'),
                $this->money($rev),
                /* translators: %s: average revenue per booking, formatted as money */
                sprintf(__('average %s', 'rezervacie'), $this->money($n ? $rev / $n : 0)),
            ],
            [
                __('Payments received', 'rezervacie'),
                $this->money($repo->paymentsTotal($start, $end)),
                __('online, by transfer and on site', 'rezervacie'),
            ],
            [
                __('Customers', 'rezervacie'),
                (string) self::i($kpi['cust'] ?? 0),
                sprintf(
                    /* translators: 1: number of new customers, 2: number of returning customers */
                    __('%1$d new, %2$d returning', 'rezervacie'),
                    self::i($repo->newCustomers($start, $end)),
                    self::i($repo->returningCustomers($start, $end))
                ),
            ],
            [
                __('Cancelled', 'rezervacie'),
                $this->number($cancel, 1) . ' %',
                /* translators: %d: number of cancelled bookings */
                sprintf(_n('%d booking', '%d bookings', $cancelled, 'rezervacie'), $cancelled),
            ],
            [
                __('No-shows', 'rezervacie'),
                $this->number($noShowPct, 1) . ' %',
                /* translators: %d: number of no-show bookings */
                sprintf(_n('%d booking', '%d bookings', $noShow, 'rezervacie'), $noShow),
            ],
            [__('Online', 'rezervacie'), $online . ' %', __('bookings via the web', 'rezervacie')],
            [
                __('Vouchers', 'rezervacie'),
                $this->money($vouchers['s'] ?? 0),
                /* translators: %d: number of vouchers sold */
                sprintf(__('%d sold', 'rezervacie'), self::i($vouchers['n'] ?? 0)),
            ],
            [
                __('Discount codes', 'rezervacie'),
                (string) self::i($repo->couponsUsed($start, $end)),
                __('used in bookings', 'rezervacie'),
            ],
            [
                __('Rating', 'rezervacie'),
                $ratings ? $this->number(self::f($rating['a'] ?? 0), 1) . ' ★' : '—',
                /* translators: %d: number of ratings */
                sprintf(_n('%d rating', '%d ratings', $ratings, 'rezervacie'), $ratings),
            ],
        ];
    }

    /**
     * Graf rezervácií po dňoch: najviac 400 dní, popis dňa len pri období do 45 dní.
     *
     * @return array{title:string,aria:string,items:list<array{title:string,height:int,label:string,weekend:bool}>}
     */
    private function bars(StatsRepository $repo, string $from, string $to, string $start, string $end): array
    {
        $perDay = [];
        foreach ($repo->perDay($start, $end) as $r) {
            $perDay[(string) $r['d']] = [self::i($r['n']), $r['rev']];
        }
        $days = [];
        $d    = $this->day($from);
        $last = $this->day($to);
        while ($d <= $last && count($days) < self::MAX_DAYS) {
            $days[$d->format('Y-m-d')] = $perDay[$d->format('Y-m-d')] ?? [0, 0];
            $d                         = $d->modify('+1 day');
        }
        $max   = max(1, ...array_values(array_map(fn(array $x): int => $x[0], $days ?: [[1, 0]])));
        $fmt   = $this->k->get(Format::class);
        $items = [];
        foreach ($days as $key => [$n, $rev]) {
            $ts      = $fmt->ts($key . ' 12:00:00');
            $items[] = [
                'title'   => sprintf(
                    /* translators: 1: date, 2: number of bookings, 3: revenue formatted as money */
                    __('%1$s: %2$d bookings, %3$s', 'rezervacie'),
                    $fmt->date('D ' . _x('n/j', 'short date format', 'rezervacie'), $ts),
                    $n,
                    $this->money($rev)
                ),
                'height'  => (int) round(100 * $n / $max),
                'label'   => count($days) <= self::LABEL_DAYS ? $fmt->date('j.', $ts) : '',
                'weekend' => in_array((int) $fmt->date('N', $ts), [6, 7], true),
            ];
        }
        return [
            'title' => __('Bookings by day', 'rezervacie'),
            'aria'  => __('Number of bookings by day', 'rezervacie'),
            'items' => $items,
        ];
    }

    /**
     * Pracovníci s tržbou a vyťaženosťou (odpracované a dostupné hodiny).
     *
     * @return array{title:string,columns:list<string>,rows:list<array<string,mixed>>}
     */
    private function staff(StatsRepository $repo, string $from, string $to, string $start, string $end): array
    {
        $rows = [];
        foreach ($repo->workerStats($start, $end) as $w) {
            $id     = self::i($w['id']);
            $mins   = self::f($w['mins']);
            $avail  = $this->availableMinutes($id, $from, $to);
            $rating = $repo->workerRating($id);
            $rows[] = [
                'name'      => (string) $w['name'],
                'bookings'  => self::i($w['n']),
                'revenue'   => $this->money($w['rev']),
                'util'      => $avail ? (int) min(100, round(100 * $mins / $avail)) : 0,
                'worked'    => $this->number($mins / 60, 1),
                'available' => $this->number($avail / 60, 0),
                'rating'    => $rating ? $this->number((float) $rating, 1) . ' ★' : '—',
            ];
        }
        return [
            'title'   => __('Staff', 'rezervacie'),
            'columns' => [
                __('Staff member', 'rezervacie'),
                __('Bookings', 'rezervacie'),
                __('Revenue', 'rezervacie'),
                __('Utilization', 'rezervacie'),
                __('Rating', 'rezervacie'),
            ],
            'rows'    => $rows,
        ];
    }

    /**
     * Služby a prenájmy s počtom, tržbou a priemerom.
     *
     * @return array{title:string,columns:list<string>,rental:string,rows:list<array<string,mixed>>}
     */
    private function services(StatsRepository $repo, string $start, string $end): array
    {
        $rows = [];
        foreach ($repo->serviceStats($start, $end) as $s) {
            $rows[] = [
                'name'    => (string) $s['name'],
                'rental'  => 'rental' === $s['kind'],
                'count'   => self::i($s['n']),
                'revenue' => $this->money($s['rev']),
                'average' => $this->money($s['avg']),
            ];
        }
        return [
            'title'   => __('Services and rentals', 'rezervacie'),
            'columns' => [
                __('Service', 'rezervacie'),
                __('Count', 'rezervacie'),
                __('Revenue', 'rezervacie'),
                __('Average', 'rezervacie'),
            ],
            'rental'  => __('rental', 'rezervacie'),
            'rows'    => $rows,
        ];
    }

    /**
     * Heatmapa rezervácií podľa dňa v týždni a hodiny 7–20; alpha je podiel z maxima s dvoma desatinnými miestami.
     *
     * @return array{title:string,hours:list<int>,rows:list<array{label:string,
     *     cells:list<array{alpha:string,title:string,text:string}>}>}
     */
    private function heat(StatsRepository $repo, string $start, string $end): array
    {
        $heat = [];
        $hmax = 1;
        foreach ($repo->heatmap($start, $end) as $r) {
            $n    = self::i($r['n']);
            $hmax = max($hmax, $n);

            $heat[self::i($r['wd'])][self::i($r['h'])] = $n;
        }
        $hours  = range(7, 20);
        $labels = [
            _x('Mon', 'weekday abbreviation', 'rezervacie'),
            _x('Tue', 'weekday abbreviation', 'rezervacie'),
            _x('Wed', 'weekday abbreviation', 'rezervacie'),
            _x('Thu', 'weekday abbreviation', 'rezervacie'),
            _x('Fri', 'weekday abbreviation', 'rezervacie'),
            _x('Sat', 'weekday abbreviation', 'rezervacie'),
            _x('Sun', 'weekday abbreviation', 'rezervacie'),
        ];
        $rows   = [];
        foreach ($labels as $wd => $label) {
            $cells = [];
            foreach ($hours as $hh) {
                $n       = $heat[$wd][$hh] ?? 0;
                $cells[] = [
                    'alpha' => sprintf('%.2F', $n / $hmax),
                    'title' => sprintf(
                        /* translators: 1: weekday abbreviation, 2: hour, 3: number of bookings */
                        __('%1$s %2$d:00 – %3$d bookings', 'rezervacie'),
                        $label,
                        $hh,
                        $n
                    ),
                    'text'  => $n > 0 ? (string) $n : '',
                ];
            }
            $rows[] = ['label' => $label, 'cells' => $cells];
        }
        return ['title' => __('When customers book', 'rezervacie'), 'hours' => $hours, 'rows' => $rows];
    }

    /**
     * Počet rezervácií v každom stave rezervácie.
     *
     * @param array<string,int> $byStatus Počet rezervácií podľa stavu.
     * @return array{title:string,rows:list<array{key:string,label:string,count:int}>}
     */
    private function statuses(array $byStatus): array
    {
        $rows = [];
        foreach ($this->k->get(Booking::class)->statuses() as $key => $label) {
            $rows[] = ['key' => $key, 'label' => $label, 'count' => $byStatus[$key] ?? 0];
        }
        return ['title' => __('Booking status', 'rezervacie'), 'rows' => $rows];
    }

    /**
     * Najlepší zákazníci s odkazom na úpravu zákazníka.
     *
     * @return array{title:string,rows:list<array{href:string,name:string,count:int,revenue:string}>}
     */
    private function customers(StatsRepository $repo, string $start, string $end): array
    {
        $urls = $this->k->urls();
        $rows = [];
        foreach ($repo->topCustomers($start, $end) as $c) {
            $rows[] = [
                'href'    => $urls->admin('rzv-customers', ['edit' => self::i($c['id'])]),
                'name'    => trim($c['first_name'] . ' ' . $c['last_name']),
                'count'   => self::i($c['n']),
                'revenue' => $this->money($c['rev']),
            ];
        }
        return ['title' => __('Top customers', 'rezervacie'), 'rows' => $rows];
    }

    /**
     * Polnoc dňa Y-m-d v pásme webu.
     */
    private function day(string $ymd): \DateTimeImmutable
    {
        return new \DateTimeImmutable($ymd, $this->k->clock()->timezone());
    }

    /**
     * Suma s menou ako čistý text.
     */
    private function money(mixed $value): string
    {
        return self::plain($this->k->get(Format::class)->money($value));
    }

    /**
     * Číslo podľa jazyka webu ako čistý text.
     */
    private function number(float $value, int $decimals): string
    {
        return self::plain($this->k->formatter()->number($value, $decimals));
    }

    /**
     * Text bez entít HTML (number_format_i18n vo WordPresse oddeľuje tisíce ako &nbsp;).
     */
    private static function plain(string $text): string
    {
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Minúty od polnoci z času „H:i“.
     */
    private static function minutes(mixed $hm): int
    {
        $p = explode(':', is_scalar($hm) ? (string) $hm : '');
        return 60 * (int) $p[0] + (int) ($p[1] ?? 0);
    }

    private static function i(mixed $v): int
    {
        return is_numeric($v) ? (int) $v : 0;
    }

    private static function f(mixed $v): float
    {
        return is_numeric($v) ? (float) $v : 0.0;
    }
}
