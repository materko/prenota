<?php

/**
 * - Administrácia rezervácií: kalendár, voľné časy, detail, vytvorenie, úprava, zákazníci, blokované časy.
 * - Pracovník vidí a mení len svoj kalendár a svoje blokované časy, správca všetko.
 * - Prístup k trase kontroluje Route::allows; tu zostávajú len vnútorné kontroly vlastníctva pracovníka.
 */

declare(strict_types=1);

namespace Prenota\Core\Api;

use Prenota\Core\DomainError;
use Prenota\Core\Domain\Addons;
use Prenota\Core\Domain\Booking;
use Prenota\Core\Domain\Format;
use Prenota\Core\Domain\Payments;
use Prenota\Core\Domain\Pricing;
use Prenota\Core\Domain\Slots;
use Prenota\Core\Domain\Tags;
use Prenota\Core\Domain\Vouchers;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\RestRepository;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Text\Sanitize;

use function Prenota\Core\__;

final class AdminApi
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Údaje pre kalendár administrácie (admin-ui): pracovníci, služby, doplnky, stavy, hodiny a meny.
     *
     * @return array<string,mixed>
     */
    public function bootstrap(Request $r): array
    {
        $t       = $this->k->repo(Tables::class);
        $workers = array_map(
            fn(array $w): array => [
                'id'     => (int) $w['id'],
                'name'   => $w['name'],
                'color'  => $w['color'] ?: '',
                'active' => (int) $w['active'],
            ],
            $t->all('workers')
        );
        $me      = $this->k->actor()->workerId();
        if ($me > 0) {
            $workers = array_values(array_filter($workers, fn(array $w): bool => $w['id'] === $me));
        }
        $addonMap = $this->k->get(Addons::class)->map();
        $services = array_map(
            fn(array $s): array => [
                'id'       => (int) $s['id'],
                'name'     => $s['name'],
                'duration' => (int) $s['duration'],
                'price'    => (float) $s['price'],
                'active'   => (int) $s['active'],
                'kind'     => $s['kind'],
                'workers'  => $t->pivot('service_worker', 'service_id', (int) $s['id'], 'worker_id'),
                'addons'   => $addonMap[(int) $s['id']] ?? [],
            ],
            $t->all('services')
        );
        $addons   = array_map(
            fn(array $a): array => [
                'id'       => (int) $a['id'],
                'name'     => $a['name'],
                'price'    => (float) $a['price'],
                'duration' => (int) $a['duration'],
            ],
            $t->all('addons')
        );
        $config   = $this->k->config();
        $methods  = $this->k->get(Payments::class)->methods();
        return [
            'me'       => max(0, $me),
            'workers'  => $workers,
            'services' => $services,
            'addons'   => $addons,
            'statuses' => $this->k->get(Booking::class)->statuses(),
            'hours'    => $config->get('hours'),
            'interval' => (int) $config->get('interval'),
            'currency' => $config->get('currency'),
            'methods'  => array_diff_key($methods, ['pending' => 1, 'stripe' => 1, 'voucher' => 1]),
        ];
    }

    /**
     * Rezervácie a blokované časy v rozsahu dátumov pre kalendár.
     *
     * @return array<string,mixed>
     * @throws DomainError Ak je rozsah dátumov neplatný.
     */
    public function calendar(Request $r): array
    {
        $from = (string) $r->param('from');
        $to   = (string) $r->param('to');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            throw new DomainError('rzv_input', __('Invalid range.', 'rezervacie'), 400);
        }
        $f = ['from' => $from, 'to' => $to];
        if (!$r->param('cancelled')) {
            $f['status'] = ['awaiting_payment', 'pending', 'confirmed', 'completed', 'no_show'];
        }
        $me = $this->k->actor()->workerId();
        if ($me > 0) {
            $f['worker_id'] = $me;
        } elseif ($r->param('worker')) {
            $f['worker_id'] = (int) $r->param('worker');
        }
        $tags     = $this->k->get(Tags::class)->map();
        $bookings = array_map(
            fn (array $b): array => [
                'id'         => (int) $b['id'],
                'start'      => $b['start_at'],
                'end'        => $b['end_at'],
                'status'     => $b['status'],
                'worker_id'  => (int) $b['worker_id'],
                'service_id' => (int) $b['service_id'],
                'title'      => $b['customer_name'],
                'tags'       => $tags[(int) $b['customer_id']] ?? [],
                'service'    => $b['service_name'],
                'phone'      => $b['phone'],
                'color'      => $b['service_color'] ?: ($b['worker_color'] ?: ''),
                'note'       => (string) $b['note'],
            ],
            $this->k->get(Booking::class)->query($f)
        );

        $tz      = $this->k->clock()->timezone();
        $end     = (new \DateTimeImmutable($to, $tz))->modify('+1 day')->format('Y-m-d');
        $blocked = [];
        foreach ($this->repo()->blockedInRange($end . ' 00:00:00', $from . ' 00:00:00') as $bl) {
            if ($me > 0 && $bl['worker_id'] && (int) $bl['worker_id'] !== $me) {
                continue; // Pracovník nevidí voľno kolegov.
            }
            if (!$bl['repeat_weekly']) {
                $blocked[] = [
                    'id'        => (int) $bl['id'],
                    'start'     => $bl['start_at'],
                    'end'       => $bl['end_at'],
                    'worker_id' => (int) $bl['worker_id'],
                    'note'      => (string) $bl['note'],
                    // Blok zo synchronizovaného kalendára sa v kalendári otvorí na úpravu (rezerva), nie zmaže.
                    'calendar'  => !empty($bl['calendar_id']),
                ];
                continue;
            }
            // Rozvinúť týždenné opakovanie.
            $first = new \DateTimeImmutable($bl['start_at'], $tz);
            $len   = $this->k->get(Format::class)->ts($bl['end_at']) - $first->getTimestamp();
            $d     = new \DateTimeImmutable($from, $tz);
            while ($d->format('Y-m-d') <= $to) {
                if (
                    $d->format('N') === $first->format('N')
                    && $d >= $first->setTime(0, 0)
                    && (!$bl['repeat_until'] || $d->format('Y-m-d') <= $bl['repeat_until'])
                ) {
                    $s         = $d->setTime((int) $first->format('H'), (int) $first->format('i'));
                    $blocked[] = [
                        'id'        => (int) $bl['id'],
                        'start'     => $s->format('Y-m-d H:i:s'),
                        'end'       => $this->k->localTime($s->getTimestamp() + $len),
                        'worker_id' => (int) $bl['worker_id'],
                        'note'      => (string) $bl['note'],
                        'repeat'    => true,
                    ];
                }
                $d = $d->modify('+1 day');
            }
        }
        return [
            'bookings' => $bookings,
            'blocked'  => $blocked,
        ];
    }

    /**
     * Voľné časy v zvolený deň (s možnosťou vylúčiť upravovanú rezerváciu).
     *
     * @return array<string,mixed>
     * @throws DomainError Ak pracovník nemá prístup k vylúčenej rezervácii alebo je vstup neplatný.
     */
    public function times(Request $r): array
    {
        $me     = $this->k->actor()->workerId();
        $worker = $me > 0 ? $me : (int) $r->param('worker');
        if ($me > 0 && $r->param('exclude') && !$this->ownBooking((int) $r->param('exclude'))) {
            throw $this->forbidden();
        }
        $schedule = $this->k->get(Slots::class)->make(
            (int) $r->param('service'),
            Input::ids($r->param('addons')),
            $worker,
            (int) $r->param('exclude'),
            true
        );
        $date = (string) $r->param('date');
        if (!$schedule || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new DomainError('rzv_input', __('Invalid request.', 'rezervacie'), 400);
        }
        $schedule->load($date, $date);
        return [
            'times'    => $schedule->day($date),
            'duration' => $schedule->duration(),
        ];
    }

    /**
     * Detail rezervácie vrátane platieb.
     *
     * @return array<string,mixed>
     * @throws DomainError Ak rezervácia neexistuje alebo k nej pracovník nemá prístup.
     */
    public function get(Request $r): array
    {
        $b = $this->k->get(Booking::class)->get((int) $r->param('id'));
        if (!$b) {
            throw new DomainError('rzv_404', __('Does not exist.', 'rezervacie'), 404);
        }
        if ($this->k->actor()->isWorker() && $this->k->actor()->workerId() !== (int) $b['worker_id']) {
            throw $this->forbidden();
        }
        $payments       = $this->k->get(Payments::class);
        $b['payments']  = array_map(
            fn (array $p): array => $p + [
                'method_label' => $payments->methods()[$p['method']] ?? $p['method'],
                'status_label' => $payments->statuses()[$p['status']] ?? $p['status'],
            ],
            $payments->forBooking((int) $b['id'])
        );
        $b['total']        = $this->k->get(Pricing::class)->total($b);
        $b['due']          = $this->k->get(Pricing::class)->due($b);
        $b['voucher_code'] = $b['voucher_id']
            ? ($this->k->get(Vouchers::class)->get((int) $b['voucher_id'])['code'] ?? '')
            : '';
        $b['tags'] = $this->k->get(Tags::class)->forCustomer((int) $b['customer_id']);
        return $b;
    }

    /**
     * Ručné vytvorenie rezervácie.
     *
     * @return array<string,mixed>
     * @throws DomainError Ak pracovníkovi služba nie je pridelená, alebo termín nie je voľný.
     */
    public function create(Request $r): array
    {
        $d  = $r->json() ?: [];
        $me = $this->k->actor()->workerId();
        if ($me > 0) {
            // Pracovník zapisuje len k sebe a len služby, ktoré robí.
            $d['worker_id'] = $me;
            $schedule       = $this->k->get(Slots::class)->make(
                (int) ($d['service_id'] ?? 0),
                array_map('intval', (array) ($d['addons'] ?? [])),
                $me,
                0,
                true
            );
            if (!$schedule || !in_array($me, $schedule->workerIds(), true)) {
                throw new DomainError('rzv_input', __('This service is not assigned to you.', 'rezervacie'), 400);
            }
        }
        try {
            return $this->k->get(Booking::class)->create($d, true);
        } catch (DomainError $e) {
            throw new DomainError($e->errorCode(), $e->getMessage(), 400);
        }
    }

    /**
     * Úprava rezervácie.
     *
     * @return array<string,mixed>
     * @throws DomainError Ak pracovník nemá prístup k rezervácii, alebo úprava nie je možná.
     */
    public function update(Request $r): array
    {
        $d  = $r->json() ?: [];
        $me = $this->k->actor()->workerId();
        $id = (int) $r->param('id');
        if ($me > 0) {
            if (!$this->ownBooking($id)) {
                throw $this->forbidden();
            }
            $d['worker_id'] = $me; // Presun ku kolegovi robí správca.
        }
        try {
            return $this->k->get(Booking::class)->update($id, $d);
        } catch (DomainError $e) {
            throw new DomainError($e->errorCode(), $e->getMessage(), 400);
        }
    }

    /**
     * Vyhľadávanie zákazníkov podľa mena, e-mailu alebo telefónu.
     *
     * @return array<int,array<string,mixed>>
     */
    public function customers(Request $r): array
    {
        $raw = trim((string) $r->param('q'));
        // Telefón hľadať bez medzier a aj v tvare +421… (0911 → +421911).
        $digits = (string) preg_replace('/[^\d+]/', '', $raw);
        $phone  = $digits ?: $raw;
        $alt    = $phone;
        if ('' !== $digits && '0' === $digits[0] && '0' !== ($digits[1] ?? '')) {
            $alt = '+421' . substr($digits, 1);
        }
        return $this->repo()->searchCustomers($raw, $phone, $alt);
    }

    /**
     * Vytvorenie blokovaného času.
     *
     * @return array<string,mixed>
     * @throws DomainError Ak je zadaný čas neplatný.
     */
    public function block(Request $r): array
    {
        $d = $r->json() ?: [];
        if ($this->k->actor()->isWorker()) {
            $d['worker_id'] = $this->k->actor()->workerId(); // Pracovník blokuje len svoj čas, nie celú prevádzku.
        }
        $s = (string) ($d['start'] ?? '');
        $e = (string) ($d['end'] ?? '');
        if (
            !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/', $s)
            || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/', $e)
            || $e <= $s
        ) {
            throw new DomainError('rzv_input', __('Invalid time.', 'rezervacie'), 400);
        }
        $id = $this->repo()->addBlocked(
            !empty($d['worker_id']) ? (int) $d['worker_id'] : null,
            substr($s, 0, 16) . ':00',
            substr($e, 0, 16) . ':00',
            Sanitize::text((string) ($d['note'] ?? ''))
        );
        return ['id' => $id];
    }

    /**
     * Zrušenie blokovaného času.
     *
     * @return array<string,mixed>
     * @throws DomainError Ak pracovník nemá prístup k blokovanému času.
     */
    public function unblock(Request $r): array
    {
        if ($this->k->actor()->isWorker()) {
            $owner = $this->repo()->blockedOwner((int) $r->param('id'));
            if ($this->k->actor()->workerId() !== $owner) {
                throw $this->forbidden();
            }
        }
        $this->repo()->removeBlocked((int) $r->param('id'));
        return ['ok' => true];
    }

    /**
     * Či rezervácia patrí prihlásenému pracovníkovi.
     */
    private function ownBooking(int $id): bool
    {
        $b = $this->k->get(Booking::class)->get($id);
        return null !== $b && $this->k->actor()->workerId() === (int) $b['worker_id'];
    }

    /**
     * Chyba pre zakázaný prístup (vlastníctvo rezervácie alebo blokovaného času).
     */
    private function forbidden(): DomainError
    {
        return new DomainError(
            'rzv_forbidden',
            __('You do not have permission for this action.', 'rezervacie'),
            403
        );
    }

    /**
     * Repozitár SQL pre administráciu (blokované časy, vyhľadávanie zákazníkov).
     */
    private function repo(): RestRepository
    {
        return $this->k->repo(RestRepository::class);
    }
}
