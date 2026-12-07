<?php

/**
 * - Verejné trasy REST: katalóg, voľné dni a časy, vytvorenie rezervácie, čakacia listina.
 * - Správa rezervácie zákazníkom podľa tokenu: zobrazenie a zrušenie.
 * - Platobný blok a dostupnosť kódov zisťuje cez PaymentApi, platby ostávajú v jednej triede.
 */

declare(strict_types=1);

namespace Prenota\Core\Api;

use Prenota\Core\Domain\Addons;
use Prenota\Core\Domain\Booking;
use Prenota\Core\Domain\Consents;
use Prenota\Core\Domain\Fields;
use Prenota\Core\Domain\Format;
use Prenota\Core\Domain\Loyalty;
use Prenota\Core\Domain\Payments;
use Prenota\Core\Domain\Pricing;
use Prenota\Core\Domain\Ratings;
use Prenota\Core\Domain\Slots;
use Prenota\Core\Domain\Stripe;
use Prenota\Core\Domain\Waitlist;
use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\Tables;

use function Prenota\Core\__;
use function Prenota\Core\_x;

final class PublicApi
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Verejný katalóg: kategórie, služby, pracovníci, doplnky a nastavenia formulára.
     *
     * @return array<string,mixed> Dáta katalógu.
     */
    public function catalog(Request $r): array
    {
        $t    = $this->k->repo(Tables::class);
        $cats = array_map(
            fn (array $c): array => [
                'id'          => (int) $c['id'],
                'parent_id'   => (int) $c['parent_id'],
                'name'        => $c['name'],
                'description' => (string) $c['description'],
            ],
            $t->all('categories', 'visible = 1')
        );

        $sw      = $t->pivotMap('service_worker', 'service_id', 'worker_id');
        $sa      = $this->k->get(Addons::class)->map();
        $workers = [];
        foreach ($t->all('workers', 'active = 1 AND visible = 1') as $w) {
            $workers[] = [
                'id'          => (int) $w['id'],
                'name'        => $w['name'],
                'description' => (string) $w['description'],
                'photo'       => (string) $w['photo'],
            ];
        }
        $visibleWorkers = array_column($workers, 'id');
        $activeWorkers  = array_map('intval', array_column($t->all('workers', 'active = 1'), 'id'));

        $services = [];
        foreach ($t->all('services', 'active = 1 AND visible = 1') as $s) {
            $wids   = array_values(array_intersect($sw[(int) $s['id']] ?? [], $visibleWorkers));
            $rental = 'rental' === ($s['kind'] ?? 'service');
            if ((int) $s['duration'] <= 0) {
                continue; // Bez trvania sa nedá rezervovať (pozri Rezervácie → Kontrola).
            }
            if ($rental && !$t->pivot('service_resource', 'service_id', (int) $s['id'], 'resource_id')) {
                continue; // Prenájom bez predmetu sa nedá rezervovať.
            }
            if (!$rental && !array_intersect($sw[(int) $s['id']] ?? [], $activeWorkers)) {
                continue; // Bez aktívneho pracovníka sa nedá rezervovať.
            }
            $services[] = [
                'id'          => (int) $s['id'],
                'category_id' => (int) $s['category_id'],
                'kind'        => $rental ? 'rental' : 'service',
                'name'        => $s['name'],
                'description' => (string) $s['description'],
                'duration'    => (int) $s['duration'],
                'price'       => (float) $s['price'],
                'price_from'  => (bool) $s['price_from'],
                'capacity'    => (int) $s['capacity'],
                'workers'     => $rental ? [] : $wids,
                'addons'      => $sa[(int) $s['id']] ?? [],
                'fields'      => $this->k->get(Fields::class)->forService((int) $s['id']),
            ];
        }
        $addons = array_map(
            fn (array $a): array => [
                'id'          => (int) $a['id'],
                'name'        => $a['name'],
                'description' => (string) $a['description'],
                'duration'    => (int) $a['duration'],
                'price'       => (float) $a['price'],
            ],
            $t->all('addons', 'active = 1')
        );

        // Dni v týždni, kedy pracuje aspoň jeden aktívny pracovník (pre čakaciu listinu).
        $openDays = [];
        $slots    = $this->k->get(Slots::class);
        foreach ($t->all('workers', 'active = 1') as $w) {
            foreach ($slots->workerHours($w) as $n => $d) {
                if (!empty($d['open'])) {
                    $openDays[(int) $n] = (int) $n;
                }
            }
        }

        $c = $this->k->config();
        return [
            'business'   => $c->get('business_name'),
            'categories' => $cats,
            'services'   => $services,
            'workers'    => $workers,
            'addons'     => $addons,
            'settings'   => [
                'currency'      => $c->get('currency'),
                'days_ahead'    => (int) $c->get('days_ahead'),
                'worker_choice' => (bool) $c->get('allow_worker_choice'),
                'waitlist'      => (bool) $c->get('waitlist'),
                'require_phone' => (bool) $c->get('require_phone'),
                'terms_url'     => $c->get('terms_url'),
                'privacy_url'   => $c->get('privacy_url'),
                'consents'      => $this->k->get(Consents::class)->publicConfig(),
                'show_prices'   => (bool) $c->get('show_prices'),
                'show_duration' => (bool) $c->get('show_duration'),
                'layout'        => (string) $c->get('look_layout'),
                'steps'         => (bool) $c->get('look_steps'),
                'cancel_policy' => $c->get('cancel_policy'),
                'open_days'     => array_values($openDays),
                'codes'         => $this->k->get(PaymentApi::class)->codesEnabled(),
                'loyalty'       => $this->k->get(Loyalty::class)->enabled(),
                'qr'            => (bool) ($c->get('qr_enabled') && $c->get('iban')),
                'online'        => (bool) ($c->get('online_enabled') && $this->k->get(Stripe::class)->configured()),
            ],
            'extra'      => $this->k->events()->filter('rezervacie_catalog_extra', new \stdClass()),
        ];
    }

    /**
     * Voľné dni v mesiaci pre vybranú službu.
     *
     * @return array<string,mixed>
     * @throws DomainError Ak služba nie je dostupná.
     */
    public function days(Request $r): array
    {
        $slots = $this->k->get(Slots::class)->make(
            (int) $r->param('service'),
            Input::ids($r->param('addons')),
            (int) $r->param('worker')
        );
        if (!$slots) {
            throw new DomainError('rzv_input', __('Service is not available.', 'rezervacie'), 400);
        }
        $tz          = $this->k->clock()->timezone();
        $month       = preg_match('/^\d{4}-\d{2}$/', (string) $r->param('month'))
            ? (string) $r->param('month')
            : $this->k->localNow('Y-m');
        $first       = new \DateTimeImmutable($month . '-01', $tz);
        $today       = new \DateTimeImmutable($this->k->localNow('Y-m-d'), $tz);
        $lastAllowed = $today->modify('+' . (int) $this->k->config()->get('days_ahead', 30) . ' days');
        $from        = max($first, $today);
        $to          = min($first->modify('last day of this month'), $lastAllowed);
        if ($from > $to) {
            return ['days' => []];
        }
        return [
            'days' => $slots->days($from->format('Y-m-d'), $to->format('Y-m-d')),
            'max'  => $lastAllowed->format('Y-m-d'),
        ];
    }

    /**
     * Voľné časy v zvolený deň pre vybranú službu.
     *
     * @return array<string,mixed>
     * @throws DomainError Ak sú vstupné údaje neplatné.
     */
    public function times(Request $r): array
    {
        $slots = $this->k->get(Slots::class)->make(
            (int) $r->param('service'),
            Input::ids($r->param('addons')),
            (int) $r->param('worker')
        );
        $date = (string) $r->param('date');
        if (!$slots || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new DomainError('rzv_input', __('Invalid request.', 'rezervacie'), 400);
        }
        $slots->load($date, $date);
        return ['times' => array_keys($slots->day($date))];
    }

    /**
     * Vytvorí rezerváciu zo zákazníckeho formulára (s ochranou proti spamu a obmedzením počtu pokusov).
     *
     * @return array<string,mixed>
     * @throws DomainError Pri spame, chybnom vstupe alebo zlyhaní uloženia / platby.
     */
    public function book(Request $r): array
    {
        $d = $r->input();
        if (!empty($d['website'])) { // Honeypot.
            throw new DomainError('rzv_spam', __('Error.', 'rezervacie'), 400);
        }
        $this->k->get(Throttle::class)->hit($r, 'book', 10);
        if (empty($d['terms'])) {
            throw new DomainError('rzv_input', __('You must accept the terms.', 'rezervacie'), 400);
        }
        try {
            $b = $this->k->get(Booking::class)->create($d, false);
        } catch (DomainError $e) {
            throw new DomainError($e->errorCode(), $e->getMessage(), 400);
        }
        $payment = $this->k->get(PaymentApi::class)->paymentBlock($b);
        if ('awaiting_payment' === $b['status'] && !empty($payment['online_url'])) {
            $p = $this->k->get(Payments::class)->get((int) $payment['payment_id']) ?? [];
            try {
                $url = $this->k->get(Stripe::class)->checkout($p);
            } catch (DomainError $e) {
                // Platobná brána zlyhala – termín uvoľniť, nech ho neblokujeme.
                $this->k->get(Booking::class)->setStatus((int) $b['id'], 'cancelled', false);
                throw new DomainError($e->errorCode(), $e->getMessage(), 502);
            }
            $payment['redirect'] = $url;
        }
        return [
            'ok'      => true,
            'status'  => $b['status'],
            'token'   => $b['token'],
            'payment' => $payment,
            'summary' => $this->publicBooking($b),
            'extra'   => $this->k->events()->filter('rezervacie_booking_response_extra', new \stdClass(), $b),
        ];
    }

    /**
     * Pridá zákazníka na čakaciu listinu.
     *
     * @return array<string,mixed>
     * @throws DomainError Pri spame alebo chybnom vstupe.
     */
    public function waitlist(Request $r): array
    {
        $d = $r->input();
        if (!empty($d['website'])) { // Honeypot.
            throw new DomainError('rzv_spam', __('Error.', 'rezervacie'), 400);
        }
        $this->k->get(Throttle::class)->hit($r, 'wait', 10);
        try {
            $this->k->get(Waitlist::class)->add($d);
        } catch (DomainError $e) {
            throw new DomainError($e->errorCode(), $e->getMessage(), 400);
        }
        return ['ok' => true];
    }

    /**
     * Zobrazí rezerváciu zákazníkovi podľa tokenu.
     *
     * @return array<string,mixed>
     * @throws DomainError Ak rezervácia neexistuje.
     */
    public function manageGet(Request $r): array
    {
        $booking = $this->k->get(Booking::class);
        $b       = $booking->byToken((string) $r->param('token'));
        if (!$b) {
            throw new DomainError('rzv_404', __('Booking does not exist.', 'rezervacie'), 404);
        }
        $canCancel = true;
        $reason    = '';
        try {
            $booking->canCustomerCancel($b);
        } catch (DomainError $e) {
            $canCancel = false;
            $reason    = $e->getMessage();
        }
        $format  = $this->k->get(Format::class);
        $ratings = $this->k->get(Ratings::class);
        $loyalty = $this->k->get(Loyalty::class);
        return [
            'booking'    => $this->publicBooking($b),
            'can_cancel' => $canCancel,
            'payment'    => $this->k->get(PaymentApi::class)->paymentBlock($b),
            'loyalty'    => $loyalty->describe($loyalty->forCustomer((int) $b['customer_id'])),
            'rate_url'   => $this->k->config()->get('ratings_enabled')
                && in_array($b['status'], ['completed', 'confirmed'], true)
                && $format->ts($b['start_at']) < $this->k->clock()->now()
                && !$ratings->forBooking((int) $b['id'])
                    ? $ratings->url($b)
                    : '',
            'reason'     => $reason,
            'extra'      => $this->k->events()->filter('rezervacie_manage_extra', new \stdClass(), $b),
        ];
    }

    /**
     * Zruší rezerváciu zákazníkom podľa tokenu.
     *
     * @return array<string,mixed>
     * @throws DomainError Ak rezervácia neexistuje alebo zrušenie už nie je možné.
     */
    public function manageCancel(Request $r): array
    {
        try {
            $b = $this->k->get(Booking::class)->cancelByCustomer((string) $r->param('token'));
        } catch (DomainError $e) {
            throw new DomainError($e->errorCode(), $e->getMessage(), 400);
        }
        return [
            'ok'      => true,
            'booking' => $this->publicBooking($b),
        ];
    }

    /**
     * Zostaví verejné údaje rezervácie pre zákazníka.
     *
     * @param array<string,mixed> $b Riadok rezervácie.
     * @return array<string,mixed> Údaje na zobrazenie.
     */
    public function publicBooking(array $b): array
    {
        $format  = $this->k->get(Format::class);
        $pricing = $this->k->get(Pricing::class);
        $ts      = $format->ts($b['start_at']);
        return [
            'service'      => $b['service_name'],
            'worker'       => $b['worker_name'],
            'date'         => $format->date(_x('l, n/j/Y', 'date format', 'rezervacie'), $ts),
            'time'         => $format->date('H:i', $ts),
            'end'          => $format->date('H:i', $format->ts($b['end_at'])),
            'price'        => $format->money($pricing->total($b)),
            'paid'         => (float) $b['paid'] > 0 ? $format->money($b['paid']) : '',
            'due'          => $pricing->due($b) > 0 && (float) $b['paid'] > 0 ? $format->money($pricing->due($b)) : '',
            'discounts'    => array_values(
                array_filter(
                    [
                        (float) $b['discount'] > 0 ? sprintf(
                            /* translators: %1$s: coupon code and/or loyalty level, %2$s: discount amount. */
                            __('Discount %1$s: -%2$s', 'rezervacie'),
                            trim(
                                $b['coupon_code'] . ' ' . (
                                    $b['loyalty_level']
                                        ? sprintf(__('loyalty %s', 'rezervacie'), $b['loyalty_level'])
                                        : ''
                                )
                            ),
                            $format->money($b['discount'])
                        ) : '',
                        (float) $b['voucher_amount'] > 0 ? sprintf(
                            /* translators: %s: voucher amount. */
                            __('Voucher: -%s', 'rezervacie'),
                            $format->money($b['voucher_amount'])
                        ) : '',
                    ]
                )
            ),
            'addons'       => array_column($b['addons_list'], 'name'),
            'status'       => $b['status'],
            'status_label' => $b['status_label'],
            'customer'     => $b['customer_name'],
        ];
    }
}
