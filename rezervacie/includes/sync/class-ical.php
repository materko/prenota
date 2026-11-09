<?php
/**
 * Formát iCalendar (RFC 5545): čítanie udalostí vrátane opakovaní a zápis udalostí.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Sync;

use Rezervacie\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Parser a generátor iCalendar dát pre CalDAV a ICS odbery.
 */
class Ical {

	/**
	 * Poistka proti nekonečným opakovaniam.
	 */
	const MAX_OCCURRENCES = 20000;

	/**
	 * Dni v týždni podľa RFC 5545 (ISO číslo dňa).
	 */
	const DAYS = array(
		'MO' => 1,
		'TU' => 2,
		'WE' => 3,
		'TH' => 4,
		'FR' => 5,
		'SA' => 6,
		'SU' => 7,
	);

	/**
	 * Prečíta iCalendar text a vráti výskyty udalostí, ktoré zasahujú do okna.
	 *
	 * @param string $ics  Obsah VCALENDAR.
	 * @param int    $from Začiatok okna (Unix timestamp).
	 * @param int    $to   Koniec okna (Unix timestamp).
	 * @return array<int,array<string,mixed>> Udalosti: uid, occ, start, end, all_day, summary, busy, cancelled, booking_id.
	 */
	public static function parse( string $ics, int $from, int $to ): array {
		$raw       = self::read_events( $ics );
		$overrides = array();
		foreach ( $raw as $e ) {
			if ( null !== $e['recurrence_id'] ) {
				$overrides[ $e['uid'] ][ $e['recurrence_id'] ] = true;
			}
		}

		$out = array();
		foreach ( $raw as $e ) {
			if ( null === $e['start'] ) {
				continue;
			}
			$len  = max( 0, $e['end']->getTimestamp() - $e['start']->getTimestamp() );
			$base = array(
				'uid'        => $e['uid'],
				'all_day'    => $e['all_day'],
				'summary'    => $e['summary'],
				'busy'       => $e['busy'],
				'cancelled'  => $e['cancelled'],
				'booking_id' => $e['booking_id'],
			);
			if ( '' === $e['rrule'] || null !== $e['recurrence_id'] ) {
				$s = $e['start']->getTimestamp();
				if ( $s < $to && $s + $len > $from ) {
					$out[] = $base + array(
						'occ'   => null !== $e['recurrence_id'] ? (string) $e['recurrence_id'] : '',
						'start' => $s,
						'end'   => $s + $len,
					);
				}
				continue;
			}
			$skip = $e['exdates'] + ( $overrides[ $e['uid'] ] ?? array() );
			foreach ( self::occurrences( $e['start'], $e['rrule'], $to ) as $occ ) {
				$s = $occ->getTimestamp();
				if ( isset( $skip[ $s ] ) || $s + $len <= $from ) {
					continue;
				}
				// Pri posune času (letný čas) zostáva dĺžka v minútach rovnaká.
				$out[] = $base + array(
					'occ'   => (string) $s,
					'start' => $s,
					'end'   => $s + $len,
				);
			}
		}
		return $out;
	}

	/**
	 * Zostaví VCALENDAR s jednou alebo viacerými udalosťami.
	 *
	 * @param array<int,array<string,mixed>> $events Udalosti: uid, start, end, summary, description, location, tentative, booking_id.
	 * @param string                         $name   Názov kalendára (pre ICS odber), prázdny pri jednej udalosti.
	 * @return string Text iCalendar s CRLF koncami riadkov.
	 */
	public static function build( array $events, string $name = '' ): string {
		$l = array( 'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Rezervacie//WordPress//SK', 'CALSCALE:GREGORIAN' );
		if ( '' !== $name ) {
			$l[] = 'METHOD:PUBLISH';
			$l[] = 'X-WR-CALNAME:' . self::escape( $name );
			$l[] = 'X-WR-TIMEZONE:' . wp_timezone_string();
		}
		$stamp = gmdate( 'Ymd\THis\Z' );
		foreach ( $events as $e ) {
			$l[] = 'BEGIN:VEVENT';
			$l[] = 'UID:' . self::escape( (string) $e['uid'] );
			$l[] = 'DTSTAMP:' . $stamp;
			$l[] = 'DTSTART:' . gmdate( 'Ymd\THis\Z', (int) $e['start'] );
			$l[] = 'DTEND:' . gmdate( 'Ymd\THis\Z', (int) $e['end'] );
			$l[] = 'SUMMARY:' . self::escape( (string) ( $e['summary'] ?? '' ) );
			if ( ! empty( $e['description'] ) ) {
				$l[] = 'DESCRIPTION:' . self::escape( (string) $e['description'] );
			}
			if ( ! empty( $e['location'] ) ) {
				$l[] = 'LOCATION:' . self::escape( (string) $e['location'] );
			}
			$l[] = 'STATUS:' . ( empty( $e['tentative'] ) ? 'CONFIRMED' : 'TENTATIVE' );
			$l[] = 'TRANSP:OPAQUE';
			if ( ! empty( $e['booking_id'] ) ) {
				$l[] = 'X-REZERVACIE-BOOKING:' . (int) $e['booking_id'];
			}
			$l[] = 'END:VEVENT';
		}
		$l[] = 'END:VCALENDAR';
		return implode( "\r\n", array_map( array( self::class, 'fold' ), $l ) ) . "\r\n";
	}

	/**
	 * Rozloží VCALENDAR na surové udalosti (bez rozvinutia opakovaní).
	 *
	 * @param string $ics Obsah VCALENDAR.
	 * @return array<int,array<string,mixed>> Surové udalosti.
	 */
	private static function read_events( string $ics ): array {
		$ics   = preg_replace( "/\r\n[ \t]|\n[ \t]|\r[ \t]/", '', $ics );
		$lines = preg_split( "/\r\n|\n|\r/", (string) $ics );
		$out   = array();
		$cur   = null;
		$depth = 0;
		foreach ( $lines ? $lines : array() as $line ) {
			if ( '' === $line ) {
				continue;
			}
			$upper = strtoupper( $line );
			if ( 'BEGIN:VEVENT' === $upper ) {
				$cur   = array();
				$depth = 0;
				continue;
			}
			if ( null === $cur ) {
				continue;
			}
			if ( 0 === strpos( $upper, 'BEGIN:' ) ) {
				++$depth; // Vnorený komponent (VALARM) preskakujeme.
				continue;
			}
			if ( 'END:VEVENT' === $upper ) {
				$out[] = self::normalize( $cur );
				$cur   = null;
				continue;
			}
			if ( 0 === strpos( $upper, 'END:' ) ) {
				$depth = max( 0, $depth - 1 );
				continue;
			}
			if ( $depth > 0 ) {
				continue;
			}
			$prop = self::property( $line );
			if ( $prop ) {
				$cur[ $prop['name'] ][] = $prop;
			}
		}
		return $out;
	}

	/**
	 * Rozdelí riadok na názov vlastnosti, parametre a hodnotu.
	 *
	 * @param string $line Rozbalený riadok iCalendar.
	 * @return array<string,mixed>|null Vlastnosť alebo null pri neplatnom riadku.
	 */
	private static function property( string $line ): ?array {
		$in_quotes = false;
		$colon     = -1;
		$length    = strlen( $line );
		for ( $i = 0; $i < $length; $i++ ) {
			if ( '"' === $line[ $i ] ) {
				$in_quotes = ! $in_quotes;
			} elseif ( ':' === $line[ $i ] && ! $in_quotes ) {
				$colon = $i;
				break;
			}
		}
		if ( $colon < 1 ) {
			return null;
		}
		$head   = explode( ';', substr( $line, 0, $colon ) );
		$params = array();
		foreach ( array_slice( $head, 1 ) as $p ) {
			$kv = explode( '=', $p, 2 );
			if ( 2 === count( $kv ) ) {
				$params[ strtoupper( $kv[0] ) ] = trim( $kv[1], '"' );
			}
		}
		return array(
			'name'   => strtoupper( $head[0] ),
			'params' => $params,
			'value'  => substr( $line, $colon + 1 ),
		);
	}

	/**
	 * Prevedie vlastnosti VEVENT na jednotný tvar.
	 *
	 * @param array<string,array<int,array<string,mixed>>> $p Vlastnosti podľa názvu.
	 * @return array<string,mixed> Surová udalosť.
	 */
	private static function normalize( array $p ): array {
		$first = static function ( string $name ) use ( $p ) {
			return $p[ $name ][0] ?? null;
		};
		$text  = static function ( string $name ) use ( $first ): string {
			$v = $first( $name );
			return $v ? self::unescape( $v['value'] ) : '';
		};

		$start   = null;
		$end     = null;
		$all_day = false;
		$ds      = $first( 'DTSTART' );
		if ( $ds ) {
			$parsed = self::datetime( $ds );
			if ( $parsed ) {
				list( $start, $all_day ) = $parsed;
			}
		}
		if ( $start ) {
			$de  = $first( 'DTEND' );
			$dur = $first( 'DURATION' );
			if ( $de && self::datetime( $de ) ) {
				$end = self::datetime( $de )[0];
			} elseif ( $dur ) {
				try {
					$end = $start->add( new \DateInterval( ltrim( $dur['value'], '+' ) ) );
				} catch ( \Exception $ex ) {
					$end = null;
				}
			}
			if ( ! $end || $end < $start ) {
				$end = $all_day ? $start->modify( '+1 day' ) : $start;
			}
		}

		$exdates = array();
		foreach ( $p['EXDATE'] ?? array() as $ex ) {
			foreach ( explode( ',', $ex['value'] ) as $v ) {
				$d = self::datetime(
					array(
						'params' => $ex['params'],
						'value'  => $v,
					)
				);
				if ( $d ) {
					$exdates[ $d[0]->getTimestamp() ] = true;
				}
			}
		}
		$rid_prop = $first( 'RECURRENCE-ID' );
		$rid      = $rid_prop ? self::datetime( $rid_prop ) : null;

		$status = strtoupper( $text( 'STATUS' ) );
		$busy   = 'TRANSPARENT' !== strtoupper( $text( 'TRANSP' ) )
			&& 'FREE' !== strtoupper( $text( 'X-MICROSOFT-CDO-BUSYSTATUS' ) );

		return array(
			'uid'           => $text( 'UID' ),
			'start'         => $start,
			'end'           => $end,
			'all_day'       => $all_day,
			'summary'       => $text( 'SUMMARY' ),
			'busy'          => $busy,
			'cancelled'     => 'CANCELLED' === $status,
			'rrule'         => $first( 'RRULE' ) ? (string) $first( 'RRULE' )['value'] : '',
			'exdates'       => $exdates,
			'recurrence_id' => $rid ? $rid[0]->getTimestamp() : null,
			'booking_id'    => (int) $text( 'X-REZERVACIE-BOOKING' ),
		);
	}

	/**
	 * Prečíta hodnotu DATE alebo DATE-TIME s ohľadom na TZID.
	 *
	 * @param array<string,mixed> $prop Vlastnosť (params, value).
	 * @return array{0:\DateTimeImmutable,1:bool}|null Čas a príznak celodennej udalosti.
	 */
	private static function datetime( array $prop ): ?array {
		$v = trim( (string) $prop['value'] );
		if ( preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $v, $m ) ) {
			return array( new \DateTimeImmutable( "$m[1]-$m[2]-$m[3] 00:00:00", Db::tz() ), true );
		}
		if ( ! preg_match( '/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(Z?)$/', $v, $m ) ) {
			return null;
		}
		$tz = 'Z' === $m[7] ? new \DateTimeZone( 'UTC' ) : self::timezone( (string) ( $prop['params']['TZID'] ?? '' ) );
		try {
			return array( new \DateTimeImmutable( "$m[1]-$m[2]-$m[3] $m[4]:$m[5]:$m[6]", $tz ), false );
		} catch ( \Exception $ex ) {
			return null;
		}
	}

	/**
	 * Nájde časové pásmo podľa TZID (IANA alebo názov z Windows/Outlooku), inak pásmo webu.
	 *
	 * @param string $tzid Identifikátor pásma z iCalendar.
	 * @return \DateTimeZone Časové pásmo.
	 */
	private static function timezone( string $tzid ): \DateTimeZone {
		if ( '' === $tzid ) {
			return Db::tz();
		}
		if ( in_array( $tzid, \DateTimeZone::listIdentifiers( \DateTimeZone::ALL_WITH_BC ), true ) ) {
			return new \DateTimeZone( $tzid );
		}
		if ( class_exists( '\IntlTimeZone' ) ) {
			$id = \IntlTimeZone::getIDForWindowsID( $tzid );
			if ( $id ) {
				return new \DateTimeZone( $id );
			}
		}
		return Db::tz();
	}

	/**
	 * Vygeneruje začiatky opakovanej udalosti až po koniec okna.
	 *
	 * Podporuje FREQ (DAILY, WEEKLY, MONTHLY, YEARLY), INTERVAL, COUNT, UNTIL, BYDAY a BYMONTHDAY.
	 *
	 * @param \DateTimeImmutable $start Prvý výskyt.
	 * @param string             $rrule Hodnota RRULE.
	 * @param int                $to    Koniec okna (Unix timestamp).
	 * @return \DateTimeImmutable[] Začiatky výskytov.
	 */
	private static function occurrences( \DateTimeImmutable $start, string $rrule, int $to ): array {
		$r = array();
		foreach ( explode( ';', strtoupper( $rrule ) ) as $part ) {
			$kv = explode( '=', $part, 2 );
			if ( 2 === count( $kv ) ) {
				$r[ $kv[0] ] = $kv[1];
			}
		}
		$freq     = $r['FREQ'] ?? '';
		$interval = max( 1, (int) ( $r['INTERVAL'] ?? 1 ) );
		$count    = isset( $r['COUNT'] ) ? (int) $r['COUNT'] : PHP_INT_MAX;
		$until    = $to;
		if ( isset( $r['UNTIL'] ) ) {
			$u = self::datetime(
				array(
					'params' => array(),
					'value'  => $r['UNTIL'],
				)
			);
			if ( $u ) {
				// UNTIL vo forme dátumu platí do konca daného dňa.
				$until = min( $to, $u[0]->getTimestamp() + ( $u[1] ? DAY_IN_SECONDS - 1 : 0 ) );
			}
		}
		$by_day = array();
		foreach ( array_filter( explode( ',', $r['BYDAY'] ?? '' ) ) as $d ) {
			if ( preg_match( '/^([+-]?\d+)?(MO|TU|WE|TH|FR|SA|SU)$/', $d, $m ) ) {
				$by_day[] = array( (int) $m[1], self::DAYS[ $m[2] ] );
			}
		}
		$by_month_day = array_map( 'intval', array_filter( explode( ',', $r['BYMONTHDAY'] ?? '' ) ) );

		$out   = array();
		$steps = 0;
		$time  = array( (int) $start->format( 'H' ), (int) $start->format( 'i' ), (int) $start->format( 's' ) );
		$emit  = static function ( \DateTimeImmutable $d ) use ( &$out, &$count, $start, $until ): bool {
			if ( $d < $start ) {
				return true;
			}
			if ( $d->getTimestamp() > $until || $count <= 0 ) {
				return false;
			}
			--$count;
			$out[] = $d;
			return true;
		};

		$period = $start;
		if ( 'WEEKLY' === $freq ) {
			$period = $start->modify( '-' . ( (int) $start->format( 'N' ) - 1 ) . ' days' );
		} elseif ( 'MONTHLY' === $freq || 'YEARLY' === $freq ) {
			$period = $start->modify( 'first day of this month' );
		}

		while ( $steps++ < self::MAX_OCCURRENCES && $count > 0 && $period->getTimestamp() <= $until ) {
			$candidates = array();
			switch ( $freq ) {
				case 'DAILY':
					if ( ! $by_day || in_array( (int) $period->format( 'N' ), array_column( $by_day, 1 ), true ) ) {
						$candidates[] = $period;
					}
					$next = $period->modify( "+$interval days" );
					break;
				case 'WEEKLY':
					$days = $by_day ? array_column( $by_day, 1 ) : array( (int) $start->format( 'N' ) );
					sort( $days );
					foreach ( $days as $dow ) {
						$candidates[] = $period->modify( '+' . ( $dow - 1 ) . ' days' );
					}
					$next = $period->modify( "+$interval weeks" );
					break;
				case 'MONTHLY':
					$candidates = self::month_days( $period, $by_day, $by_month_day, (int) $start->format( 'j' ) );
					$next       = $period->modify( "+$interval months" );
					break;
				case 'YEARLY':
					$y = (int) $period->format( 'Y' );
					if ( checkdate( (int) $start->format( 'n' ), (int) $start->format( 'j' ), $y ) ) {
						$candidates[] = $period->setDate( $y, (int) $start->format( 'n' ), (int) $start->format( 'j' ) );
					}
					$next = $period->modify( "+$interval years" );
					break;
				default:
					return array( $start );
			}
			foreach ( $candidates as $c ) {
				if ( ! $emit( $c->setTime( $time[0], $time[1], $time[2] ) ) ) {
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
	 * @param \DateTimeImmutable        $first        Prvý deň mesiaca.
	 * @param array<int,array<int,int>> $by_day       Dvojice [poradie, ISO deň v týždni].
	 * @param int[]                     $by_month_day Dni v mesiaci (záporné od konca).
	 * @param int                       $default_day  Deň v mesiaci prvého výskytu.
	 * @return \DateTimeImmutable[] Zoradené dni.
	 */
	private static function month_days( \DateTimeImmutable $first, array $by_day, array $by_month_day, int $default_day ): array {
		$in_month = (int) $first->format( 't' );
		$days     = array();
		if ( $by_month_day ) {
			foreach ( $by_month_day as $d ) {
				$days[] = $d < 0 ? $in_month + 1 + $d : $d;
			}
		} elseif ( $by_day ) {
			foreach ( $by_day as $bd ) {
				list( $ord, $dow ) = $bd;
				$matches           = array();
				for ( $d = 1; $d <= $in_month; $d++ ) {
					if ( (int) $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'n' ), $d )->format( 'N' ) === $dow ) {
						$matches[] = $d;
					}
				}
				if ( 0 === $ord ) {
					$days = array_merge( $days, $matches );
				} elseif ( $ord > 0 && isset( $matches[ $ord - 1 ] ) ) {
					$days[] = $matches[ $ord - 1 ];
				} elseif ( $ord < 0 && isset( $matches[ count( $matches ) + $ord ] ) ) {
					$days[] = $matches[ count( $matches ) + $ord ];
				}
			}
		} else {
			$days[] = $default_day;
		}
		$days = array_unique( array_filter( $days, static fn( $d ) => $d >= 1 && $d <= $in_month ) );
		sort( $days );
		$out = array();
		foreach ( $days as $d ) {
			$out[] = $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'n' ), $d );
		}
		return $out;
	}

	/**
	 * Escapuje text podľa RFC 5545.
	 *
	 * @param string $s Text.
	 * @return string Escapovaný text.
	 */
	private static function escape( string $s ): string {
		$s = str_replace( array( '\\', ';', ',' ), array( '\\\\', '\\;', '\\,' ), $s );
		return str_replace( array( "\r\n", "\n", "\r" ), '\\n', $s );
	}

	/**
	 * Zruší escapovanie textu podľa RFC 5545.
	 *
	 * @param string $s Escapovaný text.
	 * @return string Text.
	 */
	private static function unescape( string $s ): string {
		return (string) preg_replace_callback(
			'/\\\\([\\\\;,nN])/',
			static fn( $m ) => 'n' === strtolower( $m[1] ) ? "\n" : $m[1],
			$s
		);
	}

	/**
	 * Zalomí riadok na najviac 75 oktetov bez rozdelenia UTF-8 znaku.
	 *
	 * @param string $line Riadok.
	 * @return string Zalomený riadok.
	 */
	private static function fold( string $line ): string {
		if ( strlen( $line ) <= 75 ) {
			return $line;
		}
		$out   = array();
		$limit = 75;
		while ( '' !== $line ) {
			$chunk = mb_strcut( $line, 0, $limit, 'UTF-8' );
			$out[] = $chunk;
			$line  = (string) substr( $line, strlen( $chunk ) );
			$limit = 74;
		}
		return implode( "\r\n ", $out );
	}
}
