<?php

/**
 * - Formát iCalendar (RFC 5545): čítanie udalostí vrátane opakovaní a zápis udalostí.
 * - Časové pásmo dodá vrstva (WordPress, Grav, ...), jadro ho nezisťuje samo.
 */

declare(strict_types=1);

namespace Prenota\Core\Calendar;

/**
 * @phpstan-type Property array{name:string,params:array<string,string>,value:string}
 * @phpstan-type RawEvent array{
 *     uid:string,
 *     start:?\DateTimeImmutable,
 *     end:?\DateTimeImmutable,
 *     all_day:bool,
 *     summary:string,
 *     busy:bool,
 *     cancelled:bool,
 *     rrule:string,
 *     exdates:array<int,bool>,
 *     recurrence_id:?int,
 *     booking_id:int,
 * }
 */
final class Ical
{
    /**
     * Poistka proti nekonečným opakovaniam.
     */
    public const MAX_OCCURRENCES = 20000;

    /**
     * Dni v týždni podľa RFC 5545 (ISO číslo dňa).
     *
     * @var array<string,int>
     */
    public const DAYS = [
        'MO' => 1,
        'TU' => 2,
        'WE' => 3,
        'TH' => 4,
        'FR' => 5,
        'SA' => 6,
        'SU' => 7,
    ];

    /**
     * Dĺžka dňa v sekundách (pre dátum bez času vo vlastnosti UNTIL).
     */
    private const DAY_SECONDS = 86400;

    /**
     * Prečíta iCalendar text a vráti výskyty udalostí, ktoré zasahujú do okna.
     *
     * @param string        $ics  Obsah VCALENDAR.
     * @param int           $from Začiatok okna (Unix timestamp).
     * @param int           $to   Koniec okna (Unix timestamp).
     * @param \DateTimeZone $tz   Pásmo prevádzky (plávajúci čas a neznáme TZID).
     * @return array<int,array<string,mixed>> Udalosti: uid, occ, start, end, all_day, summary, busy, cancelled,
     *                                         booking_id.
     */
    public static function parse(string $ics, int $from, int $to, \DateTimeZone $tz): array
    {
        $raw       = self::readEvents($ics, $tz);
        $overrides = [];
        foreach ($raw as $e) {
            if (null !== $e['recurrence_id']) {
                $overrides[$e['uid']][$e['recurrence_id']] = true;
            }
        }

        $out = [];
        foreach ($raw as $e) {
            if (null === $e['start']) {
                continue;
            }
            $end = $e['end'];
            $len = max(0, $end instanceof \DateTimeImmutable ? $end->getTimestamp() - $e['start']->getTimestamp() : 0);
            $base = [
                'uid'        => $e['uid'],
                'all_day'    => $e['all_day'],
                'summary'    => $e['summary'],
                'busy'       => $e['busy'],
                'cancelled'  => $e['cancelled'],
                'booking_id' => $e['booking_id'],
            ];
            if ('' === $e['rrule'] || null !== $e['recurrence_id']) {
                $s = $e['start']->getTimestamp();
                if ($s < $to && $s + $len > $from) {
                    $out[] = $base + [
                        'occ'   => null !== $e['recurrence_id'] ? (string) $e['recurrence_id'] : '',
                        'start' => $s,
                        'end'   => $s + $len,
                    ];
                }
                continue;
            }
            $skip = $e['exdates'] + ($overrides[$e['uid']] ?? []);
            foreach (self::occurrences($e['start'], $e['rrule'], $to, $tz) as $occ) {
                $s = $occ->getTimestamp();
                if (isset($skip[$s]) || $s + $len <= $from) {
                    continue;
                }
                // Pri posune času (letný čas) zostáva dĺžka v minútach rovnaká.
                $out[] = $base + [
                    'occ'   => (string) $s,
                    'start' => $s,
                    'end'   => $s + $len,
                ];
            }
        }
        return $out;
    }

    /**
     * Zostaví VCALENDAR s jednou alebo viacerými udalosťami.
     *
     * @param array<int,array<string,mixed>> $events Udalosti: uid, start, end, summary, description, location,
     *                                        tentative, booking_id.
     * @param string                         $name   Názov kalendára (pre ICS odber), prázdny pri jednej udalosti.
     * @param \DateTimeZone                  $tz     Časové pásmo prevádzky (pre X-WR-TIMEZONE).
     * @return string Text iCalendar s CRLF koncami riadkov.
     */
    public static function build(array $events, string $name, \DateTimeZone $tz): string
    {
        $l = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Rezervacie//WordPress//SK', 'CALSCALE:GREGORIAN'];
        if ('' !== $name) {
            $l[] = 'METHOD:PUBLISH';
            $l[] = 'X-WR-CALNAME:' . self::escape($name);
            $l[] = 'X-WR-TIMEZONE:' . $tz->getName();
        }
        $stamp = gmdate('Ymd\THis\Z');
        foreach ($events as $e) {
            $l[] = 'BEGIN:VEVENT';
            $l[] = 'UID:' . self::escape((string) $e['uid']);
            $l[] = 'DTSTAMP:' . $stamp;
            $l[] = 'DTSTART:' . gmdate('Ymd\THis\Z', (int) $e['start']);
            $l[] = 'DTEND:' . gmdate('Ymd\THis\Z', (int) $e['end']);
            $l[] = 'SUMMARY:' . self::escape((string) ($e['summary'] ?? ''));
            if (!empty($e['description'])) {
                $l[] = 'DESCRIPTION:' . self::escape((string) $e['description']);
            }
            if (!empty($e['location'])) {
                $l[] = 'LOCATION:' . self::escape((string) $e['location']);
            }
            $l[] = 'STATUS:' . (empty($e['tentative']) ? 'CONFIRMED' : 'TENTATIVE');
            $l[] = 'TRANSP:OPAQUE';
            if (!empty($e['booking_id'])) {
                $l[] = 'X-REZERVACIE-BOOKING:' . (int) $e['booking_id'];
            }
            $l[] = 'END:VEVENT';
        }
        $l[] = 'END:VCALENDAR';
        return implode("\r\n", array_map(static fn (string $line): string => self::fold($line), $l)) . "\r\n";
    }

    /**
     * Rozloží VCALENDAR na surové udalosti (bez rozvinutia opakovaní).
     *
     * @param string        $ics Obsah VCALENDAR.
     * @param \DateTimeZone $tz  Časové pásmo prevádzky.
     * @return array<int,array<string,mixed>> Surové udalosti.
     */
    private static function readEvents(string $ics, \DateTimeZone $tz): array
    {
        $ics   = (string) preg_replace("/\r\n[ \t]|\n[ \t]|\r[ \t]/", '', $ics);
        $lines = preg_split("/\r\n|\n|\r/", $ics);
        $out   = [];
        $cur   = null;
        $depth = 0;
        foreach ($lines ? $lines : [] as $line) {
            if ('' === $line) {
                continue;
            }
            $upper = strtoupper($line);
            if ('BEGIN:VEVENT' === $upper) {
                $cur   = [];
                $depth = 0;
                continue;
            }
            if (null === $cur) {
                continue;
            }
            if (0 === strpos($upper, 'BEGIN:')) {
                ++$depth; // Vnorený komponent (VALARM) preskakujeme.
                continue;
            }
            if ('END:VEVENT' === $upper) {
                $out[] = self::normalize($cur, $tz);
                $cur   = null;
                continue;
            }
            if (0 === strpos($upper, 'END:')) {
                $depth = max(0, $depth - 1);
                continue;
            }
            if ($depth > 0) {
                continue;
            }
            $prop = self::property($line);
            if ($prop) {
                $cur[$prop['name']][] = $prop;
            }
        }
        return $out;
    }

    /**
     * Rozdelí riadok na názov vlastnosti, parametre a hodnotu.
     *
     * @param string $line Rozbalený riadok iCalendar.
     * @return Property|null Vlastnosť alebo null pri neplatnom riadku.
     */
    private static function property(string $line): ?array
    {
        $inQuotes = false;
        $colon    = -1;
        $length   = strlen($line);
        for ($i = 0; $i < $length; $i++) {
            if ('"' === $line[$i]) {
                $inQuotes = !$inQuotes;
            } elseif (':' === $line[$i] && !$inQuotes) {
                $colon = $i;
                break;
            }
        }
        if ($colon < 1) {
            return null;
        }
        $head   = explode(';', substr($line, 0, $colon));
        $params = [];
        foreach (array_slice($head, 1) as $p) {
            $kv = explode('=', $p, 2);
            if (2 === count($kv)) {
                $params[strtoupper($kv[0])] = trim($kv[1], '"');
            }
        }
        return [
            'name'   => strtoupper($head[0]),
            'params' => $params,
            'value'  => substr($line, $colon + 1),
        ];
    }

    /**
     * Prevedie vlastnosti VEVENT na jednotný tvar.
     *
     * @param array<string,array<int,Property>> $p  Vlastnosti podľa názvu.
     * @param \DateTimeZone                      $tz Časové pásmo prevádzky.
     * @return RawEvent Surová udalosť.
     */
    private static function normalize(array $p, \DateTimeZone $tz): array
    {
        $first = static function (string $name) use ($p): ?array {
            return $p[$name][0] ?? null;
        };
        $text  = static function (string $name) use ($first): string {
            $v = $first($name);
            return $v ? self::unescape($v['value']) : '';
        };

        $start   = null;
        $end     = null;
        $allDay  = false;
        $ds      = $first('DTSTART');
        if ($ds) {
            $parsed = self::datetime($ds, $tz);
            if ($parsed) {
                [$start, $allDay] = $parsed;
            }
        }
        if ($start) {
            $de  = $first('DTEND');
            $dur = $first('DURATION');
            $deParsed = $de ? self::datetime($de, $tz) : null;
            if ($deParsed) {
                $end = $deParsed[0];
            } elseif ($dur) {
                try {
                    $end = $start->add(new \DateInterval(ltrim($dur['value'], '+')));
                } catch (\Exception $ex) {
                    $end = null;
                }
            }
            if (!$end || $end < $start) {
                $end = $allDay ? $start->modify('+1 day') : $start;
            }
        }

        $exdates = [];
        foreach ($p['EXDATE'] ?? [] as $ex) {
            foreach (explode(',', $ex['value']) as $v) {
                $d = self::datetime(
                    [
                        'name'   => 'EXDATE',
                        'params' => $ex['params'],
                        'value'  => $v,
                    ],
                    $tz
                );
                if ($d) {
                    $exdates[$d[0]->getTimestamp()] = true;
                }
            }
        }
        $ridProp = $first('RECURRENCE-ID');
        $rid     = $ridProp ? self::datetime($ridProp, $tz) : null;

        $status = strtoupper($text('STATUS'));
        $busy   = 'TRANSPARENT' !== strtoupper($text('TRANSP'))
            && 'FREE' !== strtoupper($text('X-MICROSOFT-CDO-BUSYSTATUS'));

        $rruleProp = $first('RRULE');

        return [
            'uid'           => $text('UID'),
            'start'         => $start,
            'end'           => $end,
            'all_day'       => $allDay,
            'summary'       => $text('SUMMARY'),
            'busy'          => $busy,
            'cancelled'     => 'CANCELLED' === $status,
            'rrule'         => $rruleProp ? $rruleProp['value'] : '',
            'exdates'       => $exdates,
            'recurrence_id' => $rid ? $rid[0]->getTimestamp() : null,
            'booking_id'    => (int) $text('X-REZERVACIE-BOOKING'),
        ];
    }

    /**
     * Prečíta hodnotu DATE alebo DATE-TIME s ohľadom na TZID.
     *
     * @param Property      $prop Vlastnosť (params, value).
     * @param \DateTimeZone $tz   Časové pásmo prevádzky.
     * @return array{0:\DateTimeImmutable,1:bool}|null Čas a príznak celodennej udalosti.
     */
    private static function datetime(array $prop, \DateTimeZone $tz): ?array
    {
        $v = trim($prop['value']);
        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $v, $m)) {
            return [new \DateTimeImmutable("$m[1]-$m[2]-$m[3] 00:00:00", $tz), true];
        }
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(Z?)$/', $v, $m)) {
            return null;
        }
        $tzid    = (string) ($prop['params']['TZID'] ?? '');
        $eventTz = 'Z' === $m[7] ? new \DateTimeZone('UTC') : self::timezone($tzid, $tz);
        try {
            return [new \DateTimeImmutable("$m[1]-$m[2]-$m[3] $m[4]:$m[5]:$m[6]", $eventTz), false];
        } catch (\Exception $ex) {
            return null;
        }
    }

    /**
     * Nájde časové pásmo podľa TZID (IANA alebo názov z Windows/Outlooku), inak pásmo prevádzky.
     *
     * @param string        $tzid Identifikátor pásma z iCalendar.
     * @param \DateTimeZone $tz   Časové pásmo prevádzky (náhrada, keď sa TZID nerozpozná).
     * @return \DateTimeZone Časové pásmo.
     */
    private static function timezone(string $tzid, \DateTimeZone $tz): \DateTimeZone
    {
        if ('' === $tzid) {
            return $tz;
        }
        if (in_array($tzid, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            return new \DateTimeZone($tzid);
        }
        if (class_exists('\IntlTimeZone')) {
            $id = \IntlTimeZone::getIDForWindowsID($tzid);
            if ($id) {
                return new \DateTimeZone($id);
            }
        }
        return $tz;
    }

    /**
     * Vygeneruje začiatky opakovanej udalosti až po koniec okna.
     *
     * Podporuje FREQ (DAILY, WEEKLY, MONTHLY, YEARLY), INTERVAL, COUNT, UNTIL, BYDAY a BYMONTHDAY.
     *
     * @param \DateTimeImmutable $start Prvý výskyt.
     * @param string             $rrule Hodnota RRULE.
     * @param int                $to    Koniec okna (Unix timestamp).
     * @param \DateTimeZone      $tz    Časové pásmo prevádzky (pre vlastnosť UNTIL bez pásma).
     * @return \DateTimeImmutable[] Začiatky výskytov.
     */
    private static function occurrences(\DateTimeImmutable $start, string $rrule, int $to, \DateTimeZone $tz): array
    {
        $r = [];
        foreach (explode(';', strtoupper($rrule)) as $part) {
            $kv = explode('=', $part, 2);
            if (2 === count($kv)) {
                $r[$kv[0]] = $kv[1];
            }
        }
        $freq     = $r['FREQ'] ?? '';
        $interval = max(1, (int) ($r['INTERVAL'] ?? 1));
        $count    = isset($r['COUNT']) ? (int) $r['COUNT'] : PHP_INT_MAX;
        $until    = $to;
        if (isset($r['UNTIL'])) {
            $u = self::datetime(
                [
                    'name'   => 'UNTIL',
                    'params' => [],
                    'value'  => $r['UNTIL'],
                ],
                $tz
            );
            if ($u) {
                // UNTIL vo forme dátumu platí do konca daného dňa.
                $until = min($to, $u[0]->getTimestamp() + ($u[1] ? self::DAY_SECONDS - 1 : 0));
            }
        }
        $byDay = [];
        foreach (array_filter(explode(',', $r['BYDAY'] ?? '')) as $d) {
            if (preg_match('/^([+-]?\d+)?(MO|TU|WE|TH|FR|SA|SU)$/', $d, $m)) {
                $byDay[] = [(int) $m[1], self::DAYS[$m[2]]];
            }
        }
        $byMonthDay = array_map('intval', array_filter(explode(',', $r['BYMONTHDAY'] ?? '')));

        $out   = [];
        $steps = 0;
        $time  = [(int) $start->format('H'), (int) $start->format('i'), (int) $start->format('s')];
        $emit  = static function (\DateTimeImmutable $d) use (&$out, &$count, $start, $until): bool {
            if ($d < $start) {
                return true;
            }
            if ($d->getTimestamp() > $until || $count <= 0) {
                return false;
            }
            --$count;
            $out[] = $d;
            return true;
        };

        $period = $start;
        if ('WEEKLY' === $freq) {
            $period = $start->modify('-' . ((int) $start->format('N') - 1) . ' days');
        } elseif ('MONTHLY' === $freq || 'YEARLY' === $freq) {
            $period = $start->modify('first day of this month');
        }

        while ($steps++ < self::MAX_OCCURRENCES && $count > 0 && $period->getTimestamp() <= $until) {
            $candidates = [];
            switch ($freq) {
                case 'DAILY':
                    if (!$byDay || in_array((int) $period->format('N'), array_column($byDay, 1), true)) {
                        $candidates[] = $period;
                    }
                    $next = $period->modify("+$interval days");
                    break;
                case 'WEEKLY':
                    $days = $byDay ? array_column($byDay, 1) : [(int) $start->format('N')];
                    sort($days);
                    foreach ($days as $dow) {
                        $candidates[] = $period->modify('+' . ($dow - 1) . ' days');
                    }
                    $next = $period->modify("+$interval weeks");
                    break;
                case 'MONTHLY':
                    $candidates = self::monthDays($period, $byDay, $byMonthDay, (int) $start->format('j'));
                    $next       = $period->modify("+$interval months");
                    break;
                case 'YEARLY':
                    $y = (int) $period->format('Y');
                    if (checkdate((int) $start->format('n'), (int) $start->format('j'), $y)) {
                        $candidates[] = $period->setDate($y, (int) $start->format('n'), (int) $start->format('j'));
                    }
                    $next = $period->modify("+$interval years");
                    break;
                default:
                    return [$start];
            }
            foreach ($candidates as $c) {
                if (!$emit($c->setTime($time[0], $time[1], $time[2]))) {
                    return $out;
                }
            }
            $period = $next;
        }
        return $out;
    }

    /**
     * Dni mesiaca vyhovujúce BYDAY / BYMONTHDAY (inak deň prvého výskytu).
     *
     * @param \DateTimeImmutable        $first       Prvý deň mesiaca.
     * @param array<int,array<int,int>> $byDay       Dvojice [poradie, ISO deň v týždni].
     * @param int[]                     $byMonthDay  Dni v mesiaci (záporné od konca).
     * @param int                       $defaultDay  Deň v mesiaci prvého výskytu.
     * @return \DateTimeImmutable[] Zoradené dni.
     */
    private static function monthDays(
        \DateTimeImmutable $first,
        array $byDay,
        array $byMonthDay,
        int $defaultDay
    ): array {
        $inMonth = (int) $first->format('t');
        $days    = [];
        if ($byMonthDay) {
            foreach ($byMonthDay as $d) {
                $days[] = $d < 0 ? $inMonth + 1 + $d : $d;
            }
        } elseif ($byDay) {
            foreach ($byDay as $bd) {
                [$ord, $dow] = $bd;
                $matches     = [];
                for ($d = 1; $d <= $inMonth; $d++) {
                    $day = $first->setDate((int) $first->format('Y'), (int) $first->format('n'), $d);
                    if ((int) $day->format('N') === $dow) {
                        $matches[] = $d;
                    }
                }
                if (0 === $ord) {
                    $days = array_merge($days, $matches);
                } elseif ($ord > 0 && isset($matches[$ord - 1])) {
                    $days[] = $matches[$ord - 1];
                } elseif ($ord < 0 && isset($matches[count($matches) + $ord])) {
                    $days[] = $matches[count($matches) + $ord];
                }
            }
        } else {
            $days[] = $defaultDay;
        }
        $days = array_unique(array_filter($days, static fn (int $d): bool => $d >= 1 && $d <= $inMonth));
        sort($days);
        $out = [];
        foreach ($days as $d) {
            $out[] = $first->setDate((int) $first->format('Y'), (int) $first->format('n'), $d);
        }
        return $out;
    }

    /**
     * Escapuje text podľa RFC 5545.
     */
    private static function escape(string $s): string
    {
        $s = str_replace(['\\', ';', ','], ['\\\\', '\\;', '\\,'], $s);
        return str_replace(["\r\n", "\n", "\r"], '\\n', $s);
    }

    /**
     * Zruší escapovanie textu podľa RFC 5545.
     */
    private static function unescape(string $s): string
    {
        return (string) preg_replace_callback(
            '/\\\\([\\\\;,nN])/',
            static fn (array $m): string => 'n' === strtolower($m[1]) ? "\n" : $m[1],
            $s
        );
    }

    /**
     * Zalomí riadok na najviac 75 oktetov bez rozdelenia UTF-8 znaku.
     */
    private static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $out   = [];
        $limit = 75;
        while ('' !== $line) {
            $chunk = mb_strcut($line, 0, $limit, 'UTF-8');
            $out[] = $chunk;
            $line  = substr($line, strlen($chunk));
            $limit = 74;
        }
        return implode("\r\n ", $out);
    }
}
