<?php

/**
 * - Čakacia listina (náhradníci): zákazník sa prihlási na deň, pri uvoľnení termínu dostane e-mail.
 * - Pridanie na listinu upozorní administrátora, uvoľnený termín upozorní vyhovujúcich čakateľov.
 */

declare(strict_types=1);

namespace Prenota\Core\Domain;

use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Storage\Repository\WaitlistRepository;

use function Prenota\Core\__;

final class Waitlist
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Pridá zákazníka na čakaciu listinu a upozorní administrátora.
     *
     * @param array<string,mixed> $d Údaje: service_id, date, time_from, time_to, worker_id a údaje zákazníka.
     * @return int ID záznamu.
     * @throws DomainError Ak je čakacia listina vypnutá alebo sú údaje neplatné.
     */
    public function add(array $d): int
    {
        if (!$this->k->config()->get('waitlist')) {
            throw new DomainError('rzv_off', __('The waitlist is not enabled.', 'rezervacie'));
        }
        $serviceId = (int) ($d['service_id'] ?? 0);
        $date      = (string) ($d['date'] ?? '');
        $svc       = $this->k->repo(Tables::class)->row('services', $serviceId);
        $today     = $this->k->get(Format::class)->date('Y-m-d', $this->k->clock()->now());
        if (!$svc || !$svc['active'] || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < $today) {
            throw new DomainError('rzv_input', __('Invalid service or date.', 'rezervacie'));
        }
        $c   = $this->k->get(Customers::class)->validate($d, false);
        $cid = $this->k->get(Customers::class)->upsert($c);
        $tf  = preg_match('/^\d{2}:\d{2}$/', $d['time_from'] ?? '') ? $d['time_from'] . ':00' : null;
        $tt  = preg_match('/^\d{2}:\d{2}$/', $d['time_to'] ?? '') ? $d['time_to'] . ':00' : null;
        $id  = $this->repo()->insert([
            'customer_id' => $cid,
            'service_id'  => $serviceId,
            'worker_id'   => !empty($d['worker_id']) ? (int) $d['worker_id'] : null,
            'date'        => $date,
            'time_from'   => $tf,
            'time_to'     => $tt,
            'status'      => 'waiting',
            'created_at'  => $this->k->localNow(),
        ]);
        /* translators: %1$s: service name, %2$s: date. */
        $this->k->get(Mailer::class)->adminText(
            sprintf(__('New waitlist entry - %1$s %2$s', 'rezervacie'), $svc['name'], $date),
            trim($c['first_name'] . ' ' . $c['last_name']) . "\n" . $c['email'] . ' ' . $c['phone']
        );
        return $id;
    }

    /**
     * Volá sa po zrušení / presune rezervácie: upozorní čakateľov, ak sa im uvoľnil vyhovujúci čas.
     *
     * @param array<string,mixed> $oldBooking Pôvodná rezervácia, ktorej termín sa uvoľnil.
     */
    public function onSlotFreed(array $oldBooking): void
    {
        if (!$this->k->config()->get('waitlist') || !$this->k->config()->get('waitlist_auto')) {
            return;
        }
        $date  = substr($oldBooking['start_at'], 0, 10);
        $today = $this->k->get(Format::class)->date('Y-m-d', $this->k->clock()->now());
        if ($date < $today) {
            return;
        }
        $rows = $this->repo()->waitingOn($date);
        $t    = $this->k->repo(Tables::class);
        foreach ($rows as $w) {
            $schedule = $this->k->get(Slots::class)->make((int) $w['service_id'], [], (int) $w['worker_id']);
            if (!$schedule) {
                continue;
            }
            $schedule->load($date, $date);
            $times = array_keys($schedule->day($date));
            if ($w['time_from'] || $w['time_to']) {
                $from  = substr($w['time_from'] ?: '00:00', 0, 5);
                $to    = substr($w['time_to'] ?: '23:59', 0, 5);
                $times = array_filter($times, fn ($t) => $t >= $from && $t <= $to);
            }
            if (!$times) {
                continue;
            }
            $c   = $t->row('customers', (int) $w['customer_id']);
            $svc = $t->row('services', (int) $w['service_id']);
            if ($c && $svc) {
                $this->k->get(Mailer::class)->waitlist($c, $svc, $date, array_values($times));
                $this->repo()->markNotified((int) $w['id'], $this->k->localNow());
            }
        }
    }

    /**
     * Označí čakajúce záznamy s minulým dátumom ako vypršané.
     */
    public function cleanup(): void
    {
        $this->repo()->expireBefore($this->k->get(Format::class)->date('Y-m-d', $this->k->clock()->now()));
    }

    /**
     * Repozitár čakacej listiny.
     */
    private function repo(): WaitlistRepository
    {
        return $this->k->repo(WaitlistRepository::class);
    }
}
