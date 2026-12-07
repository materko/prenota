<?php

/**
 * - Obsluha trás API pre platby, zľavové kódy a poukážky.
 * - Volá doménové triedy Payments, Pricing, Stripe a Vouchers jadra priamo.
 * - Stránka QR platby (pôvodne qr_page) ostáva vo WordPresse, prejde do jadra až vo F6.
 */

declare(strict_types=1);

namespace Prenota\Core\Api;

use Prenota\Core\Core;
use Prenota\Core\Domain\Booking;
use Prenota\Core\Domain\Format;
use Prenota\Core\Domain\Payments;
use Prenota\Core\Domain\Pricing;
use Prenota\Core\Domain\Stripe;
use Prenota\Core\Domain\Vouchers;
use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\CouponRepository;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Text\Html;
use Prenota\Core\Text\Sanitize;
use Prenota\Core\Text\Url;

use function Prenota\Core\__;
use function Prenota\Core\_x;

final class PaymentApi
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Prepočíta cenu a zľavy (kódy, poukážky) pre formulár rezervácie.
     *
     * @return array<string,mixed>
     */
    public function quote(Request $r): array
    {
        $d = $r->json() ?: [];
        $this->k->get(Throttle::class)->hit($r, 'quote', 60);
        try {
            $q = $this->k->get(Pricing::class)->quote(
                (int) ($d['service_id'] ?? 0),
                (array) ($d['addons'] ?? []),
                (array) ($d['codes'] ?? []),
                Sanitize::email((string) ($d['email'] ?? ''))
            );
        } catch (DomainError $e) {
            throw new DomainError($e->errorCode(), $e->getMessage(), 400);
        }
        return [
            'base'             => $q['base'],
            'discount'         => $q['discount'],
            'voucher_amount'   => $q['voucher_amount'],
            'total'            => $q['total'],
            'pay_online'       => $q['pay_online'],
            'online_required'  => $q['online_required'],
            'applied'          => array_map(
                function (array $a): array {
                    $a['amount_label'] = '−' . $this->k->get(Format::class)->money($a['amount']);
                    return $a;
                },
                $q['applied']
            ),
            'total_label'      => $this->k->get(Format::class)->money($q['total']),
            'pay_online_label' => $this->k->get(Format::class)->money($q['pay_online']),
        ];
    }

    /**
     * Vytvorí online platbu pre rezerváciu zákazníka a vráti URL na presmerovanie.
     *
     * @return array<string,mixed>
     */
    public function managePay(Request $r): array
    {
        $b = $this->k->get(Booking::class)->byToken((string) $r->param('token'));
        if (!$b) {
            throw new DomainError('rzv_404', __('Booking does not exist.', 'rezervacie'), 404);
        }
        $ins = $this->paymentBlock($b);
        if (!$ins || empty($ins['online_url'])) {
            throw new DomainError('rzv_pay', __('Online payment is not available.', 'rezervacie'), 400);
        }
        try {
            $url = $this->k->get(Stripe::class)->checkout(
                (array) $this->k->get(Payments::class)->get((int) $ins['payment_id'])
            );
        } catch (DomainError $e) {
            throw new DomainError($e->errorCode(), $e->getMessage(), 502);
        }
        return ['redirect' => $url];
    }

    /**
     * Odkaz z e-mailu / tlačovej stránky → Stripe Checkout.
     */
    public function payRedirect(Request $r): Response
    {
        $id = (int) $r->param('id');
        $p  = $this->k->get(Payments::class)->get($id);
        if (!$p || !$this->checkSig($r, $id)) {
            throw new DomainError('rzv_404', __('Payment does not exist.', 'rezervacie'), 404);
        }
        if ('paid' === $p['status']) {
            return Response::redirect($this->afterPayUrl($p));
        }
        try {
            $url = $this->k->get(Stripe::class)->checkout($p);
        } catch (DomainError $e) {
            throw new DomainError($e->errorCode(), $e->getMessage(), 400);
        }
        return Response::redirect($url);
    }

    /**
     * Jednoduchá stránka s QR kódom na úhradu platby (odkaz z e-mailu).
     */
    public function qrPage(Request $r): Response
    {
        $id = (int) $r->param('id');
        $p  = $this->k->get(Payments::class)->get($id);
        if (!$p || !$this->checkSig($r, $id) || !$this->k->config()->get('qr_enabled')) {
            throw new DomainError('rzv_404', __('Payment does not exist.', 'rezervacie'), 404);
        }
        $note = $p['booking_id']
            ? sprintf(
                /* translators: %d: booking ID. Bank payment note - keep short and ASCII-safe. */
                _x('Booking %d', 'payment note', 'rezervacie'),
                $p['booking_id']
            )
            : sprintf(
                /* translators: %d: voucher ID. Bank payment note - keep short and ASCII-safe. */
                _x('Voucher %d', 'payment note', 'rezervacie'),
                $p['voucher_id']
            );
        $ins = $this->k->get(Payments::class)->instructions($p, $note, null);

        $h = '<!doctype html><html lang="' . Html::attr(str_replace('_', '-', $this->k->translator()->locale()))
            . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . Html::esc(__('QR payment', 'rezervacie')) . '</title>'
            . '<style>body{font-family:system-ui,sans-serif;max-width:420px;margin:30px auto;padding:0 16px;'
            . 'color:#222;text-align:center}#qr svg{width:260px;height:260px}'
            . 'dl{text-align:left;display:grid;grid-template-columns:auto 1fr;gap:4px 12px}dt{color:#777}'
            . 'dd{margin:0;font-weight:600}</style></head><body>';
        $h .= '<h1>' . Html::esc((string) $this->k->config()->get('business_name')) . '</h1>';
        if ('paid' === $p['status']) {
            $h .= '<p>&#10003; ' . Html::esc(__('This payment is already settled. Thank you.', 'rezervacie')) . '</p>';
        } elseif ('pending' !== $p['status']) {
            $h .= '<p>' . Html::esc(__('This payment is no longer valid.', 'rezervacie')) . '</p>';
        } else {
            $h .= '<p>' . Html::esc(__('Scan the QR code in your banking app.', 'rezervacie')) . '</p>'
                . '<div id="qr" data-qr="' . Html::attr((string) ($ins['qr'] ?? '')) . '"></div>';
            $h .= '<dl><dt>' . Html::esc(__('Amount', 'rezervacie')) . '</dt><dd>'
                . Html::esc($this->k->get(Format::class)->money($p['amount'])) . '</dd><dt>IBAN</dt><dd>'
                . Html::esc((string) ($ins['iban'] ?? '')) . '</dd><dt>' . Html::esc(__('Reference', 'rezervacie'))
                . '</dt><dd>' . Html::esc($p['reference']) . '</dd><dt>' . Html::esc(__('Beneficiary', 'rezervacie'))
                . '</dt><dd>' . Html::esc((string) ($ins['beneficiary'] ?? '')) . '</dd></dl>';
            $h .= '<script src="'
                . Html::url($this->k->urls()->asset('assets/vendor/qrcode.js') . '?ver=' . Core::VERSION)
                . '"></script>';
            $h .= '<script>var e=document.getElementById("qr"),q=qrcode(0,"M");q.addData(e.getAttribute("data-qr"));'
                . 'q.make();e.innerHTML=q.createSvgTag({cellSize:4,margin:2,scalable:true});</script>';
        }
        $h .= '</body></html>';

        return Response::page($h, 'text/html; charset=utf-8', 200, ['X-Robots-Tag' => 'noindex']);
    }

    /**
     * Návrat zo Stripe Checkout: overí platbu a presmeruje zákazníka.
     */
    public function stripeReturn(Request $r): Response
    {
        $id = (int) $r->param('pid');
        $p  = $this->k->get(Payments::class)->get($id);
        if (!$p || !$this->checkSig($r, $id)) {
            throw new DomainError('rzv_404', __('Payment does not exist.', 'rezervacie'), 404);
        }
        if ('paid' !== $p['status']) {
            $this->k->get(Stripe::class)->verifySession($p, (string) $r->param('session_id'));
            $p = (array) $this->k->get(Payments::class)->get($id);
        }
        return Response::redirect(Url::withQuery(
            $this->afterPayUrl($p),
            ['rzv_paid' => 'paid' === $p['status'] ? '1' : '0']
        ));
    }

    /**
     * Webhook Stripe: overí podpis a označí platbu ako zaplatenú.
     *
     * @return array<string,bool>
     */
    public function stripeWebhook(Request $r): array
    {
        return $this->k->get(Stripe::class)->webhook($r->body(), $r->header('stripe-signature'));
    }

    /**
     * Verejný zoznam predajných typov poukážok a nastavenia objednávky.
     *
     * @return array<string,mixed>
     */
    public function voucherTypes(Request $r): array
    {
        $out = [];
        foreach ($this->k->repo(Tables::class)->all('voucher_types', 'active = 1 AND sell_online = 1') as $t) {
            $svc   = $t['service_id'] ? $this->k->repo(Tables::class)->row('services', (int) $t['service_id']) : null;
            $out[] = [
                'id'            => (int) $t['id'],
                'name'          => $t['name'],
                'description'   => (string) $t['description'],
                'kind'          => $t['kind'],
                'price'         => (float) $t['price'],
                'price_label'   => $this->k->get(Format::class)->money($t['price']),
                'value_label'   => 'value' === $t['kind']
                    ? $this->k->get(Format::class)->money($t['value'])
                    : (('pass' === $t['kind'] ? (int) $t['entries'] . '× ' : '') . ($svc['name'] ?? '')),
                'validity_days' => (int) $t['validity_days'],
                'image'         => (string) $t['image'],
                'color'         => (string) $t['color'],
            ];
        }
        $s = $this->k->config()->all();
        return [
            'types'       => $out,
            'intro'       => $s['voucher_intro'],
            'terms'       => $s['voucher_terms'],
            'terms_url'   => $s['terms_url'],
            'privacy_url' => $s['privacy_url'],
            'business'    => $s['business_name'],
            'currency'    => $s['currency'],
            'online'      => (bool) ($s['online_enabled'] && $this->k->get(Stripe::class)->configured()),
            'coupons'     => $this->k->repo(CouponRepository::class)->hasActiveExcluding('bookings'),
        ];
    }

    /**
     * Objednávka poukážky zo zákazníckeho formulára.
     *
     * @return array<string,mixed>
     */
    public function voucherOrder(Request $r): array
    {
        $d = $r->json() ?: [];
        if (!empty($d['website'])) {
            throw new DomainError('rzv_spam', __('Error.', 'rezervacie'), 400);
        }
        if (empty($d['terms'])) {
            throw new DomainError('rzv_input', __('You must accept the terms.', 'rezervacie'), 400);
        }
        $this->k->get(Throttle::class)->hit($r, 'voucher', 10);
        try {
            $v = $this->k->get(Vouchers::class)->order($d);
        } catch (DomainError $e) {
            throw new DomainError($e->errorCode(), $e->getMessage(), 400);
        }
        $ins      = $this->k->get(Payments::class)->pendingForVoucher((int) $v['id']);
        $redirect = null;
        if ($ins && !empty($ins['online_url']) && !empty($d['pay_online'])) {
            try {
                $redirect = $this->k->get(Stripe::class)->checkout(
                    (array) $this->k->get(Payments::class)->get((int) $ins['payment_id'])
                );
            } catch (DomainError $e) {
                // Originál tu chybu Stripe ticho ignoruje: objednávka sa vráti bez presmerovania.
            }
        }
        return [
            'ok'       => true,
            'status'   => $v['status'],
            'code'     => 'active' === $v['status'] ? $v['code'] : null,
            'url'      => $this->k->get(Vouchers::class)->url($v),
            'payment'  => $ins ? $ins + ['amount_label' => $this->k->get(Format::class)->money($ins['amount'])] : null,
            'redirect' => $redirect,
        ];
    }

    /**
     * Administrácia: ručne zaevidovaná zaplatená platba rezervácie alebo poukážky.
     *
     * @return array<string,mixed>
     */
    public function adminPayment(Request $r): array
    {
        $d      = $r->json() ?: [];
        $amount = round((float) ($d['amount'] ?? 0), 2);
        if ($amount <= 0 || (empty($d['booking_id']) && empty($d['voucher_id']))) {
            throw new DomainError('rzv_input', __('Enter an amount.', 'rezervacie'), 400);
        }
        // Čakajúcu platbu (QR) nahradí skutočná.
        if (!empty($d['booking_id'])) {
            $this->k->get(Payments::class)->cancelPendingForBooking((int) $d['booking_id']);
        }
        $id = $this->k->get(Payments::class)->create([
            'booking_id' => $d['booking_id'] ?? null,
            'voucher_id' => $d['voucher_id'] ?? null,
            'method'     => (string) ($d['method'] ?? 'cash'),
            'amount'     => $amount,
            'status'     => 'paid',
            'note'       => $d['note'] ?? '',
        ]);
        return (array) $this->k->get(Payments::class)->get($id);
    }

    /**
     * Administrácia: označí platbu ako zaplatenú.
     *
     * @return array<string,mixed>
     */
    public function adminPaymentPaid(Request $r): array
    {
        $d   = $r->json() ?: [];
        $row = $this->k->get(Payments::class)->markPaid((int) $r->param('id'), (string) ($d['method'] ?? 'transfer'));
        if (!$row) {
            throw new DomainError('rzv_404', __('Does not exist.', 'rezervacie'), 404);
        }
        return $row;
    }

    /**
     * Administrácia: označí poukážku ako zaplatenú (alebo ju aktivuje).
     *
     * @return array<string,mixed>
     */
    public function adminVoucherPaid(Request $r): array
    {
        $v = $this->k->get(Vouchers::class)->get((int) $r->param('id'));
        if (!$v) {
            throw new DomainError('rzv_404', __('Does not exist.', 'rezervacie'), 404);
        }
        $pending = array_values(array_filter(
            $this->k->get(Payments::class)->forVoucher((int) $v['id']),
            fn (array $p): bool => 'pending' === $p['status']
        ));
        if ($pending) {
            $this->k->get(Payments::class)->markPaid((int) $pending[0]['id'], 'transfer');
        } else {
            $this->k->get(Vouchers::class)->activate((int) $v['id']);
        }
        return (array) $this->k->get(Vouchers::class)->get((int) $v['id']);
    }

    /**
     * Platobný blok pre formulár / správu rezervácie.
     *
     * @param array<string,mixed> $b Riadok rezervácie.
     * @return array<string,mixed>|null Pokyny na úhradu alebo null, ak sa neplatí.
     */
    public function paymentBlock(array $b): ?array
    {
        $due = $this->k->get(Pricing::class)->due($b);
        if ($due <= 0 || in_array($b['status'], ['cancelled', 'no_show', 'completed'], true)) {
            return null;
        }
        $online = $this->k->config()->get('online_enabled') && $this->k->get(Stripe::class)->configured();
        $qr     = $this->k->config()->get('qr_enabled') && $this->k->config()->get('iban');
        if (!$online && !$qr) {
            return null;
        }
        $ins = $this->k->get(Payments::class)->forBookingDue($b);
        if (!$ins) {
            return null;
        }
        $ins['amount_label'] = $this->k->get(Format::class)->money($ins['amount']);
        $ins['required']     = 'awaiting_payment' === $b['status'];
        $ins['expires']      = $b['expires_at']
            ? $this->k->get(Format::class)->date('H:i', $this->k->get(Format::class)->ts($b['expires_at']))
            : '';
        return $ins;
    }

    /**
     * Zistí, či existuje aktívny zľavový kód alebo aktívna poukážka.
     */
    public function codesEnabled(): bool
    {
        return $this->k->repo(CouponRepository::class)->hasActiveExcluding('vouchers')
            || $this->k->get(Vouchers::class)->hasActive();
    }

    /**
     * Overí podpis platby z parametra k.
     */
    private function checkSig(Request $r, int $id): bool
    {
        return hash_equals($this->k->get(Payments::class)->sign($id), (string) $r->param('k'));
    }

    /**
     * URL, kam sa zákazník vráti po platbe (správa rezervácie, poukážka alebo úvodná stránka).
     *
     * @param array<string,mixed> $p Riadok platby.
     */
    private function afterPayUrl(array $p): string
    {
        $b = $p['booking_id'] ? $this->k->get(Booking::class)->get((int) $p['booking_id']) : null;
        if ($b) {
            return $this->k->get(Booking::class)->manageUrl($b);
        }
        $v = $p['voucher_id'] ? $this->k->get(Vouchers::class)->get((int) $p['voucher_id']) : null;
        if ($v) {
            return $this->k->get(Vouchers::class)->url($v);
        }
        return $this->k->urls()->home('/');
    }
}
