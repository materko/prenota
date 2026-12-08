<?php

/**
 * - Stránka Platby v administrácii: posledných 200 platieb s filtrom podľa stavu.
 * - Stránka ukáže aj súčet platieb prijatých od začiatku mesiaca.
 * - Robí to isté ako Commerce::render_payments pluginu, výsledok však vracia ako dáta pre admin-ui.
 * - Bez platného stavu zobrazí všetky platby okrem zrušených.
 * - Stĺpec what je HTML s odkazom na rezerváciu alebo poukážku.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Commerce;

use Prenota\Core\Domain\Format;
use Prenota\Core\Domain\Mailer;
use Prenota\Core\Domain\Payments;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\CommerceRepository;
use Prenota\Core\Text\Html;

use function Prenota\Core\__;
use function Prenota\Core\_x;

final class PaymentsPage
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Platby pre stav $status (kľúč ako sanitize_key).
     *
     * @return array{status:string,sum:string,filters:list<array{0:string,1:string}>,rows:list<array<string,mixed>>}
     */
    public function data(string $status): array
    {
        $status   = (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($status));
        $payments = $this->k->get(Payments::class);
        $statuses = $payments->statuses();
        $methods  = $payments->methods();
        $repo     = $this->k->repo(CommerceRepository::class);
        $fmt      = $this->k->get(Format::class);
        $rows     = [];
        foreach ($repo->payments(isset($statuses[$status]) ? $status : '') as $p) {
            $rows[] = [
                'id'           => (int) $p['id'],
                'created'      => $this->date($p['created_at']),
                'what'         => $this->what($p),
                'amount'       => self::plain($fmt->money($p['amount'])),
                'reference'    => (string) $p['reference'],
                'method'       => $methods[$p['method']] ?? (string) $p['method'],
                'status'       => (string) $p['status'],
                'status_label' => $statuses[$p['status']] ?? (string) $p['status'],
                'paid_at'      => $p['paid_at'] ? $this->date($p['paid_at']) : '—',
                'pending'      => 'pending' === $p['status'],
            ];
        }
        return [
            'status'  => $status,
            'sum'     => self::plain($fmt->money($repo->paymentsPaidSince($this->k->localNow('Y-m-01')))),
            'filters' => [
                ['', __('All', 'rezervacie')],
                ['pending', __('Pending', 'rezervacie')],
                ['paid', __('Paid', 'rezervacie')],
                ['cancelled', _x('Cancelled', 'payment status', 'rezervacie')],
            ],
            'rows'    => $rows,
        ];
    }

    /**
     * Odkaz na rezerváciu alebo poukážku platby s popisom pod ním.
     *
     * @param array<string,mixed> $p Riadok platby s údajmi rezervácie a poukážky.
     */
    private function what(array $p): string
    {
        $urls = $this->k->urls();
        if ($p['booking_id']) {
            $url = $urls->admin('rzv-bookings', ['edit' => (int) $p['booking_id']]);
            return '<a href="' . Html::url($url) . '">' . sprintf(
                /* translators: %d: booking ID */
                Html::esc(__('Booking #%d', 'rezervacie')),
                (int) $p['booking_id']
            ) . '</a><br><small>'
                . Html::esc(
                    trim((string) $p['customer']) . ' · ' . $p['service_name'] . ' · '
                    . ($p['start_at'] ? $this->date($p['start_at']) : '')
                ) . '</small>';
        }
        $url = $urls->admin('rzv-vouchers', ['edit' => (int) $p['voucher_id']]);
        return '<a href="' . Html::url($url) . '">' . sprintf(
            /* translators: %s: voucher code */
            Html::esc(__('Voucher %s', 'rezervacie')),
            Html::esc((string) $p['voucher_code'])
        ) . '</a><br><small>' . Html::esc((string) $p['buyer_name']) . '</small>';
    }

    /**
     * Dátum a čas v tvare e-mailov (Mailer::date).
     */
    private function date(mixed $dt): string
    {
        return $this->k->get(Mailer::class)->date(is_string($dt) ? $dt : '');
    }

    /**
     * Text pre textContent v admin-ui: entity HTML z formátu (napr. &nbsp; v tisícoch) sa dekódujú.
     */
    private static function plain(string $text): string
    {
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
