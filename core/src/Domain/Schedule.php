<?php

/**
 * - Plán voľných termínov jednej služby pre jej pracovníkov a zdroje, pripravený metódou `Slots::make()`.
 * - `load()` prednačíta blokácie a rezervácie pre rozsah dátumov; `day()` a `check()` bez neho vidia prázdny stav.
 * - Pri rovnakom miestnom čase vrátenom dvakrát posunom hodín (letný/zimný čas) sa pracovník v `day()` neduplikuje.
 * - Blokácia má rezervu pred a po: vlastnú hodnotu bloku, inak nastavenie pre udalosť zo synchronizovaného kalendára.
 */

declare(strict_types=1);

namespace Prenota\Core\Domain;

use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\SlotRepository;
use Prenota\Core\Storage\Repository\Tables;

final class Schedule
{
    /**
     * Načítané blokácie času.
     *
     * @var array<int,array<string,mixed>>
     */
    private array $blocked = [];

    /**
     * Rezervácie podľa pracovníka.
     *
     * @var array<int,array<int,array<string,mixed>>>
     */
    private array $bookings = [];

    /**
     * Rezervácie podľa miestnosti/prístroja.
     *
     * @var array<int,array<int,array<string,mixed>>>
     */
    private array $resBookings = [];

    /**
     * @param array<string,mixed> $service Riadok služby z databázy.
     * @param array<int,array<string,mixed>> $workers Pracovníci služby podľa ID (riadok pracovníka + `_hours`),
     *     zoradení podľa priority.
     * @param int[] $resourceIds ID miestností a prístrojov služby.
     * @param array<int,int> $resources Počet dostupných kusov podľa ID miestnosti/prístroja.
     */
    public function __construct(
        private Kernel $k,
        private array $service,
        private int $duration,
        private int $bb,
        private int $ba,
        private int $capacity,
        private array $workers,
        private array $resourceIds,
        private array $resources,
        private bool $admin,
        private int $exclude
    ) {
    }

    /**
     * Celkové trvanie rezervácie (služba + doplnky) v minútach.
     */
    public function duration(): int
    {
        return $this->duration;
    }

    /**
     * ID pracovníkov, ktorí môžu službu vykonať (zoradení podľa priority).
     *
     * @return int[] Zoznam ID pracovníkov (0 = prenájom bez pracovníka).
     */
    public function workerIds(): array
    {
        return array_keys($this->workers);
    }

    /**
     * Prednačítanie blokácií a rezervácií pre rozsah dátumov (Y-m-d, vrátane).
     */
    public function load(string $from, string $to): void
    {
        $tz    = $this->k->clock()->timezone();
        $start = $from . ' 00:00:00';
        $end   = (new \DateTimeImmutable($to, $tz))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';

        $repo = $this->k->repo(SlotRepository::class);
        $fmt  = $this->k->get(Format::class);

        // O deň širší rozsah: rezerva bloku (najviac 12 h) zasiahne aj cez polnoc.
        $this->blocked = $repo->blockedBetween(
            (new \DateTimeImmutable($from, $tz))->modify('-1 day')->format('Y-m-d') . ' 00:00:00',
            (new \DateTimeImmutable($to, $tz))->modify('+2 days')->format('Y-m-d') . ' 00:00:00',
            $from
        );

        $this->bookings    = [];
        $this->resBookings = [];
        $wids               = $this->workerIds();
        $rows               = $repo->activeBookingsBetween($start, $end, $this->exclude);

        $resMap = $this->resourceIds
            ? $this->k->repo(Tables::class)->pivotMap('service_resource', 'service_id', 'resource_id')
            : [];
        foreach ($rows as $r) {
            $r['_s'] = $fmt->ts($r['start_at']);
            $r['_e'] = $fmt->ts($r['end_at']);
            if (in_array((int) $r['worker_id'], $wids, true)) {
                $this->bookings[(int) $r['worker_id']][] = $r;
            }
            foreach ($resMap[(int) $r['service_id']] ?? [] as $rid) {
                if (isset($this->resources[$rid])) {
                    $this->resBookings[$rid][] = $r;
                }
            }
        }
    }

    /**
     * Voľné časy v daný deň.
     *
     * @return array<string,int[]> 'H:i' => [worker_id, …] (zoradené podľa priority, bez duplicít pri posune času).
     */
    public function day(string $date): array
    {
        $tz   = $this->k->clock()->timezone();
        $d    = new \DateTimeImmutable($date . ' 00:00:00', $tz);
        $dow  = (int) $d->format('N');
        $step = max(5, (int) $this->k->config()->get('interval', 15));

        $now   = $this->k->clock()->now();
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($tz)->modify('midnight');
        $min   = $this->admin ? 0 : $now + (int) round((float) $this->k->config()->get('hours_before', 0) * 3600);
        $max   = $this->admin
            ? PHP_INT_MAX
            : $today->modify('+' . ((int) $this->k->config()->get('days_ahead', 30) + 1) . ' days')->getTimestamp();

        $dayBlocks = $this->blocksForDay($d);
        $out       = [];

        foreach ($this->workers as $wid => $w) {
            $hours = $w['_hours'][$dow] ?? $w['_hours'][(string) $dow] ?? null;
            if (!$hours || empty($hours['open'])) {
                continue;
            }
            foreach ($hours['intervals'] ?? [] as $iv) {
                $open  = self::timeOnDay($d, $iv[0] ?? '');
                $close = self::timeOnDay($d, $iv[1] ?? '');
                if (null === $open || null === $close || $close <= $open) {
                    continue;
                }
                for ($t = $open; $t + $this->duration * 60 <= $close; $t += $step * 60) {
                    if ($t < $min || $t >= $max) {
                        continue;
                    }
                    if ($this->isFree((int) $wid, $t, $dayBlocks)) {
                        $label = $this->k->localTime($t, 'H:i');
                        if (!in_array($wid, $out[$label] ?? [], true)) {
                            $out[$label][] = $wid;
                        }
                    }
                }
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * Admin: je konkrétny čas voľný pre pracovníka? (ignoruje pracovný čas, ak $ignoreHours).
     */
    public function check(int $workerId, string $startAt, bool $ignoreHours = false): bool
    {
        $tz = $this->k->clock()->timezone();
        $t  = $this->k->get(Format::class)->ts($startAt);
        $d  = new \DateTimeImmutable(substr($startAt, 0, 10) . ' 00:00:00', $tz);
        if (!array_key_exists($workerId, $this->workers)) {
            return false;
        }
        if (!$ignoreHours) {
            $times = $this->day($d->format('Y-m-d'));
            return in_array($workerId, $times[$this->k->localTime($t, 'H:i')] ?? [], true);
        }
        return $this->isFree($workerId, $t, $this->blocksForDay($d));
    }

    /**
     * Dátumy (Y-m-d) v rozsahu, v ktorých je aspoň jeden voľný čas.
     *
     * @return string[] Zoznam dní s voľným termínom.
     */
    public function days(string $from, string $to): array
    {
        $this->load($from, $to);
        $out = [];
        $tz  = $this->k->clock()->timezone();
        $d   = new \DateTimeImmutable($from, $tz);
        $end = new \DateTimeImmutable($to, $tz);
        while ($d <= $end) {
            if ($this->day($d->format('Y-m-d'))) {
                $out[] = $d->format('Y-m-d');
            }
            $d = $d->modify('+1 day');
        }
        return $out;
    }

    /**
     * Skontroluje blokácie, rezervácie pracovníka (so skupinovou kapacitou) a dostupnosť zdrojov pre termín.
     *
     * @param array<int,array<string,mixed>> $dayBlocks Blokácie platné pre daný deň.
     */
    private function isFree(int $wid, int $t, array $dayBlocks): bool
    {
        $s = $t;
        $e = $t + $this->duration * 60;

        foreach ($dayBlocks as $b) {
            if ($b['resource_id'] && !in_array((int) $b['resource_id'], $this->resourceIds, true)) {
                continue;
            }
            if ($b['worker_id'] && (int) $b['worker_id'] !== $wid) {
                continue;
            }
            if ($s < $b['_e'] && $e > $b['_s']) {
                return false;
            }
        }

        $group = 0;
        foreach (0 === $wid ? [] : ($this->bookings[$wid] ?? []) as $b) {
            $bs = $b['_s'] - (int) $b['buffer_before'] * 60;
            $be = $b['_e'] + (int) $b['buffer_after'] * 60;
            if (($s - $this->bb * 60) < $be && ($e + $this->ba * 60) > $bs) {
                if ($this->capacity > 1 && (int) $b['service_id'] === (int) $this->service['id'] && $b['_s'] === $t) {
                    ++$group;
                    continue;
                }
                return false;
            }
        }
        if ($group >= $this->capacity) {
            return false;
        }

        foreach ($this->resources as $rid => $qty) {
            $slots = [];
            foreach ($this->resBookings[$rid] ?? [] as $b) {
                // Príprava a upratanie blokujú aj miestnosť / predmet.
                $bs = $b['_s'] - (int) $b['buffer_before'] * 60;
                $be = $b['_e'] + (int) $b['buffer_after'] * 60;
                if (($s - $this->bb * 60) < $be && ($e + $this->ba * 60) > $bs) {
                    // Skupinová rezervácia v rovnakom čase zaberá jednu jednotku.
                    $slots[$b['service_id'] . '-' . $b['worker_id'] . '-' . $b['_s']] = 1;
                }
            }
            // Pripojiť sa k existujúcemu termínu môže len skupinová služba (kapacita > 1).
            $own        = $this->service['id'] . '-' . $wid . '-' . $t;
            $joinsGroup = $this->capacity > 1 && isset($slots[$own]);
            if (count($slots) >= $qty && !$joinsGroup) {
                return false;
            }
        }
        return true;
    }

    /**
     * Blokácie (vrátane týždenne opakovaných) platné pre daný deň s vypočítaným začiatkom a koncom.
     *
     * @return array<int,array<string,mixed>> Blokácie s kľúčmi `_s` a `_e` (timestampy).
     */
    private function blocksForDay(\DateTimeImmutable $d): array
    {
        $out      = [];
        $dayStart = $d->getTimestamp();
        $dayEnd   = $d->modify('+1 day')->getTimestamp();
        $fmt      = $this->k->get(Format::class);
        $cfg      = $this->k->config();
        $calPre   = self::minutes($cfg->get('calendar_buffer_before', 0));
        $calPost  = self::minutes($cfg->get('calendar_buffer_after', 0));
        foreach ($this->blocked as $b) {
            $bs = $fmt->ts($b['start_at']);
            $be = $fmt->ts($b['end_at']);
            if ($b['repeat_weekly']) {
                $first = new \DateTimeImmutable($b['start_at'], $d->getTimezone());
                if ($first->format('N') !== $d->format('N') || $first->getTimestamp() > $dayEnd) {
                    continue;
                }
                if ($b['repeat_until'] && $d->format('Y-m-d') > $b['repeat_until']) {
                    continue;
                }
                $len = $be - $bs;
                $bs  = self::timeOnDay($d, $first->format('H:i')) ?? $bs;
                $be  = $bs + $len;
            }
            $bs -= self::bufferOf($b, 'buffer_before', $calPre) * 60;
            $be += self::bufferOf($b, 'buffer_after', $calPost) * 60;
            if ($bs < $dayEnd && $be > $dayStart) {
                $b['_s'] = $bs;
                $b['_e'] = $be;
                $out[]   = $b;
            }
        }
        return $out;
    }

    /**
     * Rezerva bloku v minútach: vlastná hodnota bloku, inak nastavenie pre udalosť z kalendára, inak 0.
     *
     * @param array<string,mixed> $b Riadok blokácie.
     * @param int $calendar Rezerva z nastavení pre blok zo synchronizovaného kalendára.
     */
    private static function bufferOf(array $b, string $key, int $calendar): int
    {
        if (isset($b[$key]) && '' !== $b[$key]) {
            return self::minutes($b[$key]);
        }
        return empty($b['calendar_id']) ? 0 : $calendar;
    }

    /**
     * Počet minút rezervy obmedzený na 0 až 720 (12 hodín).
     */
    private static function minutes(mixed $v): int
    {
        return max(0, min(720, is_numeric($v) ? (int) $v : 0));
    }

    /**
     * Timestamp daného dňa a času 'H:i' (24:00 = polnoc nasledujúceho dňa).
     */
    private static function timeOnDay(\DateTimeImmutable $d, string $hm): ?int
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim($hm), $m)) {
            return null;
        }
        $h = (int) $m[1];
        if (24 === $h) {
            return $d->modify('+1 day')->getTimestamp();
        }
        return $d->setTime($h, (int) $m[2])->getTimestamp();
    }
}
