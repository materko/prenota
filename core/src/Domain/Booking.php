<?php

/**
 * - Rezervácie: vytvorenie s kontrolou termínu, úprava, zmena stavu, zoznam a dotazy.
 * - Vytvorenie beží pod zámkom proti dvojitej rezervácii rovnakého termínu.
 * - Zrušenie a obnovenie rezervácie vyrovnáva použitie zľavového kódu a poukážky cez Pricing.
 */

declare(strict_types=1);

namespace Prenota\Core\Domain;

use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Security\Token;
use Prenota\Core\Storage\Repository\BookingRepository;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Text\Sanitize;

use function Prenota\Core\__;
use function Prenota\Core\_x;

final class Booking
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Popisy hodnôt (STATUSES) v jazyku používateľa.
     *
     * @return array<string,string>
     */
    public function statuses(): array
    {
        return [
            'awaiting_payment' => __('Awaiting payment', 'rezervacie'),
            'pending'          => __('Awaiting confirmation', 'rezervacie'),
            'confirmed'        => __('Confirmed', 'rezervacie'),
            'completed'        => __('Completed', 'rezervacie'),
            'no_show'          => __('No-show', 'rezervacie'),
            'cancelled'        => _x('Cancelled', 'booking status', 'rezervacie'),
        ];
    }

    /**
     * Vytvorí rezerváciu.
     *
     * $d: service_id, worker_id (0 = ktokoľvek), date (Y-m-d), time (H:i), addons[], answers{field_id:val},
     *     first_name, last_name, email, phone, note, [status, internal_note, price, force] (admin).
     *
     * @param array<string,mixed> $d     Vstupné údaje rezervácie.
     * @param bool                $admin Či ide o vytvorenie z administrácie (bez obmedzení online rezervácie).
     * @return array<string,mixed> Riadok rezervácie.
     * @throws DomainError Ak sú údaje neplatné, termín nie je voľný alebo sa rezerváciu nepodarilo uložiť.
     */
    public function create(array $d, bool $admin = false): array
    {
        $serviceId = (int) ($d['service_id'] ?? 0);
        $workerId  = (int) ($d['worker_id'] ?? 0);
        $date      = (string) ($d['date'] ?? '');
        $time      = (string) ($d['time'] ?? '');
        $addons    = array_map('intval', (array) ($d['addons'] ?? []));

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $time)) {
            throw new DomainError('rzv_input', __('Invalid date or time.', 'rezervacie'));
        }

        $customer = $this->k->get(Customers::class)->validate($d, $admin);
        if (!$admin && !empty($customer['id']) && !empty($customer['blocked'])) {
            throw new DomainError(
                'rzv_blocked',
                __('Online booking is not possible. Please contact us by phone.', 'rezervacie')
            );
        }

        $answers = $this->k->get(Fields::class)->validate($serviceId, (array) ($d['answers'] ?? []), $admin);

        $schedule = $this->k->get(Slots::class)->make($serviceId, $addons, $workerId, 0, $admin);
        if (!$schedule || !$schedule->workerIds()) {
            throw new DomainError('rzv_input', __('This service is not available.', 'rezervacie'));
        }

        $lock = 'rzv_book_' . $this->k->db()->table('bookings');
        $this->k->lock()->acquire($lock, 10);
        try {
            $schedule->load($date, $date);
            $startAt = $date . ' ' . $time . ':00';

            // Pracovník 0 = prenájom bez pracovníka, null = nič voľné.
            $ids        = $schedule->workerIds();
            $candidates = $workerId && in_array($workerId, $ids, true) ? [$workerId] : $ids;
            if ($admin && !empty($d['force'])) {
                $chosen = $candidates[0] ?? null;
            } elseif ($admin) {
                $chosen = null;
                foreach ($candidates as $wid) {
                    if ($schedule->check($wid, $startAt, true)) {
                        $chosen = $wid;
                        break;
                    }
                }
            } else {
                $free   = $schedule->day($date)[$time] ?? [];
                $chosen = $free ? $free[0] : null;
            }
            if (null === $chosen) {
                throw new DomainError(
                    'rzv_taken',
                    __('This time slot is no longer available. Please choose another time.', 'rezervacie')
                );
            }

            $service   = $this->k->repo(Tables::class)->row('services', $serviceId);
            $addonRows = $this->addonRows($serviceId, $addons);
            $codes     = array_filter(array_merge((array) ($d['codes'] ?? []), [(string) ($d['code'] ?? '')]));
            $quote     = $this->k->get(Pricing::class)->quote(
                $serviceId,
                $addons,
                $codes,
                (string) ($customer['email'] ?? ''),
                $admin
            );
            $price = $quote['base'];
            if ($admin && isset($d['price']) && '' !== $d['price']) {
                $price = (float) $d['price'];
            }

            $startTs = $this->k->get(Format::class)->ts($startAt);
            $endAt   = $this->k->localTime($startTs + $schedule->duration() * 60);

            $customerId = $this->k->get(Customers::class)->upsert($customer);

            $status = ($service['auto_confirm'] ?? null) ? 'confirmed' : 'pending';
            if ($admin && !empty($d['status']) && isset($this->statuses()[$d['status']])) {
                $status = $d['status'];
            }
            $expires = null;
            if (!$admin && $quote['online_required'] && $quote['pay_online'] > 0) {
                $status  = 'awaiting_payment';
                $expires = $this->k->localTime(
                    $this->k->clock()->now() + max(10, (int) $this->k->config()->get('payment_timeout', 30)) * 60
                );
            }

            $now = $this->k->localNow();
            $row = [
                'token'          => $this->token(),
                'customer_id'    => $customerId,
                'service_id'     => $serviceId,
                'worker_id'      => $chosen,
                'start_at'       => $startAt,
                'end_at'         => $endAt,
                'status'         => $status,
                'price'          => $price,
                'discount'       => $quote['discount'],
                'coupon_code'    => $quote['coupon'],
                'loyalty_level'  => $quote['loyalty_level'],
                'voucher_id'     => $quote['voucher']['id'] ?? null,
                'voucher_amount' => $quote['voucher_amount'],
                'pay_online'     => $quote['pay_online'],
                'expires_at'     => $expires,
                'addons'         => json_encode($addonRows),
                'answers'        => json_encode($answers),
                'note'           => Sanitize::textarea((string) ($d['note'] ?? '')),
                'internal_note'  => $admin ? Sanitize::textarea((string) ($d['internal_note'] ?? '')) : '',
                'source'         => $admin ? 'admin' : 'web',
                'created_at'     => $now,
                'updated_at'     => $now,
            ];
            /** @var array<string,scalar|null> $row */
            $row = $this->k->events()->filter('rezervacie_booking_before_insert', $row, $d, $admin);
            $id  = $this->repo()->insert($row);
            if ($id) {
                $this->k->get(Pricing::class)->commit(['id' => $id], $quote);
            }
        } finally {
            $this->k->lock()->release($lock);
        }

        if (!$id) {
            throw new DomainError('rzv_db', __('The booking could not be saved.', 'rezervacie'));
        }
        $booking = $this->get($id);
        if (!$booking) {
            throw new DomainError('rzv_db', __('The booking could not be saved.', 'rezervacie'));
        }
        $this->k->events()->dispatch('rezervacie_booking_created', $booking, $d, $admin);
        if ('awaiting_payment' === $status) {
            return $booking; // E-maily sa pošlú po zaplatení.
        }
        if (!$admin || !empty($d['notify'])) {
            $this->k->get(Mailer::class)->booking($booking, 'confirmed' === $status ? 'confirmed' : 'pending');
        }
        if (!$admin) {
            $this->k->get(Mailer::class)->adminNew($booking);
        }
        return $booking;
    }

    /**
     * Admin úprava (presun termínu, pracovník, cena, poznámky, stav).
     *
     * @param int                 $id ID rezervácie.
     * @param array<string,mixed> $d  Meniteľné polia rezervácie.
     * @return array<string,mixed> Upravená rezervácia.
     * @throws DomainError Ak rezervácia neexistuje, služba je neplatná alebo termín koliduje.
     */
    public function update(int $id, array $d): array
    {
        $b = $this->get($id);
        if (!$b) {
            throw new DomainError('rzv_404', __('Booking not found.', 'rezervacie'));
        }
        $upd   = [];
        $moved = false;

        $serviceId = isset($d['service_id']) ? (int) $d['service_id'] : (int) $b['service_id'];
        $workerId  = isset($d['worker_id']) ? (int) $d['worker_id'] : (int) $b['worker_id'];
        $date      = $d['date'] ?? substr($b['start_at'], 0, 10);
        $time      = $d['time'] ?? substr($b['start_at'], 11, 5);
        $startAt   = $date . ' ' . $time . ':00';
        $addons    = isset($d['addons'])
            ? array_map('intval', (array) $d['addons'])
            : array_map('intval', array_column($b['addons_list'], 'id'));

        if (
            $serviceId !== (int) $b['service_id']
            || $workerId !== (int) $b['worker_id']
            || $startAt !== $b['start_at']
            || isset($d['addons'])
        ) {
            $schedule = $this->k->get(Slots::class)->make($serviceId, $addons, $workerId, $id, true);
            if (!$schedule) {
                throw new DomainError('rzv_input', __('Invalid service.', 'rezervacie'));
            }
            $schedule->load($date, $date);
            if (empty($d['force']) && !$schedule->check($workerId, $startAt, true)) {
                throw new DomainError(
                    'rzv_taken',
                    __('The time slot conflicts with another booking or block.', 'rezervacie')
                );
            }
            $upd['service_id'] = $serviceId;
            $upd['worker_id']  = $workerId;
            $upd['start_at']   = $startAt;
            $upd['end_at']     = isset($d['end_at'])
                ? $d['end_at']
                : $this->k->localTime($this->k->get(Format::class)->ts($startAt) + $schedule->duration() * 60);
            $upd['addons']     = json_encode($this->addonRows($serviceId, $addons));
            $moved             = $startAt !== $b['start_at'];
            if ($moved) {
                $upd['reminder_sent'] = 0;
            }
        }
        foreach (['price', 'paid', 'discount'] as $k) {
            if (isset($d[$k]) && '' !== $d[$k]) {
                $upd[$k] = (float) $d[$k];
            }
        }
        foreach (['note', 'internal_note'] as $k) {
            if (isset($d[$k])) {
                $upd[$k] = Sanitize::textarea((string) $d[$k]);
            }
        }
        if ($upd) {
            $upd['updated_at'] = $this->k->localNow();
            $this->repo()->update($id, $upd);
        }
        if (!empty($d['status']) && $d['status'] !== $b['status']) {
            $this->setStatus($id, $d['status'], !empty($d['notify']));
        } elseif ($moved && !empty($d['notify'])) {
            $this->k->get(Mailer::class)->booking($this->mustGet($id), 'changed');
        }
        if ($moved) {
            $this->k->get(Waitlist::class)->onSlotFreed($b);
        }
        $this->k->events()->dispatch('rezervacie_booking_updated', $this->get($id), $b);
        return $this->mustGet($id);
    }

    /**
     * Zmení stav rezervácie, vyrieši kódy a poukážky, odošle e-mail a uvoľní termín čakateľom.
     *
     * @param int    $id     ID rezervácie.
     * @param string $status Nový stav (kľúč z self::statuses()).
     * @param bool   $notify Či poslať zákazníkovi e-mail.
     * @return array<string,mixed> Rezervácia po zmene.
     * @throws DomainError Ak rezervácia neexistuje alebo je stav neplatný.
     */
    public function setStatus(int $id, string $status, bool $notify = true): array
    {
        $b = $this->get($id);
        if (!$b || !isset($this->statuses()[$status])) {
            throw new DomainError('rzv_input', __('Invalid status.', 'rezervacie'));
        }
        if ($b['status'] === $status) {
            return $b;
        }
        $this->repo()->update($id, ['status' => $status, 'updated_at' => $this->k->localNow()]);
        if ('cancelled' === $status) {
            $this->k->get(Pricing::class)->release($b);
            $this->repo()->cancelPendingPayments($id);
        } elseif ('cancelled' === $b['status']) {
            // Obnovenie zrušenej rezervácie – znovu započítať kód / poukážku.
            if ($b['coupon_code']) {
                $this->k->get(Coupons::class)->countUse($b['coupon_code']);
            }
            if ($b['voucher_id'] && (float) $b['voucher_amount'] > 0) {
                $v = $this->k->get(Vouchers::class)->get((int) $b['voucher_id']);
                /* translators: %d: booking ID. */
                $this->k->get(Vouchers::class)->redeem(
                    (int) $b['voucher_id'],
                    $id,
                    (float) $b['voucher_amount'],
                    $v && 'value' !== $v['kind'] ? 1 : 0,
                    sprintf(__('Booking #%d restored', 'rezervacie'), $id)
                );
            }
        }
        $nb = $this->mustGet($id);
        $this->k->events()->dispatch('rezervacie_booking_status', $nb, $b['status']);
        if ($notify && in_array($status, ['confirmed', 'cancelled'], true) && 'awaiting_payment' !== $b['status']) {
            $this->k->get(Mailer::class)->booking($nb, $status);
        }
        if ('cancelled' === $status) {
            $this->k->get(Waitlist::class)->onSlotFreed($b);
        }
        return $nb;
    }

    /**
     * Zrušenie zákazníkom cez odkaz z e-mailu.
     *
     * @param string $token Token rezervácie z odkazu.
     * @return array<string,mixed> Zrušená rezervácia.
     * @throws DomainError Ak rezervácia neexistuje alebo zrušenie už nie je možné.
     */
    public function cancelByCustomer(string $token): array
    {
        $b = $this->byToken($token);
        if (!$b) {
            throw new DomainError('rzv_404', __('Booking not found.', 'rezervacie'));
        }
        $this->canCustomerCancel($b);
        $nb = $this->setStatus((int) $b['id'], 'cancelled', true);
        $this->k->get(Mailer::class)->adminCancelled($nb);
        return $nb;
    }

    /**
     * Zistí, či môže zákazník rezerváciu ešte sám zrušiť (stav, nastavenie, lehota).
     *
     * @param array<string,mixed> $b Riadok rezervácie.
     * @return true
     * @throws DomainError Ak zrušenie nie je (už) možné, s dôvodom.
     */
    public function canCustomerCancel(array $b): bool
    {
        if (!in_array($b['status'], ['pending', 'confirmed', 'awaiting_payment'], true)) {
            throw new DomainError('rzv_state', __('This booking can no longer be cancelled.', 'rezervacie'));
        }
        if (!$this->k->config()->get('cancel_allowed')) {
            throw new DomainError(
                'rzv_state',
                __('Online cancellation is not allowed. Please contact us.', 'rezervacie')
            );
        }
        $limit = (float) $this->k->config()->get('cancel_hours_before', 0) * 3600;
        if ($this->k->get(Format::class)->ts($b['start_at']) - $this->k->clock()->now() < $limit) {
            throw new DomainError(
                'rzv_late',
                sprintf(
                    /* translators: %s: number of hours before the appointment. */
                    __(
                        'You can cancel the booking at most %s hours before the appointment. Please contact us.',
                        'rezervacie'
                    ),
                    $this->k->config()->get('cancel_hours_before')
                )
            );
        }
        return true;
    }

    /**
     * Načíta rezerváciu podľa ID aj s údajmi zákazníka, služby a pracovníka.
     *
     * @return array<string,mixed>|null Rezervácia alebo null.
     */
    public function get(int $id): ?array
    {
        $r = $this->repo()->find($id);
        return $r ? $this->hydrate($r) : null;
    }

    /**
     * Načíta rezerváciu podľa verejného tokenu (po overení formátu tokenu).
     *
     * @return array<string,mixed>|null Rezervácia alebo null.
     */
    public function byToken(string $token): ?array
    {
        if (!preg_match('/^[a-zA-Z0-9]{20,64}$/', $token)) {
            return null;
        }
        $r = $this->repo()->findByToken($token);
        return $r ? $this->hydrate($r) : null;
    }

    /**
     * Zoznam s filtrami: from, to (Y-m-d), status, worker_id, service_id, customer_id, q, limit, offset.
     *
     * @param array<string,mixed> $f Filtre zoznamu.
     * @return array<int,array<string,mixed>> Zoznam rezervácií.
     */
    public function query(array $f = []): array
    {
        $rows = $this->repo()->search($this->repoFilters($f));
        return array_map(fn (array $r): array => $this->hydrate($r), $rows);
    }

    /**
     * Spočíta rezervácie podľa rovnakých filtrov ako query().
     *
     * @param array<string,mixed> $f Filtre zoznamu.
     */
    public function count(array $f = []): int
    {
        return $this->repo()->count($this->repoFilters($f));
    }

    /**
     * Riadky doplnkových služieb (id, názov, cena, trvanie) povolené pre danú službu.
     *
     * @param int[] $ids Vybrané ID doplnkov.
     * @return array<int,array<string,mixed>> Zoznam doplnkov na uloženie do rezervácie.
     */
    public function addonRows(int $serviceId, array $ids): array
    {
        $allowed = $this->k->get(Addons::class)->forService($serviceId);
        $t       = $this->k->repo(Tables::class);
        $out     = [];
        foreach (array_intersect($ids, $allowed) as $aid) {
            $a = $t->row('addons', $aid);
            if ($a) {
                $out[] = [
                    'id'       => (int) $a['id'],
                    'name'     => $a['name'],
                    'price'    => (float) $a['price'],
                    'duration' => (int) $a['duration'],
                ];
            }
        }
        return $out;
    }

    /**
     * Vygeneruje náhodný token rezervácie pre verejný odkaz.
     *
     * @return string Alfanumerický token dĺžky 32.
     */
    public function token(): string
    {
        return Token::random(32);
    }

    /**
     * Verejný odkaz na správu rezervácie zákazníkom.
     *
     * @param array<string,mixed> $b Riadok rezervácie.
     */
    public function manageUrl(array $b): string
    {
        return $this->k->urls()->booking(['rzv_manage' => $b['token']]);
    }

    /**
     * Prevedie verejné filtre (dátumy Y-m-d, nepreložené stavy) na filtre pre repozitár
     * (hraničné časy v časovej zóne stránky, stavy obmedzené na platné hodnoty).
     *
     * @param array<string,mixed> $f Filtre zoznamu.
     * @return array<string,mixed> Filtre pre BookingRepository::search()/count().
     */
    private function repoFilters(array $f): array
    {
        if (!empty($f['from'])) {
            $f['from'] = $f['from'] . ' 00:00:00';
        }
        if (!empty($f['to'])) {
            $tz        = $this->k->clock()->timezone();
            $f['to']   = (new \DateTimeImmutable((string) $f['to'], $tz))->modify('+1 day')->format('Y-m-d')
                . ' 00:00:00';
        }
        if (!empty($f['status'])) {
            $st = array_values(array_intersect((array) $f['status'], array_keys($this->statuses())));
            if ($st) {
                $f['status'] = $st;
            } else {
                unset($f['status']);
            }
        }
        return $f;
    }

    /**
     * Doplní do riadku rezervácie dekódované prílohy, odpovede, meno zákazníka a popis stavu.
     *
     * @param array<string,mixed> $r Surový riadok z databázy.
     * @return array<string,mixed> Riadok s odvodenými poliami.
     */
    private function hydrate(array $r): array
    {
        $r['addons_list']   = json_decode($r['addons'] ?: '[]', true) ?: [];
        $r['answers_list']  = json_decode($r['answers'] ?: '[]', true) ?: [];
        $r['customer_name'] = trim($r['first_name'] . ' ' . $r['last_name']);
        $r['status_label']  = $this->statuses()[$r['status']] ?? $r['status'];
        return $r;
    }

    /**
     * Rezervácia podľa ID, alebo chyba, ak medzitým zmizla (nemalo by nastať).
     *
     * @return array<string,mixed>
     * @throws DomainError Ak rezervácia neexistuje.
     */
    private function mustGet(int $id): array
    {
        return $this->get($id) ?? throw new DomainError('rzv_404', __('Booking not found.', 'rezervacie'));
    }

    /**
     * Repozitár rezervácií.
     */
    private function repo(): BookingRepository
    {
        return $this->k->repo(BookingRepository::class);
    }
}
