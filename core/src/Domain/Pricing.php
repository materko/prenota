<?php

/**
 * - Výpočet cenovej ponuky rezervácie: služba a doplnky, zľavový kód, vernostná zľava, poukážka.
 * - Po uložení rezervácie commit() započíta kód a čerpanie poukážky, release() ich pri zrušení vráti.
 */

declare(strict_types=1);

namespace Prenota\Core\Domain;

use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\Tables;

use function Prenota\Core\__;

final class Pricing
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Vypočíta cenovú ponuku rezervácie vrátane zliav, poukážky a sumy na online úhradu.
     *
     * @param int[]             $addonIds ID vybraných doplnkov.
     * @param array<int,string> $codes    Zadané kódy (zľavový kód a/alebo poukážka).
     * @param string            $email    E-mail zákazníka (pre limity kupónu a vernostnú zľavu).
     * @param bool              $admin    Admin režim bez online platby.
     * @return array<string,mixed> Ponuka (base, discount, total, pay_online, applied, …).
     * @throws DomainError Ak je služba neplatná alebo kód/poukážka nie je možné použiť.
     */
    public function quote(int $serviceId, array $addonIds, array $codes, string $email = '', bool $admin = false): array
    {
        $svc = $this->k->repo(Tables::class)->row('services', $serviceId);
        if (!$svc) {
            throw new DomainError('rzv_input', __('Invalid service.', 'rezervacie'));
        }
        $addons       = $this->k->get(Booking::class)->addonRows($serviceId, array_map('intval', $addonIds));
        $servicePrice = (float) $svc['price'];
        $base         = round($servicePrice + array_sum(array_column($addons, 'price')), 2);

        $q = [
            'base'            => $base,
            'discount'        => 0.0,
            'coupon'          => null,
            'voucher'         => null,
            'voucher_amount'  => 0.0,
            'voucher_entries' => 0,
            'total'           => $base,
            'pay_online'      => 0.0,
            'loyalty_level'   => null,
            'online_required' => false,
            'applied'         => [],
        ];

        $coupons = $this->k->get(Coupons::class);
        $codes   = array_values(array_unique(array_filter(
            array_map(fn ($c) => $coupons->normalize((string) $c), $codes)
        )));
        foreach ($codes as $code) {
            $c = $coupons->find($code);
            if ($c) {
                if ($q['coupon']) {
                    throw new DomainError('rzv_coupon', __('Only one discount code can be used.', 'rezervacie'));
                }
                $d              = $coupons->discount($c, 'bookings', $base, $serviceId, $email);
                $q['coupon']    = $c['code'];
                $q['discount']  = $d;
                $q['applied'][] = [
                    'code'   => $c['code'],
                    'kind'   => 'coupon',
                    /* translators: %s: coupon label, e.g. "10 %". */
                    'label'  => sprintf(__('Discount %s', 'rezervacie'), $coupons->label($c)),
                    'amount' => $d,
                ];
                continue;
            }
            $v = $this->k->get(Vouchers::class)->find($code);
            if ($v) {
                if ($q['voucher']) {
                    throw new DomainError('rzv_voucher', __('Only one voucher can be used.', 'rezervacie'));
                }
                $q['voucher'] = $v;
                continue;
            }
            /* translators: %s: code entered by the customer. */
            throw new DomainError('rzv_code', sprintf(__('Code %s does not exist.', 'rezervacie'), $code));
        }

        // Vernostná zľava (bez kódu, alebo spolu s kódom ak je to povolené).
        if ($email && (!$q['coupon'] || $this->k->config()->get('loyalty_combine'))) {
            $loyalty = $this->k->get(Loyalty::class);
            $l       = $loyalty->forEmail($email);
            if ($l && $l['discount'] > 0) {
                $ld = round(($base - $q['discount']) * $l['discount'] / 100, 2);
                if ($ld > 0) {
                    $q['discount']      = round($q['discount'] + $ld, 2);
                    $q['loyalty_level'] = $l['name'];
                    $q['applied'][]     = [
                        'code'   => '',
                        'kind'   => 'loyalty',
                        /* translators: %1$s: loyalty level name, %2$s: discount percentage. */
                        'label'  => sprintf(
                            __('Loyalty discount %1$s %2$s %%', 'rezervacie'),
                            $l['name'],
                            $loyalty->num($l['discount'])
                        ),
                        'amount' => $ld,
                    ];
                }
            }
        }

        if ($q['voucher']) {
            $v = $q['voucher'];
            $r = $this->k->get(Vouchers::class)->checkForBooking($v, $serviceId, $servicePrice, $base - $q['discount']);
            $q['voucher_amount']  = $r['amount'];
            $q['voucher_entries'] = $r['entries'];
            $q['applied'][]       = [
                'code'   => $v['code'],
                'kind'   => 'voucher',
                /* translators: %s: voucher name. */
                'label'  => sprintf(__('Voucher %s', 'rezervacie'), $v['name']),
                'amount' => $r['amount'],
            ];
            $q['voucher']         = [
                'id'   => (int) $v['id'],
                'code' => $v['code'],
            ];
        }

        $q['total'] = round(max(0, $base - $q['discount'] - $q['voucher_amount']), 2);

        // Online platba.
        $online = !$admin
            && $this->k->config()->get('online_enabled')
            && $this->k->get(Stripe::class)->configured()
            && $q['total'] > 0;
        if ($online) {
            $mode    = $this->k->config()->get('payment_mode', 'deposit');
            $deposit = (float) $svc['deposit'];
            if ('full' === $mode) {
                $q['pay_online']      = $q['total'];
                $q['online_required'] = true;
            } elseif ($deposit > 0) {
                $q['pay_online']      = round(min($deposit, $q['total']), 2);
                $q['online_required'] = true;
            } elseif ('optional' === $mode) {
                $q['pay_online'] = $q['total'];
            }
        }
        return $q;
    }

    /**
     * Po uložení rezervácie: započítať kód a čerpanie poukážky.
     *
     * @param array<string,mixed> $b Uložená rezervácia (potrebné `id`).
     * @param array<string,mixed> $q Ponuka z quote().
     */
    public function commit(array $b, array $q): void
    {
        if (!empty($q['coupon'])) {
            $this->k->get(Coupons::class)->countUse($q['coupon']);
        }
        if (!empty($q['voucher']) && ($q['voucher_amount'] > 0 || $q['voucher_entries'] > 0)) {
            $this->k->get(Vouchers::class)->redeem(
                (int) $q['voucher']['id'],
                (int) $b['id'],
                (float) $q['voucher_amount'],
                (int) $q['voucher_entries'],
                /* translators: %d: booking ID. */
                sprintf(__('Booking #%d', 'rezervacie'), $b['id'])
            );
        }
    }

    /**
     * Pri zrušení rezervácie: vrátiť kód a poukážku.
     *
     * @param array<string,mixed> $b Rezervácia, ktorá sa ruší.
     */
    public function release(array $b): void
    {
        if (!empty($b['coupon_code'])) {
            $this->k->get(Coupons::class)->countUse($b['coupon_code'], -1);
        }
        if (!empty($b['voucher_id'])) {
            $this->k->get(Vouchers::class)->refundBooking((int) $b['id']);
        }
    }

    /**
     * Koľko ešte zostáva zaplatiť.
     *
     * @param array<string,mixed> $b Riadok rezervácie.
     * @return float Nedoplatok (nikdy záporný).
     */
    public function due(array $b): float
    {
        $due = (float) $b['price'] - (float) $b['discount'] - (float) $b['voucher_amount'] - (float) $b['paid'];
        return round(max(0, $due), 2);
    }

    /**
     * Celková cena rezervácie po zľavách a poukážke.
     *
     * @param array<string,mixed> $b Riadok rezervácie.
     * @return float Celková suma na úhradu.
     */
    public function total(array $b): float
    {
        return round(max(0, (float) $b['price'] - (float) $b['discount'] - (float) $b['voucher_amount']), 2);
    }
}
