<?php

/**
 * - Zoznam rezervácií v administrácii s filtrami, stránkovaním po 50 a akciami zmeny stavu.
 * - Robí to isté ako Bookings::render pluginu, výsledok však vracia ako dáta pre admin-ui.
 * - Bunky riadka sú HTML s escapovanými hodnotami; akcie sú dáta (op, status, notify).
 * - Predvolený filter je od dnes; neznámy stav filtra ostane vo filtri aj v odkaze na export.
 * - Zmena stavu ignoruje chybu domény rovnako ako admin-post rzv_status pluginu.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Lists;

use Prenota\Core\Domain\Booking;
use Prenota\Core\Domain\Format;
use Prenota\Core\Domain\Mailer;
use Prenota\Core\Domain\Pricing;
use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Settings\Sanitizer;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Text\Html;
use Prenota\Core\Text\Sanitize;

use function Prenota\Core\__;
use function Prenota\Core\_n;

final class BookingsPage
{
    public const PER_PAGE = 50;

    public function __construct(private Kernel $k)
    {
    }

    /**
     * Neprázdne filtre zo vstupu: from (predvolene dnes), to, status, worker_id, service_id, customer_id a q.
     *
     * @param array<string,mixed> $in Parametre požiadavky.
     * @return array<string,string|int>
     */
    public function filters(array $in): array
    {
        $s    = fn (string $key): string => isset($in[$key]) && is_scalar($in[$key]) ? (string) $in[$key] : '';
        $date = '/^\d{4}-\d{2}-\d{2}$/';
        return array_filter([
            'from'        => preg_match($date, $s('from')) ? $s('from') : $this->k->localNow('Y-m-d'),
            'to'          => preg_match($date, $s('to')) ? $s('to') : '',
            'status'      => '' !== $s('status') ? Sanitize::key($s('status')) : '',
            'worker_id'   => (int) $s('worker_id'),
            'service_id'  => (int) $s('service_id'),
            'customer_id' => (int) $s('customer_id'),
            'q'           => $this->k->get(Sanitizer::class)->text($s('q')),
        ]);
    }

    /**
     * Strana zoznamu pre parametre požiadavky (filtre a paged).
     *
     * @param array<string,mixed> $in Parametre požiadavky.
     * @return array<string,mixed>
     */
    public function data(array $in): array
    {
        $f       = $this->filters($in);
        $paged   = isset($in['paged']) && is_scalar($in['paged']) ? (int) $in['paged'] : 1;
        $page    = max(1, abs($paged));
        $booking = $this->k->get(Booking::class);
        $rows    = $booking->query($f + ['limit' => self::PER_PAGE, 'offset' => ($page - 1) * self::PER_PAGE]);
        $total   = $booking->count($f);
        $db      = $this->k->repo(Tables::class);
        $label   = null;
        if (!empty($f['customer_id'])) {
            $c = $db->row('customers', (int) $f['customer_id']);
            if ($c) {
                /* translators: %s: customer name */
                $label = sprintf(__('Customer: %s', 'rezervacie'), trim($c['first_name'] . ' ' . $c['last_name']));
            }
        }
        $opts = fn (string $table): array => array_map(
            fn (array $r): array => [(int) $r['id'], (string) $r['name']],
            $db->all($table)
        );
        $statuses = [];
        foreach ($booking->statuses() as $k => $l) {
            $statuses[] = [(string) $k, $l];
        }
        $x     = $this->k->get(ListsExtras::class);
        $pages = (int) ceil($total / self::PER_PAGE);
        return [
            'title'   => __('Bookings', 'rezervacie'),
            'new'     => __('New booking', 'rezervacie'),
            'export'  => [
                'label' => __('Export CSV', 'rezervacie'),
                'url'   => $x->exportUrl(['what' => 'bookings'] + $f),
                'query' => ['what' => 'bookings'] + $f,
            ],
            'filters' => [
                'values'         => $f,
                'customer_label' => $label,
                'from'           => __('From', 'rezervacie'),
                'to'             => __('To', 'rezervacie'),
                'status'         => [['', __('All statuses', 'rezervacie')], ...$statuses],
                'worker_id'      => [['', __('All staff members', 'rezervacie')], ...$opts('workers')],
                'service_id'     => [['', __('All services', 'rezervacie')], ...$opts('services')],
                'placeholder'    => __('Name, email, phone', 'rezervacie'),
                'button'         => __('Filter', 'rezervacie'),
                'clear'          => __('Clear filter', 'rezervacie'),
                'clear_url'      => $this->k->urls()->admin('rzv-bookings'),
            ],
            'columns' => [
                __('Date & time', 'rezervacie'),
                __('Customer', 'rezervacie'),
                __('Service', 'rezervacie'),
                __('Staff member', 'rezervacie'),
                __('Price', 'rezervacie'),
                __('Payment', 'rezervacie'),
                __('Status', 'rezervacie'),
                __('Created', 'rezervacie'),
                '',
            ],
            'rows'    => array_map(fn (array $b): array => $this->row($b), $rows),
            'empty'   => __('No bookings for the selected filter.', 'rezervacie'),
            /* translators: %d: number of items */
            'total'   => sprintf(_n('%d item', '%d items', $total, 'rezervacie'), $total),
            'page'    => $page,
            'pages'   => $pages,
            'pager'   => Pager::links($page, $pages, $x->pager()),
        ];
    }

    /**
     * Zmení stav rezervácie; chybu domény (neznámy stav, neznáma rezervácia) ignoruje.
     */
    public function setStatus(int $id, string $status, bool $notify): void
    {
        try {
            $this->k->get(Booking::class)->setStatus($id, Sanitize::key($status), $notify);
        } catch (DomainError $e) {
            // Rovnako ako admin-post rzv_status: bez hlášky, zoznam sa len načíta znova.
        }
    }

    /**
     * Riadok zoznamu: ID, stav, osem buniek HTML a akcie.
     *
     * @param array<string,mixed> $b Rezervácia z Booking::query.
     * @return array<string,mixed>
     */
    private function row(array $b): array
    {
        $fmt    = $this->k->get(Format::class);
        $price  = $this->k->get(Pricing::class);
        $start  = (string) $b['start_at'];
        $ts     = $fmt->ts($start);
        $addons = (array) ($b['addons_list'] ?? []);
        $extra  = $addons ? '<br><small>+ ' . Html::esc(implode(', ', array_column($addons, 'name'))) . '</small>' : '';
        $note   = $b['note'] ? '<br><small class="rzv-note">' . Html::esc((string) $b['note']) . '</small>' : '';
        $money  = Html::esc($fmt->money($price->total($b)))
            . ($b['coupon_code'] ? '<br><small>' . Html::esc((string) $b['coupon_code']) . '</small>' : '')
            . ((float) $b['voucher_amount'] > 0 ? '<br><small>' . sprintf(
                /* translators: %s: voucher amount */
                Html::esc(__('voucher −%s', 'rezervacie')),
                Html::esc($fmt->money($b['voucher_amount']))
            ) . '</small>' : '');
        $url    = $this->k->urls()->admin('rzv-customers', ['edit' => (string) $b['customer_id']]);
        $cells  = [
            '<strong>' . Html::esc($fmt->date('D j. n. Y', $ts)) . '</strong><br>'
                . Html::esc(substr($start, 11, 5)) . ' – ' . Html::esc(substr((string) $b['end_at'], 11, 5)),
            '<a href="' . Html::url($url) . '">' . Html::esc((string) $b['customer_name']) . '</a><br><small>'
                . Html::esc((string) $b['phone']) . ' ' . Html::esc((string) $b['email']) . '</small>' . $note,
            Html::esc((string) $b['service_name']) . $extra,
            Html::esc((string) $b['worker_name']),
            $money,
            $this->payLabel($b),
            '<span class="rzv-badge rzv-badge--' . Html::attr((string) $b['status']) . '">'
                . Html::esc((string) $b['status_label']) . '</span>',
            '<small>' . Html::esc($this->k->get(Mailer::class)->date((string) $b['created_at'])) . '<br>'
                . Html::esc('web' === $b['source'] ? 'online' : 'admin') . '</small>',
        ];
        $actions = [];
        $st      = fn (string $s, string $label, string $notify): array => [
            'op'     => 'status',
            'status' => $s,
            'notify' => $notify,
            'label'  => $label,
        ];
        if ('pending' === $b['status']) {
            $actions[] = $st('confirmed', __('Confirm', 'rezervacie'), '1');
        }
        if (in_array($b['status'], ['pending', 'confirmed'], true) && $ts < $this->k->clock()->now()) {
            $actions[] = $st('completed', __('Showed up', 'rezervacie'), '0');
            $actions[] = $st('no_show', __('No-show', 'rezervacie'), '0');
        }
        $actions[] = ['op' => 'edit', 'label' => __('Edit', 'rezervacie')];
        return ['id' => (int) $b['id'], 'status' => (string) $b['status'], 'cells' => $cells, 'actions' => $actions];
    }

    /**
     * Štítok stavu platby: zaplatené, zostáva doplatiť alebo na mieste.
     *
     * @param array<string,mixed> $b Rezervácia.
     */
    private function payLabel(array $b): string
    {
        $price = $this->k->get(Pricing::class);
        $total = $price->total($b);
        $due   = $price->due($b);
        if ($total <= 0) {
            return '<span class="rzv-badge rzv-badge--confirmed">—</span>';
        }
        if ($due <= 0) {
            return '<span class="rzv-badge rzv-badge--confirmed">' . Html::esc(__('paid', 'rezervacie')) . '</span>';
        }
        if ((float) $b['paid'] > 0) {
            return '<span class="rzv-badge rzv-badge--pending">' . sprintf(
                /* translators: %s: remaining amount due */
                Html::esc(__('due %s', 'rezervacie')),
                Html::esc($this->k->get(Format::class)->money($due))
            ) . '</span>';
        }
        return '<small>' . Html::esc(__('on site', 'rezervacie')) . '</small>';
    }
}
