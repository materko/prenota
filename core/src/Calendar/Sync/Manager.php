<?php

/**
 * - Obojsmerná synchronizácia rezervácií s externými kalendármi.
 * - Smer von: zmena rezervácie označí jej udalosti ako neaktuálne (dirty) a cron ich zapíše.
 * - Smer dnu: cudzie udalosti sa stávajú blokovaným časom; presun alebo zmazanie udalosti rezervácie
 *   v kalendári sa (ak je to povolené) prenesie späť na rezerváciu.
 */

declare(strict_types=1);

namespace Prenota\Core\Calendar\Sync;

use Prenota\Core\Api\Response;
use Prenota\Core\Calendar\Ical;
use Prenota\Core\Domain\Booking;
use Prenota\Core\Domain\Format;
use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Security\Token;
use Prenota\Core\Storage\Repository\CalendarRepository;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Text\Sanitize;
use Prenota\Core\Text\Url;

use function Prenota\Core\__;

final class Manager
{
    public const OPTION = 'rzv_sync';

    /**
     * Koľkokrát sa skúša zapísať jedna udalosť, kým sa vzdá do ďalšej zmeny rezervácie.
     */
    public const MAX_ATTEMPTS = 8;

    /**
     * Stavy rezervácie, ktoré majú mať udalosť v kalendári.
     *
     * @var list<string>
     */
    public const PUSH_STATUSES = ['pending', 'confirmed', 'completed'];

    /**
     * Pripojenie, z ktorého sa práve preberá zmena (jeho udalosť netreba zapisovať späť).
     */
    private ?int $source = null;

    public function __construct(private Kernel $k)
    {
    }

    /**
     * Typy pripojení.
     *
     * @return array<string,string> Kľúč poskytovateľa => názov.
     */
    public function providers(): array
    {
        return [
            'google' => __('Google Calendar (Gmail)', 'rezervacie'),
            'caldav' => __('CalDAV (Nextcloud, iCloud, Fastmail, SOGo…)', 'rezervacie'),
            'ics'    => __('ICS subscription feed (read-only)', 'rezervacie'),
        ];
    }

    /**
     * Globálne nastavenia synchronizácie (prihlasovacie údaje aplikácie Google, tajomstvo odberov).
     *
     * @return array{google_client_id:string,google_client_secret:string,feed_secret:string} Nastavenia.
     */
    public function options(): array
    {
        $opt = (array) $this->k->options()->get(self::OPTION, []);
        $out = [
            'google_client_id'     => (string) ($opt['google_client_id'] ?? ''),
            'google_client_secret' => (string) ($opt['google_client_secret'] ?? ''),
            'feed_secret'          => (string) ($opt['feed_secret'] ?? ''),
        ];
        if ('' === $out['feed_secret']) {
            $out['feed_secret'] = Token::random(40);
            $this->k->options()->set(self::OPTION, $out);
        }
        return $out;
    }

    /**
     * Uloží globálne nastavenia synchronizácie.
     *
     * @param array<string,string> $changes Meniace sa kľúče.
     */
    public function saveOptions(array $changes): void
    {
        $this->k->options()->set(self::OPTION, array_merge($this->options(), $changes));
    }

    /**
     * Zoznam pripojení.
     *
     * @param bool $activeOnly Len zapnuté pripojenia.
     * @return array<int,array<string,mixed>> Pripojenia s dekódovaným config.
     */
    public function calendars(bool $activeOnly = false): array
    {
        $rows = $this->k->repo(Tables::class)->all('calendars', $activeOnly ? 'active = 1' : '1=1', 'id ASC');
        return array_map(fn (array $r): array => $this->hydrate($r), $rows);
    }

    /**
     * Jedno pripojenie.
     *
     * @return array<string,mixed>|null Pripojenie alebo null.
     */
    public function get(int $id): ?array
    {
        $row = $this->k->repo(Tables::class)->row('calendars', $id);
        return $row ? $this->hydrate($row) : null;
    }

    /**
     * Vytvorí alebo upraví pripojenie.
     *
     * @param int                 $id   ID pripojenia, 0 pre nové.
     * @param array<string,mixed> $data Stĺpce; config ako pole.
     * @return int ID pripojenia.
     */
    public function save(int $id, array $data): int
    {
        $row = [];
        foreach (['name', 'provider'] as $key) {
            if (isset($data[$key])) {
                $row[$key] = Sanitize::text((string) $data[$key]);
            }
        }
        foreach (['do_push', 'do_pull', 'pull_changes', 'details', 'active'] as $key) {
            if (isset($data[$key])) {
                $row[$key] = $data[$key] ? 1 : 0;
            }
        }
        if (array_key_exists('worker_id', $data)) {
            $row['worker_id'] = (int) $data['worker_id'] > 0 ? (int) $data['worker_id'] : null;
        }
        if (isset($data['config'])) {
            $row['config'] = json_encode((array) $data['config']);
        }
        if ($id) {
            $this->repo()->updateCalendar($id, $row);
            return $id;
        }
        return $this->repo()->insertCalendar($row);
    }

    /**
     * Uloží len nastavenia pripojenia (napr. obnovený token).
     *
     * @param array<string,mixed> $config Nastavenia.
     */
    public function saveConfig(int $id, array $config): void
    {
        $this->repo()->updateCalendar($id, ['config' => json_encode($config)]);
    }

    /**
     * Zmaže pripojenie, jeho prevzaté blokované časy a väzby na udalosti.
     *
     * Udalosti už zapísané v externom kalendári tam zostávajú.
     */
    public function remove(int $id): void
    {
        $this->repo()->deleteBlockedByCalendar($id);
        $this->repo()->deleteEventsByCalendar($id);
        $this->repo()->deleteCalendar($id);
    }

    /**
     * Poskytovateľ pre pripojenie.
     *
     * @param array<string,mixed> $calendar Pripojenie.
     * @throws \RuntimeException Pri neznámom type pripojenia.
     */
    public function provider(array $calendar): Provider
    {
        return match ($calendar['provider'] ?? '') {
            'google' => new Google($this->k, $calendar),
            'caldav' => new Caldav($this->k, $calendar),
            'ics'    => new IcsUrl($this->k, $calendar),
            default  => throw new \RuntimeException(__('Unknown calendar type.', 'rezervacie')),
        };
    }

    /**
     * Reakcia na vytvorenie alebo zmenu rezervácie.
     *
     * @param mixed $booking Riadok rezervácie z udalosti.
     */
    public function onBooking(mixed $booking): void
    {
        if (is_array($booking) && !empty($booking['id'])) {
            $this->queue((int) $booking['id']);
        }
    }

    /**
     * Zaradí udalosti rezervácie na zápis do všetkých príslušných kalendárov.
     */
    public function queue(int $bookingId): void
    {
        $b = $this->k->get(Booking::class)->get($bookingId);
        if (!$b) {
            return;
        }
        foreach ($this->calendars(true) as $cal) {
            if ($this->wanted($b, $cal) && $this->source !== (int) $cal['id']) {
                $this->repo()->queueEvent((int) $cal['id'], $bookingId);
            }
        }
        $this->repo()->markOtherEventsDirty($bookingId, (int) $this->source);
        if ($this->repo()->hasDirtyEvents()) {
            $this->k->scheduler()->once('rezervacie_sync_push');
        }
    }

    /**
     * Obsluha jednorazovej naplánovanej udalosti po zmene rezervácie.
     */
    public function onPush(): void
    {
        $this->push();
    }

    /**
     * Zapíše čakajúce udalosti do kalendárov.
     *
     * @return int Počet úspešne spracovaných udalostí.
     */
    public function push(): int
    {
        $rows     = $this->repo()->dirtyEvents(self::MAX_ATTEMPTS, 50);
        $done     = 0;
        $deadline = $this->k->clock()->now() + 25;
        $cals     = [];
        foreach ($rows as $row) {
            if ($this->k->clock()->now() > $deadline) {
                break;
            }
            $cid = (int) $row['calendar_id'];
            if (!array_key_exists($cid, $cals)) {
                $cals[$cid] = $this->get($cid);
            }
            $cal = $cals[$cid];
            if (!$cal) {
                $this->repo()->deleteEvent((int) $row['id']);
                continue;
            }
            $b = $this->k->get(Booking::class)->get((int) $row['booking_id']);
            try {
                $provider = $this->provider($cal);
                if ($b && $this->wanted($b, $cal)) {
                    $remote = $provider->upsert($this->event($b, $cal), (string) $row['remote_id']);
                    $this->repo()->updateEvent(
                        (int) $row['id'],
                        [
                            'remote_id' => $remote,
                            'start_at'  => $b['start_at'],
                            'end_at'    => $b['end_at'],
                            'dirty'     => 0,
                            'attempts'  => 0,
                        ]
                    );
                } else {
                    if ('' !== (string) $row['remote_id'] && $provider->canPush()) {
                        $provider->delete((string) $row['remote_id']);
                    }
                    $this->repo()->deleteEvent((int) $row['id']);
                }
                ++$done;
            } catch (\RuntimeException $e) {
                $this->repo()->updateEvent((int) $row['id'], ['attempts' => (int) $row['attempts'] + 1]);
                $this->status($cid, $e->getMessage(), false);
            }
        }
        return $done;
    }

    /**
     * Prevezme zmeny z jedného kalendára.
     *
     * @param array<string,mixed> $cal Pripojenie.
     * @return array{blocks:int,moved:int,cancelled:int} Počty prevzatých zmien.
     * @throws \RuntimeException Pri chybe komunikácie alebo podozrivo veľkom počte zmazaní.
     */
    public function pull(array $cal): array
    {
        $cid      = (int) $cal['id'];
        $provider = $this->provider($cal);
        $fmt      = $this->k->get(Format::class);
        $from     = $fmt->ts($this->k->localNow('Y-m-d') . ' 00:00:00');
        $to       = $from + max(60, (int) $this->k->config()->get('days_ahead', 30) + 7) * 86400;
        $events   = $provider->listEvents($from, $to);
        $stats    = [
            'blocks'    => 0,
            'moved'     => 0,
            'cancelled' => 0,
        ];

        $byRemote  = [];
        $byBooking = [];
        foreach ($this->repo()->eventsByCalendar($cid) as $m) {
            $byBooking[(int) $m['booking_id']] = $m;
            if ('' !== (string) $m['remote_id']) {
                $byRemote[$m['remote_id']] = $m;
            }
        }
        $blocks = [];
        foreach ($this->repo()->blockedByCalendar($cid) as $r) {
            $blocks[$r['remote_id']] = $r;
        }

        $seenMaps   = [];
        $seenBlocks = [];
        $deleted    = [];
        foreach ($events as $e) {
            $map = $byRemote[$e['id']] ?? null;
            if (!$map && $e['booking_id'] > 0 && $this->isOwn($e)) {
                $map = $byBooking[$e['booking_id']] ?? null;
                if (!$map) {
                    continue; // Naša udalosť bez väzby (napr. vlastný odber .ics) – nikdy z nej nerobíme blok.
                }
            }
            if ($map) {
                $seenMaps[(int) $map['id']] = true;
                if ($e['cancelled']) {
                    $deleted[] = $map;
                } elseif (
                    !$map['dirty'] && !$e['all_day'] && null !== $map['start_at']
                    && ($fmt->ts($map['start_at']) !== $e['start'] || $fmt->ts($map['end_at']) !== $e['end'])
                ) {
                    $stats['moved'] += $this->remoteMoved($cal, $map, $e) ? 1 : 0;
                }
                continue;
            }
            if (!$cal['do_pull'] || $e['cancelled'] || !$e['busy'] || $e['end'] <= $e['start']) {
                continue;
            }
            $key                = md5($e['id'] . '#' . $e['occ']);
            $seenBlocks[$key]   = true;
            $block              = [
                'worker_id'     => $cal['worker_id'] ? (int) $cal['worker_id'] : null,
                'start_at'      => $this->k->localTime($e['start']),
                'end_at'        => $this->k->localTime($e['end']),
                'repeat_weekly' => 0,
                'note'          => mb_substr(
                    $cal['name'] . ': ' . ('' !== $e['summary'] ? $e['summary'] : __('Busy', 'rezervacie')),
                    0,
                    250
                ),
                'calendar_id'   => $cid,
                'remote_id'     => $key,
            ];
            $old                = $blocks[$key] ?? null;
            if (!$old) {
                $this->repo()->insertBlocked($block);
                ++$stats['blocks'];
            } elseif (
                $old['start_at'] !== $block['start_at'] || $old['end_at'] !== $block['end_at']
                || $old['note'] !== $block['note'] || (int) $old['worker_id'] !== (int) $block['worker_id']
            ) {
                $this->repo()->updateBlocked((int) $old['id'], $block);
                ++$stats['blocks'];
            }
        }
        foreach ($blocks as $key => $old) {
            if (!isset($seenBlocks[$key])) {
                $this->repo()->deleteBlocked((int) $old['id']);
                ++$stats['blocks'];
            }
        }

        // Udalosti rezervácií, ktoré v okne chýbajú – zmazanie musí kalendár výslovne potvrdiť.
        $inWindow = 0;
        foreach ($byRemote as $m) {
            if (null === $m['start_at'] || $fmt->ts($m['start_at']) < $from || $fmt->ts($m['start_at']) >= $to) {
                continue;
            }
            ++$inWindow;
            $missing = !isset($seenMaps[(int) $m['id']]) && !$m['dirty'] && $provider->canPush();
            if ($missing && !$provider->exists($m['remote_id'])) {
                $deleted[] = $m;
            }
        }
        if (count($deleted) > 5 && count($deleted) * 2 > $inWindow) {
            throw new \RuntimeException(
                sprintf(
                    /* translators: %1$d: number of missing booking events, %2$d: number of booking events checked. */
                    __(
                        'Suspiciously many booking events are missing from the calendar (%1$d of %2$d)'
                        . ' – changes were not pulled. Check the calendar.',
                        'rezervacie'
                    ),
                    count($deleted),
                    $inWindow
                )
            );
        }
        foreach ($deleted as $m) {
            $stats['cancelled'] += $this->remoteDeleted($cal, $m) ? 1 : 0;
        }
        return $stats;
    }

    /**
     * Pravidelná synchronizácia: zápis čakajúcich udalostí a prevzatie zmien zo všetkých kalendárov.
     */
    public function run(): void
    {
        $cache = $this->k->cache();
        if ($cache->get('rzv_sync_lock')) {
            return;
        }
        $cache->set('rzv_sync_lock', 1, 5 * 60);
        try {
            $this->push();
            foreach ($this->calendars(true) as $cal) {
                $this->sync($cal);
            }
            $this->push();
        } finally {
            $cache->delete('rzv_sync_lock');
        }
    }

    /**
     * Prevezme zmeny z jedného kalendára a zapíše výsledok do jeho stavu.
     *
     * @param array<string,mixed> $cal Pripojenie.
     * @return string Správa o výsledku pre správcu.
     */
    public function sync(array $cal): string
    {
        if (!$cal['do_pull'] && !($cal['do_push'] && $cal['pull_changes'])) {
            $this->status((int) $cal['id'], '', true);
            return __('This calendar is write-only – nothing to pull.', 'rezervacie');
        }
        try {
            $s = $this->pull($cal);
            $this->status((int) $cal['id'], '', true);
            return sprintf(
                /* translators: %1$d: blocked times, %2$d: moved bookings, %3$d: cancelled bookings. */
                __('Done: %1$d blocked times, %2$d moved bookings, %3$d cancelled bookings.', 'rezervacie'),
                $s['blocks'],
                $s['moved'],
                $s['cancelled']
            );
        } catch (\RuntimeException $e) {
            $this->status((int) $cal['id'], $e->getMessage(), false);
            /* translators: %s: error message. */
            return sprintf(__('Error: %s', 'rezervacie'), $e->getMessage());
        }
    }

    /**
     * Tajná adresa odberu .ics pre pracovníka alebo celú prevádzku.
     *
     * @param int $workerId ID pracovníka, 0 = všetky rezervácie.
     * @return string URL odberu.
     */
    public function feedUrl(int $workerId): string
    {
        $value = $workerId . '-' . $this->feedToken($workerId);
        return Url::withQuery($this->k->urls()->home('/'), ['rzv_ical' => $value]);
    }

    /**
     * Token odberu odvodený z tajomstva.
     *
     * @param int $workerId ID pracovníka, 0 = všetky rezervácie.
     * @return string 32 hexadecimálnych znakov.
     */
    public function feedToken(int $workerId): string
    {
        return substr(hash_hmac('sha256', 'feed:' . $workerId, $this->options()['feed_secret']), 0, 32);
    }

    /**
     * Zostaví obsah odberu .ics pre pracovníka alebo celú prevádzku, ak je token platný.
     *
     * @param int    $workerId ID pracovníka, 0 = všetky rezervácie.
     * @param string $token    Token z adresy odberu.
     * @return string|null Text iCalendar, alebo null pri neplatnom tokene.
     */
    public function feed(int $workerId, string $token): ?string
    {
        if (!hash_equals($this->feedToken($workerId), $token)) {
            return null;
        }
        $tz     = $this->k->clock()->timezone();
        $today  = new \DateTimeImmutable($this->k->localNow('Y-m-d'), $tz);
        $filter = [
            'from'   => $today->modify('-30 days')->format('Y-m-d'),
            'to'     => $today->modify('+365 days')->format('Y-m-d'),
            'status' => self::PUSH_STATUSES,
        ];
        $name = (string) $this->k->config()->get('business_name');
        if ($workerId) {
            $filter['worker_id'] = $workerId;
            $worker               = $this->k->repo(Tables::class)->row('workers', $workerId);
            $name                .= $worker ? ' – ' . $worker['name'] : '';
        }
        $events = [];
        foreach ($this->k->get(Booking::class)->query($filter) as $b) {
            $events[] = $this->event($b);
        }
        /* translators: %s: business (and, if set, staff member) name used as the calendar title. */
        $calendarTitle = sprintf(__('%s – bookings', 'rezervacie'), $name);
        return Ical::build($events, $calendarTitle, $tz);
    }

    /**
     * Verejný koncový bod odberu (?rzv_ical=<raw>): overí tvar vstupu a vráti kalendár alebo 404.
     *
     * @param string $raw Hodnota parametra rzv_ical (pracovník-token, voliteľne s koncovkou .ics).
     */
    public function feedPage(string $raw): Response
    {
        if (!preg_match('/^(\d+)-([a-f0-9]{32})(\.ics)?$/', $raw, $m)) {
            return Response::page('', 'text/html; charset=utf-8', 404);
        }
        $ics = $this->feed((int) $m[1], $m[2]);
        if (null === $ics) {
            return Response::page('', 'text/html; charset=utf-8', 404);
        }
        return Response::page(
            $ics,
            'text/calendar; charset=utf-8',
            200,
            ['Content-Disposition' => 'inline; filename="rezervacie.ics"']
        );
    }

    /**
     * Udalosť kalendára pre rezerváciu.
     *
     * @param array<string,mixed> $b   Rezervácia.
     * @param array<string,mixed> $cal Pripojenie (rozhoduje o zobrazení údajov zákazníka), [] = všetky údaje.
     * @return array<string,mixed> Udalosť: uid, start, end, summary, description, location, tentative, booking_id.
     */
    public function event(array $b, array $cal = []): array
    {
        $details = !$cal || !empty($cal['details']);
        $summary = (string) $b['service_name'];
        $lines   = [];
        if ($details) {
            $summary .= ' – ' . $b['customer_name'];
            /* translators: %s: customer name. */
            $lines[] = sprintf(__('Customer: %s', 'rezervacie'), $b['customer_name']);
            if ($b['phone']) {
                /* translators: %s: customer phone number. */
                $lines[] = sprintf(__('Phone: %s', 'rezervacie'), $b['phone']);
            }
            if ($b['email']) {
                /* translators: %s: customer email address. */
                $lines[] = sprintf(__('Email: %s', 'rezervacie'), $b['email']);
            }
            if ($b['addons_list']) {
                $names = implode(', ', array_column($b['addons_list'], 'name'));
                /* translators: %s: comma-separated list of add-on names. */
                $lines[] = sprintf(__('Add-ons: %s', 'rezervacie'), $names);
            }
            if ($b['note']) {
                /* translators: %s: booking note. */
                $lines[] = sprintf(__('Note: %s', 'rezervacie'), $b['note']);
            }
        }
        if ($b['worker_name']) {
            /* translators: %s: staff member name. */
            $lines[] = sprintf(__('Staff member: %s', 'rezervacie'), $b['worker_name']);
        }
        /* translators: %s: booking status label. */
        $lines[] = sprintf(__('Status: %s', 'rezervacie'), $b['status_label']);
        /* translators: %1$d: booking ID, %2$s: business name. */
        $business = (string) $this->k->config()->get('business_name');
        $lines[]  = sprintf(__('Booking #%1$d – %2$s', 'rezervacie'), $b['id'], $business);
        return [
            'uid'         => 'rzv-' . $b['id'] . '-' . $this->siteTag(),
            'start'       => $this->k->get(Format::class)->ts($b['start_at']),
            'end'         => $this->k->get(Format::class)->ts($b['end_at']),
            'summary'     => $summary,
            'description' => implode("\n", $lines),
            'location'    => '',
            'tentative'   => 'pending' === $b['status'],
            'booking_id'  => (int) $b['id'],
        ];
    }

    /**
     * Značka tohto webu v UID udalostí (odlíši udalosti iných inštalácií pluginu).
     *
     * @return string Napr. a1b2c3d4@example.sk.
     */
    private function siteTag(): string
    {
        $home = $this->k->urls()->home();
        return substr(md5($home), 0, 8) . '@' . (string) parse_url($home, PHP_URL_HOST);
    }

    /**
     * Či má rezervácia mať udalosť v danom kalendári.
     *
     * @param array<string,mixed> $b   Rezervácia.
     * @param array<string,mixed> $cal Pripojenie.
     */
    private function wanted(array $b, array $cal): bool
    {
        return $cal['active'] && $cal['do_push'] && 'ics' !== $cal['provider']
            && in_array($b['status'], self::PUSH_STATUSES, true)
            && (!$cal['worker_id'] || (int) $cal['worker_id'] === (int) $b['worker_id']);
    }

    /**
     * Či udalosť s číslom rezervácie pochádza z tohto webu.
     *
     * @param array<string,mixed> $e Udalosť z kalendára.
     */
    private function isOwn(array $e): bool
    {
        return !isset($e['uid']) || false !== strpos((string) $e['uid'], $this->siteTag());
    }

    /**
     * Udalosť rezervácie bola v kalendári presunutá alebo jej bola zmenená dĺžka.
     *
     * @param array<string,mixed> $cal Pripojenie.
     * @param array<string,mixed> $map Väzba rezervácie na udalosť.
     * @param array<string,mixed> $e   Udalosť z kalendára.
     * @return bool True, ak sa rezervácia zmenila.
     * @throws \RuntimeException Ak sa rezervácia nedá presunúť.
     */
    private function remoteMoved(array $cal, array $map, array $e): bool
    {
        $b = $this->k->get(Booking::class)->get((int) $map['booking_id']);
        if (!$b || !in_array($b['status'], ['pending', 'confirmed'], true)) {
            return false;
        }
        if (!$cal['pull_changes']) {
            // Kalendár je len zrkadlo – udalosť vrátime na termín rezervácie.
            $this->repo()->updateEvent((int) $map['id'], ['dirty' => 1]);
            return false;
        }
        $start        = $this->k->localTime($e['start']);
        $end          = $this->k->localTime($e['end']);
        $this->source = (int) $cal['id'];
        try {
            if ($start !== $b['start_at']) {
                try {
                    $this->k->get(Booking::class)->update(
                        (int) $b['id'],
                        [
                            'date'   => substr($start, 0, 10),
                            'time'   => substr($start, 11, 5),
                            'end_at' => $end,
                            'force'  => 1,
                            'notify' => 1,
                        ]
                    );
                } catch (DomainError $ex) {
                    throw new \RuntimeException(
                        sprintf(
                            /* translators: %1$d: booking ID, %2$s: error message. */
                            __('Moving booking #%1$d failed: %2$s', 'rezervacie'),
                            $b['id'],
                            $ex->getMessage()
                        )
                    );
                }
            } else {
                $this->repo()->updateBookingTime((int) $b['id'], $end, $this->k->localNow());
                $this->queue((int) $b['id']);
            }
            $this->repo()->updateEvent(
                (int) $map['id'],
                [
                    'start_at' => $start,
                    'end_at'   => $end,
                    'dirty'    => 0,
                ]
            );
        } finally {
            $this->source = null;
        }
        return true;
    }

    /**
     * Udalosť rezervácie bola v kalendári zmazaná.
     *
     * @param array<string,mixed> $cal Pripojenie.
     * @param array<string,mixed> $map Väzba rezervácie na udalosť.
     * @return bool True, ak sa rezervácia zrušila.
     */
    private function remoteDeleted(array $cal, array $map): bool
    {
        $b = $this->k->get(Booking::class)->get((int) $map['booking_id']);
        $past = $b && $this->k->get(Format::class)->ts($b['start_at']) < $this->k->clock()->now();
        if (!$b || !in_array($b['status'], ['pending', 'confirmed'], true) || $past) {
            $this->repo()->deleteEvent((int) $map['id']);
            return false;
        }
        if (!$cal['pull_changes']) {
            // Kalendár je len zrkadlo – udalosť vytvoríme znova.
            $this->repo()->updateEvent(
                (int) $map['id'],
                [
                    'remote_id' => null,
                    'dirty'     => 1,
                    'attempts'  => 0,
                ]
            );
            return false;
        }
        $this->repo()->deleteEvent((int) $map['id']);
        $this->source = (int) $cal['id'];
        try {
            $this->k->get(Booking::class)->setStatus((int) $b['id'], 'cancelled', true);
            return true;
        } catch (DomainError $e) {
            return false;
        } finally {
            $this->source = null;
        }
    }

    /**
     * Zapíše stav poslednej synchronizácie pripojenia.
     *
     * @param int    $id     ID pripojenia.
     * @param string $error  Chybová správa alebo prázdny reťazec.
     * @param bool   $synced Či prebehlo celé preberanie (aktualizuje čas poslednej synchronizácie).
     */
    private function status(int $id, string $error, bool $synced): void
    {
        $row = ['last_error' => '' !== $error ? mb_substr($error, 0, 500) : null];
        if ($synced) {
            $row['last_sync'] = $this->k->localNow();
        }
        $this->repo()->updateCalendar($id, $row);
    }

    /**
     * Repozitár synchronizácie kalendárov.
     */
    private function repo(): CalendarRepository
    {
        return $this->k->repo(CalendarRepository::class);
    }

    /**
     * Doplní riadok pripojenia o dekódované nastavenia.
     *
     * @param array<string,mixed> $row Riadok tabuľky calendars.
     * @return array<string,mixed> Pripojenie s poľom config.
     */
    private function hydrate(array $row): array
    {
        $config        = json_decode((string) ($row['config'] ?? ''), true);
        $row['config'] = is_array($config) ? $config : [];
        foreach (['do_push', 'do_pull', 'pull_changes', 'details', 'active'] as $key) {
            $row[$key] = (int) $row[$key];
        }
        return $row;
    }
}
