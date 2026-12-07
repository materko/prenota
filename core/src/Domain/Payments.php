<?php

/**
 * - Platby rezervácií a poukážok: evidencia, pokyny na úhradu a QR kód.
 * - Platbu môže uhradiť prevodom (QR), v hotovosti, kartou na mieste alebo online cez Stripe.
 * - Po zaplatení prepočíta uhradenú sumu rezervácie, prípadne ju potvrdí a aktivuje poukážku.
 */

declare(strict_types=1);

namespace Prenota\Core\Domain;

use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Payment\PayBySquare;
use Prenota\Core\Storage\Repository\PaymentRepository;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Text\Sanitize;

use function Prenota\Core\__;
use function Prenota\Core\_x;

final class Payments
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Popisy hodnôt (stĺpec method) v jazyku používateľa.
     *
     * @return array<string,string>
     */
    public function methods(): array
    {
        return [
            'pending'  => _x('Unpaid', 'payment method', 'rezervacie'),
            'stripe'   => __('Online by card', 'rezervacie'),
            'transfer' => __('Bank transfer / QR', 'rezervacie'),
            'cash'     => __('Cash', 'rezervacie'),
            'card'     => __('Card on site', 'rezervacie'),
            'voucher'  => __('Voucher', 'rezervacie'),
            'other'    => __('Other', 'rezervacie'),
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
            'pending'   => _x('Pending', 'payment status', 'rezervacie'),
            'paid'      => __('Paid', 'rezervacie'),
            'cancelled' => _x('Cancelled', 'payment status', 'rezervacie'),
            'refunded'  => __('Refunded', 'rezervacie'),
        ];
    }

    /**
     * Vytvorí platbu a ak je rovno zaplatená, spracuje následky.
     *
     * @param array<string,mixed> $d Údaje platby (booking_id, voucher_id, method, amount, status, reference,
     *                               provider_ref, note).
     */
    public function create(array $d): int
    {
        $row = [
            'booking_id'   => !empty($d['booking_id']) ? (int) $d['booking_id'] : null,
            'voucher_id'   => !empty($d['voucher_id']) ? (int) $d['voucher_id'] : null,
            'method'       => isset($this->methods()[$d['method'] ?? '']) ? $d['method'] : 'other',
            'amount'       => round((float) ($d['amount'] ?? 0), 2),
            'status'       => $d['status'] ?? 'pending',
            'reference'    => $d['reference'] ?? null,
            'provider_ref' => $d['provider_ref'] ?? null,
            'note'         => isset($d['note']) ? Sanitize::text((string) $d['note']) : null,
            'created_at'   => $this->k->localNow(),
            'paid_at'      => ($d['status'] ?? '') === 'paid' ? $this->k->localNow() : null,
        ];
        $id = $this->repo()->insert($row);
        if (!$row['reference']) {
            $this->repo()->update($id, ['reference' => $this->vsFor($row)]);
        }
        if ('paid' === $row['status']) {
            $this->afterPaid((array) $this->get($id));
        }
        return $id;
    }

    /**
     * Variabilný symbol: rezervácia = ID, poukážka = 9 000 000 + ID.
     *
     * @param array<string,mixed> $row Riadok platby.
     */
    public function vsFor(array $row): string
    {
        return !empty($row['voucher_id'])
            ? (string) (9000000 + (int) $row['voucher_id'])
            : (string) (int) $row['booking_id'];
    }

    /**
     * Načíta platbu podľa ID.
     *
     * @return array<string,mixed>|null Riadok platby alebo null.
     */
    public function get(int $id): ?array
    {
        return $this->k->repo(Tables::class)->row('payments', $id);
    }

    /**
     * Vráti platby rezervácie od najstaršej.
     *
     * @return array<int,array<string,mixed>> Zoznam platieb.
     */
    public function forBooking(int $bookingId): array
    {
        return $this->k->repo(Tables::class)->all('payments', 'booking_id = ' . $bookingId, 'id ASC');
    }

    /**
     * Vráti platby poukážky od najstaršej.
     *
     * @return array<int,array<string,mixed>> Zoznam platieb.
     */
    public function forVoucher(int $voucherId): array
    {
        return $this->k->repo(Tables::class)->all('payments', 'voucher_id = ' . $voucherId, 'id ASC');
    }

    /**
     * Označí platbu ako zaplatenú (webhook, návrat zo Stripe alebo ručne v admine).
     *
     * @return array<string,mixed>|null Aktuálny riadok platby.
     */
    public function markPaid(int $id, string $method = '', string $providerRef = ''): ?array
    {
        $p = $this->get($id);
        if (!$p || 'paid' === $p['status']) {
            return $p;
        }
        $upd = [
            'status'  => 'paid',
            'paid_at' => $this->k->localNow(),
        ];
        if ($method && isset($this->methods()[$method])) {
            $upd['method'] = $method;
        }
        if ($providerRef) {
            $upd['provider_ref'] = $providerRef;
        }
        // Atomicky – webhook a návrat zo Stripe môžu prísť naraz.
        if (!$this->repo()->markPaidIfPending($id, $upd['paid_at'])) {
            return $this->get($id);
        }
        $this->repo()->update($id, $upd);
        $p = (array) $this->get($id);
        $this->afterPaid($p);
        return $p;
    }

    /**
     * Po zaplatení prepočíta uhradenú sumu rezervácie, potvrdí ju a aktivuje poukážku.
     *
     * @param array<string,mixed> $p Riadok zaplatenej platby.
     */
    private function afterPaid(array $p): void
    {
        if ($p['booking_id']) {
            $bid = (int) $p['booking_id'];
            $sum = $this->repo()->sumPaidForBooking($bid);
            $this->repo()->updateBookingPaid($bid, $sum, $this->k->localNow());
            $b = $this->k->get(Booking::class)->get($bid);
            if ($b && 'awaiting_payment' === $b['status']) {
                $svc    = $this->k->repo(Tables::class)->row('services', (int) $b['service_id']);
                $status = !empty($svc['auto_confirm']) ? 'confirmed' : 'pending';
                $this->repo()->updateBookingStatus($bid, $status);
                $b = (array) $this->k->get(Booking::class)->get($bid);
                $this->k->get(Mailer::class)->booking($b, $status);
                $this->k->get(Mailer::class)->adminNew($b);
            }
            $this->k->events()->dispatch('rezervacie_booking_paid', $b, $p);
        }
        if ($p['voucher_id']) {
            $v = $this->k->get(Vouchers::class)->get((int) $p['voucher_id']);
            if ($v && 'unpaid' === $v['status']) {
                $this->k->get(Vouchers::class)->activate((int) $v['id']);
            }
        }
    }

    /**
     * Platobné údaje pre nezaplatenú poukážku.
     *
     * @return array<string,mixed>|null Pokyny na úhradu alebo null.
     */
    public function pendingForVoucher(int $voucherId): ?array
    {
        foreach ($this->forVoucher($voucherId) as $p) {
            if ('pending' === $p['status']) {
                $v = $this->k->get(Vouchers::class)->get($voucherId);
                return $this->instructions(
                    $p,
                    /* translators: %s: voucher code. Bank payment note - keep short and ASCII-safe. */
                    sprintf(_x('Voucher %s', 'payment note', 'rezervacie'), $v['code'] ?? ''),
                    null
                );
            }
        }
        return null;
    }

    /**
     * Údaje na zaplatenie: QR (PAY by square), IBAN, VS, odkaz na online platbu.
     *
     * @param array<string,mixed> $p       Riadok platby.
     * @param string               $note    Poznámka pre príjemcu.
     * @param string|null          $dueDate Dátum splatnosti (Y-m-d) alebo null.
     * @return array<string,mixed> Pokyny na úhradu.
     */
    public function instructions(array $p, string $note, ?string $dueDate): array
    {
        $out = [
            'amount'     => (float) $p['amount'],
            'vs'         => $p['reference'],
            'payment_id' => (int) $p['id'],
        ];
        if ($this->k->config()->get('qr_enabled') && $this->k->config()->get('iban')) {
            $out['iban']        = trim(chunk_split(
                strtoupper((string) preg_replace('/\s+/', '', (string) $this->k->config()->get('iban'))),
                4,
                ' '
            ));
            $out['beneficiary'] = $this->k->config()->get('beneficiary');
            $out['qr']          = PayBySquare::encode([
                'iban'   => $this->k->config()->get('iban'),
                'bic'    => $this->k->config()->get('bic'),
                'amount' => (float) $p['amount'],
                'vs'     => $p['reference'],
                'note'   => $note,
                'name'   => $this->k->config()->get('beneficiary') ?: $this->k->config()->get('business_name'),
                'due'    => $dueDate,
            ]);
        }
        if ($this->k->config()->get('online_enabled') && $this->k->get(Stripe::class)->configured()) {
            $out['online_url'] = $this->k->urls()->rest('pay/' . $p['id']) . '?k=' . $this->sign((int) $p['id']);
        }
        return $out;
    }

    /**
     * Údaje na zaplatenie zostatku rezervácie (vytvorí čakajúcu platbu, ak treba).
     *
     * @param array<string,mixed> $b Riadok rezervácie.
     * @return array<string,mixed>|null Pokyny na úhradu alebo null, ak nie je čo platiť.
     */
    public function forBookingDue(array $b): ?array
    {
        $due = $this->k->get(Pricing::class)->due($b);
        if ($due <= 0 || in_array($b['status'], ['cancelled', 'no_show'], true)) {
            return null;
        }
        $pending = null;
        foreach ($this->forBooking((int) $b['id']) as $p) {
            if ('pending' === $p['status']) {
                $pending = $p;
            }
        }
        $amount = 'awaiting_payment' === $b['status'] && (float) $b['pay_online'] > 0 ? (float) $b['pay_online'] : $due;
        if (!$pending) {
            $pending = $this->get($this->create([
                'booking_id' => (int) $b['id'],
                'method'     => 'pending',
                'amount'     => $amount,
            ]));
        } elseif (abs((float) $pending['amount'] - $amount) > 0.001) {
            $this->repo()->update((int) $pending['id'], ['amount' => $amount]);
            $pending['amount'] = $amount;
        }
        $qrDays  = (int) $this->k->config()->get('qr_due_days', 0);
        $dueDate = $qrDays > 0
            ? $this->k->get(Format::class)->date('Y-m-d', $this->k->clock()->now() + $qrDays * 86400)
            : substr($b['start_at'], 0, 10);
        /* translators: %1$d: booking ID, %2$s: service name. Bank payment note - keep short and ASCII-safe. */
        return $this->instructions(
            (array) $pending,
            sprintf(_x('Booking %1$d %2$s', 'payment note', 'rezervacie'), $b['id'], $b['service_name']),
            $dueDate
        );
    }

    /**
     * Podpíše ID platby (HMAC) pre odkazy na platbu a QR kód.
     *
     * @return string Skrátený podpis.
     */
    public function sign(int $id): string
    {
        return substr($this->k->secrets()->hmac('rzv-pay-' . $id), 0, 20);
    }

    /**
     * Uloží referenciu platby u poskytovateľa (napr. ID Stripe Checkout Session).
     */
    public function setProviderRef(int $id, string $providerRef): void
    {
        $this->repo()->update($id, ['provider_ref' => $providerRef]);
    }

    /**
     * Zruší čakajúce platby rezervácie (nahradené inou platbou).
     */
    public function cancelPendingForBooking(int $bookingId): void
    {
        $this->repo()->cancelPendingForBooking($bookingId);
    }

    /**
     * Zruší čakajúce platby poukážky.
     */
    public function cancelPendingForVoucher(int $voucherId): void
    {
        $this->repo()->cancelPendingForVoucher($voucherId);
    }

    /** Uvoľní termíny nezaplatené v časovom limite. */
    public function cron(): void
    {
        foreach ($this->repo()->expiredAwaitingBookingIds($this->k->localNow()) as $id) {
            try {
                $this->k->get(Booking::class)->setStatus($id, 'cancelled', false);
            } catch (DomainError $e) {
                // Rovnako ako pred prevodom: výsledok sa nekontroluje, iterácia pokračuje ďalej.
            }
            $this->repo()->cancelPendingForBooking($id);
        }
    }

    /**
     * Text pre e-mail: {platba}.
     *
     * @param array<string,mixed>|null $ins Pokyny na úhradu.
     * @return string Text s platobnými údajmi.
     */
    public function emailText(?array $ins): string
    {
        if (!$ins) {
            return '';
        }
        $lines = [];
        if (!empty($ins['iban'])) {
            $qrLink = !empty($ins['payment_id'])
                ? $this->k->urls()->rest('qr/' . $ins['payment_id']) . '?k=' . $this->sign((int) $ins['payment_id'])
                : '';
            $lines[] = strtr((string) $this->k->config()->get('tpl_payment_text'), [
                '{iban}'     => $ins['iban'],
                '{suma}'     => $this->k->get(Format::class)->money($ins['amount']),
                '{vs}'       => $ins['vs'],
                '{qr_odkaz}' => $qrLink,
                '{prijemca}' => $ins['beneficiary'] ?? '',
            ]);
        }
        if (!empty($ins['online_url'])) {
            /* translators: %s: payment link URL. */
            $lines[] = sprintf(__('Pay by card online: %s', 'rezervacie'), $ins['online_url']);
        }
        return implode("\n\n", $lines);
    }

    /**
     * Repozitár platieb.
     */
    private function repo(): PaymentRepository
    {
        return $this->k->repo(PaymentRepository::class);
    }
}
