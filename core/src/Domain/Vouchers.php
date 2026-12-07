<?php

/**
 * - Darčekové poukážky a permanentky.
 * - value je hodnotová poukážka (zostatok v peniazoch, čerpá sa po častiach).
 * - service je poukážka na konkrétnu službu (jeden vstup).
 * - pass je permanentka (N vstupov na jednu službu).
 */

declare(strict_types=1);

namespace Prenota\Core\Domain;

use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Storage\Repository\VoucherRepository;
use Prenota\Core\Text\Sanitize;
use Prenota\Core\Text\Url;

use function Prenota\Core\__;
use function Prenota\Core\_x;

final class Vouchers
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Popisy hodnôt (stĺpec kind) v jazyku používateľa.
     *
     * @return array<string,string>
     */
    public function kinds(): array
    {
        return [
            'value'   => __('Value (amount)', 'rezervacie'),
            'service' => __('For a service', 'rezervacie'),
            'pass'    => __('Pass (number of visits)', 'rezervacie'),
        ];
    }

    /**
     * Popisy hodnôt (stĺpec status) v jazyku používateľa.
     *
     * @return array<string,string>
     */
    public function statuses(): array
    {
        return [
            'unpaid'    => _x('Unpaid', 'voucher status', 'rezervacie'),
            'active'    => __('Active', 'rezervacie'),
            'used'      => __('Used up', 'rezervacie'),
            'expired'   => __('Expired', 'rezervacie'),
            'cancelled' => _x('Cancelled', 'voucher status', 'rezervacie'),
        ];
    }

    /**
     * Nájde poukážku podľa kódu.
     *
     * @return array<string,mixed>|null Riadok poukážky alebo null.
     */
    public function find(string $code): ?array
    {
        $code = $this->k->get(Coupons::class)->normalize($code);
        if ('' === $code) {
            return null;
        }
        return $this->repo()->findByCode($code);
    }

    /**
     * Nájde poukážku podľa verejného tokenu.
     *
     * @return array<string,mixed>|null Riadok poukážky alebo null.
     */
    public function byToken(string $token): ?array
    {
        if (!preg_match('/^[a-zA-Z0-9]{20,64}$/', $token)) {
            return null;
        }
        return $this->repo()->findByToken($token);
    }

    /**
     * Koľko pokryje poukážka z rezervácie.
     *
     * @param array<string,mixed> $v            Riadok poukážky.
     * @param int                 $serviceId    ID služby rezervácie.
     * @param float                $servicePrice Cena služby.
     * @param float                $remaining    Zostávajúca suma na úhradu.
     * @return array<string,mixed> Pole ['amount' => float, 'entries' => int].
     * @throws DomainError Ak poukážka nie je platná pre danú situáciu.
     */
    public function checkForBooking(array $v, int $serviceId, float $servicePrice, float $remaining): array
    {
        if ('unpaid' === $v['status']) {
            throw new DomainError('rzv_voucher', __('The voucher has not been paid yet.', 'rezervacie'));
        }
        if ('active' !== $v['status']) {
            throw new DomainError(
                'rzv_voucher',
                sprintf(
                    /* translators: %s: voucher status. */
                    __('The voucher is no longer valid (%s).', 'rezervacie'),
                    $this->statuses()[$v['status']] ?? $v['status']
                )
            );
        }
        $today = $this->k->get(Format::class)->date('Y-m-d', $this->k->clock()->now());
        if ($v['valid_to'] && $today > $v['valid_to']) {
            throw new DomainError(
                'rzv_voucher',
                /* translators: %s: expiry date. */
                sprintf(__('The voucher expired on %s.', 'rezervacie'), $this->date($v['valid_to']))
            );
        }
        if ('value' === $v['kind']) {
            if ((float) $v['balance'] <= 0) {
                throw new DomainError('rzv_voucher', __('The voucher has been used up.', 'rezervacie'));
            }
            return [
                'amount'  => round(min((float) $v['balance'], $remaining), 2),
                'entries' => 0,
            ];
        }
        if ((int) $v['service_id'] !== $serviceId) {
            $s = $this->k->repo(Tables::class)->row('services', (int) $v['service_id']);
            throw new DomainError(
                'rzv_voucher',
                /* translators: %s: service name. */
                sprintf(__('The voucher is valid only for the service: %s.', 'rezervacie'), $s['name'] ?? '?')
            );
        }
        if ((int) $v['entries_left'] <= 0) {
            throw new DomainError('rzv_voucher', __('The voucher has been used up.', 'rezervacie'));
        }
        return [
            'amount'  => round(min($servicePrice, $remaining), 2),
            'entries' => 1,
        ];
    }

    /**
     * Zaznamená čerpanie poukážky a upraví zostatok a vstupy.
     */
    public function redeem(int $voucherId, ?int $bookingId, float $amount, int $entries, string $note = ''): void
    {
        $this->repo()->insertUse([
            'voucher_id' => $voucherId,
            'booking_id' => $bookingId,
            'amount'     => $amount,
            'entries'    => $entries,
            'note'       => $note,
            'created_at' => $this->k->localNow(),
        ]);
        $this->repo()->reduceBalance($voucherId, $amount, $entries);
        $this->repo()->markUsedIfDepleted($voucherId);
    }

    /**
     * Vráti čerpanie pri zrušení rezervácie.
     */
    public function refundBooking(int $bookingId): void
    {
        foreach ($this->repo()->usesForBooking($bookingId) as $u) {
            $this->repo()->refundUse((int) $u['voucher_id'], (float) $u['amount'], (int) $u['entries']);
            $this->repo()->deleteUse((int) $u['id']);
        }
    }

    /**
     * Objednávka poukážky zákazníkom (stav nezaplatená).
     *
     * @param array<string,mixed> $d Údaje: type_id, buyer_name, buyer_email, buyer_phone, recipient, message, coupon.
     * @return array<string,mixed> Riadok poukážky.
     * @throws DomainError Ak sú vstupné údaje neplatné.
     */
    public function order(array $d): array
    {
        $type = $this->k->repo(Tables::class)->row('voucher_types', (int) ($d['type_id'] ?? 0));
        if (!$type || !$type['active'] || !$type['sell_online']) {
            throw new DomainError('rzv_input', __('This voucher is not available.', 'rezervacie'));
        }
        $name  = Sanitize::text((string) ($d['buyer_name'] ?? ''));
        $email = Sanitize::email((string) ($d['buyer_email'] ?? ''));
        if ('' === $name || false === Sanitize::isEmail($email)) {
            throw new DomainError('rzv_input', __('Enter a name and a valid e-mail address.', 'rezervacie'));
        }
        $price      = (float) $type['price'];
        $discount   = 0.0;
        $couponCode = null;
        if (!empty($d['coupon'])) {
            $c = $this->k->get(Coupons::class)->find((string) $d['coupon']);
            if (!$c) {
                throw new DomainError('rzv_coupon', __('This discount code does not exist.', 'rezervacie'));
            }
            $discount   = $this->k->get(Coupons::class)->discount($c, 'vouchers', $price, 0, $email);
            $couponCode = $c['code'];
        }
        $v = $this->createFromType($type, [
            'price'       => $price,
            'discount'    => $discount,
            'coupon_code' => $couponCode,
            'buyer_name'  => $name,
            'buyer_email' => $email,
            'buyer_phone' => $this->k->get(Customers::class)->phone((string) ($d['buyer_phone'] ?? '')),
            'recipient'   => Sanitize::text((string) ($d['recipient'] ?? '')),
            'message'     => Sanitize::textarea((string) ($d['message'] ?? '')),
            'status'      => 'unpaid',
            'source'      => 'web',
        ]);
        if ($couponCode) {
            $this->k->get(Coupons::class)->countUse($couponCode);
        }
        $toPay = round($price - $discount, 2);
        if ($toPay <= 0) {
            $this->activate((int) $v['id']);
            return (array) $this->get((int) $v['id']);
        }
        $this->k->get(Payments::class)->create([
            'voucher_id' => (int) $v['id'],
            'method'     => 'pending',
            'amount'     => $toPay,
        ]);
        $v = (array) $this->get((int) $v['id']);
        $this->k->get(Mailer::class)->voucherOrder($v);
        $this->k->get(Mailer::class)->adminText(
            /* translators: %s: voucher code. */
            sprintf(__('Voucher order %s', 'rezervacie'), $v['code']),
            $v['name'] . ' – ' . $this->k->get(Format::class)->money($toPay) . "\n" . $name . ' ' . $email
                . "\n\n" . $this->k->urls()->admin('rzv-vouchers', ['edit' => $v['id']])
        );
        return $v;
    }

    /**
     * Vytvorí poukážku podľa typu poukážky a doplnkových údajov.
     *
     * @param array<string,mixed> $type  Riadok typu poukážky.
     * @param array<string,mixed> $extra Údaje, ktoré prepíšu predvolené hodnoty.
     * @return array<string,mixed> Riadok vytvorenej poukážky.
     */
    public function createFromType(array $type, array $extra): array
    {
        $row = [
            'code'          => $this->generateCode(),
            'token'         => $this->k->get(Booking::class)->token(),
            'type_id'       => (int) $type['id'],
            'kind'          => $type['kind'],
            'name'          => $type['name'],
            'service_id'    => 'value' === $type['kind'] ? null : (int) $type['service_id'],
            'initial_value' => 'value' === $type['kind'] ? (float) $type['value'] : (float) $type['price'],
            'balance'       => 'value' === $type['kind'] ? (float) $type['value'] : 0,
            'entries_total' => 'pass' === $type['kind']
                ? max(1, (int) $type['entries'])
                : ('service' === $type['kind'] ? 1 : 0),
            'price'         => (float) $type['price'],
            'locale'        => $this->k->translator()->locale(),
            'created_at'    => $this->k->localNow(),
        ];
        $row['entries_left'] = $row['entries_total'];
        $row                 = array_merge($row, $extra);
        $id                  = $this->repo()->insert($row);
        return (array) $this->get($id);
    }

    /**
     * Aktivuje poukážku (nastaví platnosť) a voliteľne ju odošle e-mailom.
     *
     * @return array<string,mixed>|null Aktuálny riadok poukážky.
     */
    public function activate(int $id, bool $send = true): ?array
    {
        $v = $this->get($id);
        if (!$v || 'unpaid' !== $v['status']) {
            return $v;
        }
        $type = $v['type_id'] ? $this->k->repo(Tables::class)->row('voucher_types', (int) $v['type_id']) : null;
        $days = $type ? (int) $type['validity_days'] : 365;
        $this->repo()->update($id, [
            'status'       => 'active',
            'activated_at' => $this->k->localNow(),
            'valid_to'     => $v['valid_to'] ?: $this->k->get(Format::class)->date(
                'Y-m-d',
                $this->k->clock()->now() + max(1, $days) * 86400
            ),
        ]);
        $v = (array) $this->get($id);
        $this->k->events()->dispatch('rezervacie_voucher_activated', $v);
        if ($send && $v['buyer_email']) {
            $this->k->get(Mailer::class)->voucher($v);
        }
        return $v;
    }

    /**
     * Načíta poukážku podľa ID.
     *
     * @return array<string,mixed>|null Riadok poukážky alebo null.
     */
    public function get(int $id): ?array
    {
        return $this->k->repo(Tables::class)->row('vouchers', $id);
    }

    /**
     * Vygeneruje unikátny kód poukážky.
     *
     * @return string Kód v tvare PREDPONA-XXXX-XXXX.
     */
    public function generateCode(): string
    {
        $alpha  = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $prefix = $this->k->get(Coupons::class)->normalize((string) $this->k->config()->get('voucher_prefix', 'DAR'));
        do {
            $s = '';
            for ($i = 0; $i < 8; $i++) {
                $s .= $alpha[random_int(0, strlen($alpha) - 1)];
            }
            $code = ($prefix ? $prefix . '-' : '') . substr($s, 0, 4) . '-' . substr($s, 4);
        } while ($this->find($code));
        return $code;
    }

    /**
     * Vráti verejnú URL poukážky.
     *
     * @param array<string,mixed> $v Riadok poukážky.
     */
    public function url(array $v): string
    {
        return Url::withQuery($this->k->urls()->home('/'), ['rzv_voucher' => $v['token']]);
    }

    /**
     * Vráti popis hodnoty poukážky (suma, služba alebo počet vstupov).
     *
     * @param array<string,mixed> $v Riadok poukážky.
     */
    public function valueLabel(array $v): string
    {
        if ('value' === $v['kind']) {
            return $this->k->get(Format::class)->money($v['initial_value']);
        }
        $s    = $this->k->repo(Tables::class)->row('services', (int) $v['service_id']);
        $name = $s['name'] ?? __('service', 'rezervacie');
        return 'pass' === $v['kind'] ? $v['entries_total'] . '× ' . $name : $name;
    }

    /**
     * Vráti popis zostávajúcej hodnoty alebo počtu vstupov.
     *
     * @param array<string,mixed> $v Riadok poukážky.
     */
    public function remainingLabel(array $v): string
    {
        return 'value' === $v['kind']
            ? $this->k->get(Format::class)->money($v['balance'])
            /* translators: 1: entries left, 2: total entries. */
            : sprintf(__('%1$d / %2$d entries', 'rezervacie'), (int) $v['entries_left'], (int) $v['entries_total']);
    }

    /**
     * Zistí, či existuje aspoň jedna aktívna poukážka.
     */
    public function hasActive(): bool
    {
        return $this->repo()->hasActive();
    }

    /**
     * Naformátuje dátum (bez času) alebo vráti pomlčku, ak je prázdny.
     */
    public function date(?string $d): string
    {
        return $d
            ? $this->k->get(Format::class)->date(
                _x('n/j/Y', 'date format', 'rezervacie'),
                $this->k->get(Format::class)->ts($d . ' 12:00:00')
            )
            : '—';
    }

    /**
     * Zruší nezaplatené objednávky staršie ako voucher_pay_days a expiruje staré poukážky.
     */
    public function cron(): void
    {
        $days = max(1, (int) $this->k->config()->get('voucher_pay_days', 7));
        $old  = $this->repo()->staleUnpaid($this->k->localTime($this->k->clock()->now() - $days * 86400));
        foreach ($old as $v) {
            $this->repo()->update($v['id'], ['status' => 'cancelled']);
            $this->k->get(Payments::class)->cancelPendingForVoucher($v['id']);
            if ($v['coupon_code']) {
                $this->k->get(Coupons::class)->countUse($v['coupon_code'], -1);
            }
        }
        $this->repo()->expireOld($this->k->get(Format::class)->date('Y-m-d', $this->k->clock()->now()));
    }

    /**
     * Repozitár poukážok.
     */
    private function repo(): VoucherRepository
    {
        return $this->k->repo(VoucherRepository::class);
    }
}
