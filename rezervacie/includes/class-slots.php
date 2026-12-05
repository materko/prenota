<?php
/**
 * Výpočet voľných termínov služby.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Výpočet voľných termínov.
 *
 * Termín pre pracovníka je voľný, ak:
 *  - leží celý v pracovnom čase (vlastný čas pracovníka, inak čas prevádzky),
 *  - neprekrýva blokovaný čas (celoprevádzkový alebo pracovníka),
 *  - neprekrýva inú rezerváciu pracovníka (vrátane prestávok pred/po),
 *    okrem skupinovej služby v tom istom čase, kým je voľná kapacita,
 *  - pre každú miestnosť/prístroj služby je voľná aspoň 1 jednotka,
 *  - je najskôr "hours_before" hodín od teraz a najneskôr "days_ahead" dní dopredu.
 */
class Slots {

	/**
	 * Riadok služby z databázy.
	 *
	 * @var array<string,mixed>
	 */
	private array $service;

	/**
	 * Celkové trvanie služby s doplnkami v minútach.
	 *
	 * @var int
	 */
	private int $duration;

	/**
	 * Príprava pred službou v minútach.
	 *
	 * @var int
	 */
	private int $bb;

	/**
	 * Upratanie po službe v minútach.
	 *
	 * @var int
	 */
	private int $ba;

	/**
	 * Kapacita termínu (počet účastníkov skupinovej služby).
	 *
	 * @var int
	 */
	private int $capacity;

	/**
	 * Pracovníci služby podľa ID (riadok pracovníka + `_hours`).
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $workers = array();

	/**
	 * ID miestností a prístrojov služby.
	 *
	 * @var int[]
	 */
	private array $resource_ids = array();

	/**
	 * Počet dostupných kusov podľa ID miestnosti/prístroja.
	 *
	 * @var array<int,int>
	 */
	private array $resources = array();

	/**
	 * Admin režim ignoruje obmedzenia pre online rezervácie (aktívna/viditeľná služba, minimum hodín, max. dní).
	 *
	 * @var bool
	 */
	private bool $admin;

	/**
	 * ID rezervácie, ktorá sa pri kontrole kolízií ignoruje (úprava existujúcej).
	 *
	 * @var int
	 */
	private int $exclude;

	/**
	 * Načítané blokácie času.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $blocked = array();

	/**
	 * Rezervácie podľa pracovníka.
	 *
	 * @var array<int,array<int,array<string,mixed>>>
	 */
	private array $bookings = array();

	/**
	 * Rezervácie podľa miestnosti/prístroja.
	 *
	 * @var array<int,array<int,array<string,mixed>>>
	 */
	private array $res_bookings = array();

	/**
	 * Vytvorí výpočtový objekt pre službu, jej pracovníkov a zdroje.
	 *
	 * @param int   $service_id      ID služby.
	 * @param int[] $addon_ids       ID vybraných doplnkov (predlžujú trvanie).
	 * @param int   $worker_id       Požadovaný pracovník, 0 = ktokoľvek.
	 * @param int   $exclude_booking ID rezervácie, ktorú pri kolíziách ignorovať.
	 * @param bool  $admin           Admin režim bez obmedzení online rezervácie.
	 * @return self|null Objekt alebo null, ak služba neexistuje alebo nie je dostupná.
	 */
	public static function make( int $service_id, array $addon_ids = array(), int $worker_id = 0, int $exclude_booking = 0, bool $admin = false ): ?self {
		$svc = Db::row( 'services', $service_id );
		if ( ! $svc || ( ! $admin && ( ! $svc['active'] || ! $svc['visible'] ) ) ) {
			return null;
		}
		if ( (int) $svc['duration'] <= 0 ) {
			return null; // Služba bez trvania (napr. prebratá z cenníka, kde chýba) sa nedá rezervovať.
		}
		$s           = new self();
		$s->service  = $svc;
		$s->admin    = $admin;
		$s->exclude  = $exclude_booking;
		$s->bb       = (int) $svc['buffer_before'];
		$s->ba       = (int) $svc['buffer_after'];
		$s->capacity = max( 1, (int) $svc['capacity'] );
		$s->duration = (int) $svc['duration'] + self::addons_duration( $service_id, $addon_ids );

		if ( 'rental' === ( $svc['kind'] ?? 'service' ) ) {
			// Prenájom: bez pracovníka (ID 0), čas prevádzky, kapacitu určujú predmety.
			$s->workers[0] = array(
				'id'       => 0,
				'priority' => 0,
				'active'   => 1,
				'_hours'   => Settings::get( 'hours', array() ),
			);
			$ids           = array();
		} else {
			$ids = Db::pivot( 'service_worker', 'service_id', $service_id, 'worker_id' );
		}
		if ( $worker_id && empty( $s->workers ) ) { // Pri prenájme sa pracovník ignoruje.
			$ids = $admin ? array( $worker_id ) : array_values( array_intersect( $ids, array( $worker_id ) ) );
		}
		foreach ( $ids as $wid ) {
			$w = Db::row( 'workers', $wid );
			if ( $w && ( $admin || $w['active'] ) ) {
				$w['_hours']        = self::worker_hours( $w );
				$s->workers[ $wid ] = $w;
			}
		}
		uasort( $s->workers, fn( $a, $b ) => (int) $b['priority'] <=> (int) $a['priority'] ?: (int) $a['id'] <=> (int) $b['id'] );

		foreach ( Db::pivot( 'service_resource', 'service_id', $service_id, 'resource_id' ) as $rid ) {
			$r = Db::row( 'resources', $rid );
			if ( $r && $r['active'] ) {
				$s->resources[ $rid ] = max( 1, (int) $r['quantity'] );
			}
		}
		$s->resource_ids = array_keys( $s->resources );
		return $s;
	}

	/**
	 * Súčet trvania povolených a aktívnych doplnkov služby.
	 *
	 * @param int   $service_id ID služby.
	 * @param int[] $addon_ids  ID vybraných doplnkov.
	 * @return int Predĺženie trvania v minútach.
	 */
	public static function addons_duration( int $service_id, array $addon_ids ): int {
		if ( ! $addon_ids ) {
			return 0;
		}
		$allowed = Addons::for_service( $service_id );
		$sum     = 0;
		foreach ( array_intersect( array_map( 'intval', $addon_ids ), $allowed ) as $aid ) {
			$a = Db::row( 'addons', $aid );
			if ( $a && $a['active'] ) {
				$sum += (int) $a['duration'];
			}
		}
		return $sum;
	}

	/**
	 * Pracovný čas pracovníka: vlastný, ak je nastavený, inak čas prevádzky.
	 *
	 * @param array<string,mixed> $w Riadok pracovníka.
	 * @return array<int|string,mixed> Pracovné hodiny podľa dňa v týždni (1 = pondelok … 7 = nedeľa).
	 */
	public static function worker_hours( array $w ): array {
		$h = $w['hours'] ? json_decode( $w['hours'], true ) : null;
		if ( is_array( $h ) && ! empty( $h['custom'] ) ) {
			return $h['days'] ?? array();
		}
		return Settings::get( 'hours', array() );
	}

	/**
	 * Celkové trvanie rezervácie (služba + doplnky) v minútach.
	 *
	 * @return int Trvanie v minútach.
	 */
	public function duration(): int {
		return $this->duration;
	}

	/**
	 * ID pracovníkov, ktorí môžu službu vykonať (zoradení podľa priority).
	 *
	 * @return int[] Zoznam ID pracovníkov (0 = prenájom bez pracovníka).
	 */
	public function worker_ids(): array {
		return array_keys( $this->workers );
	}

	/**
	 * Prednačítanie blokácií a rezervácií pre rozsah dátumov (Y-m-d, vrátane).
	 *
	 * @param string $from Prvý deň rozsahu (Y-m-d).
	 * @param string $to   Posledný deň rozsahu (Y-m-d).
	 * @return void
	 */
	public function load( string $from, string $to ): void {
		global $wpdb;
		$start = $from . ' 00:00:00';
		$end   = Db::dt( $to )->modify( '+1 day' )->format( 'Y-m-d' ) . ' 00:00:00';

		$this->blocked = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE (start_at < %s AND end_at > %s) OR (repeat_weekly = 1 AND start_at < %s AND (repeat_until IS NULL OR repeat_until >= %s))',
				Db::t( 'blocked' ),
				$end,
				$start,
				$end,
				$from
			),
			ARRAY_A
		) ?: array();

		$this->bookings     = array();
		$this->res_bookings = array();
		$wids               = $this->worker_ids();
		$rows               = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.id, b.worker_id, b.service_id, b.start_at, b.end_at, s.buffer_before, s.buffer_after, s.capacity
             FROM %i b JOIN %i s ON s.id = b.service_id
             WHERE b.status IN ('pending','confirmed','awaiting_payment') AND b.start_at < %s AND b.end_at > %s AND b.id <> %d",
				Db::t( 'bookings' ),
				Db::t( 'services' ),
				$end,
				$start,
				$this->exclude
			),
			ARRAY_A
		) ?: array();

		$res_map = $this->resource_ids ? Db::pivot_map( 'service_resource', 'service_id', 'resource_id' ) : array();
		foreach ( $rows as $r ) {
			$r['_s'] = Db::ts( $r['start_at'] );
			$r['_e'] = Db::ts( $r['end_at'] );
			if ( in_array( (int) $r['worker_id'], $wids, true ) ) {
				$this->bookings[ (int) $r['worker_id'] ][] = $r;
			}
			foreach ( $res_map[ (int) $r['service_id'] ] ?? array() as $rid ) {
				if ( isset( $this->resources[ $rid ] ) ) {
					$this->res_bookings[ $rid ][] = $r;
				}
			}
		}
	}

	/**
	 * Voľné časy v daný deň.
	 *
	 * @param string $date Deň (Y-m-d).
	 * @return array<string,int[]> 'H:i' => [worker_id, …] (zoradené podľa priority).
	 */
	public function day( string $date ): array {
		$tz   = Db::tz();
		$d    = new \DateTimeImmutable( $date . ' 00:00:00', $tz );
		$dow  = (int) $d->format( 'N' );
		$step = max( 5, (int) Settings::get( 'interval', 15 ) );

		$now = time();
		$min = $this->admin ? 0 : $now + (int) round( (float) Settings::get( 'hours_before', 0 ) * HOUR_IN_SECONDS );
		$max = $this->admin ? PHP_INT_MAX : ( new \DateTimeImmutable( 'today', $tz ) )->modify( '+' . ( (int) Settings::get( 'days_ahead', 30 ) + 1 ) . ' days' )->getTimestamp();

		$day_blocks = $this->blocks_for_day( $d );
		$out        = array();

		foreach ( $this->workers as $wid => $w ) {
			$hours = $w['_hours'][ $dow ] ?? $w['_hours'][ (string) $dow ] ?? null;
			if ( ! $hours || empty( $hours['open'] ) ) {
				continue;
			}
			foreach ( $hours['intervals'] ?? array() as $iv ) {
				$open  = self::ts( $d, $iv[0] ?? '' );
				$close = self::ts( $d, $iv[1] ?? '' );
				if ( null === $open || null === $close || $close <= $open ) {
					continue;
				}
				for ( $t = $open; $t + $this->duration * 60 <= $close; $t += $step * 60 ) {
					if ( $t < $min || $t >= $max ) {
						continue;
					}
					if ( $this->is_free( $wid, $t, $day_blocks ) ) {
						$out[ wp_date( 'H:i', $t, $tz ) ][] = $wid;
					}
				}
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Admin: je konkrétny čas voľný pre pracovníka? (ignoruje pracovný čas, ak $ignore_hours).
	 *
	 * @param int    $worker_id    ID pracovníka.
	 * @param string $start_at     Začiatok termínu (Y-m-d H:i:s).
	 * @param bool   $ignore_hours Či ignorovať pracovný čas a kontrolovať len kolízie.
	 * @return bool True, ak je termín voľný.
	 */
	public function check( int $worker_id, string $start_at, bool $ignore_hours = false ): bool {
		$t = Db::ts( $start_at );
		$d = Db::dt( substr( $start_at, 0, 10 ) . ' 00:00:00' );
		if ( ! array_key_exists( $worker_id, $this->workers ) ) {
			return false;
		}
		if ( ! $ignore_hours ) {
			$times = $this->day( $d->format( 'Y-m-d' ) );
			return in_array( $worker_id, $times[ wp_date( 'H:i', $t, Db::tz() ) ] ?? array(), true );
		}
		return $this->is_free( $worker_id, $t, $this->blocks_for_day( $d ) );
	}

	/**
	 * Dátumy (Y-m-d) v rozsahu, v ktorých je aspoň jeden voľný čas.
	 *
	 * @param string $from Prvý deň rozsahu (Y-m-d).
	 * @param string $to   Posledný deň rozsahu (Y-m-d).
	 * @return string[] Zoznam dní s voľným termínom.
	 */
	public function days( string $from, string $to ): array {
		$this->load( $from, $to );
		$out = array();
		$d   = Db::dt( $from );
		$end = Db::dt( $to );
		while ( $d <= $end ) {
			if ( $this->day( $d->format( 'Y-m-d' ) ) ) {
				$out[] = $d->format( 'Y-m-d' );
			}
			$d = $d->modify( '+1 day' );
		}
		return $out;
	}

	/**
	 * Skontroluje blokácie, rezervácie pracovníka (so skupinovou kapacitou) a dostupnosť zdrojov pre termín.
	 *
	 * @param int                            $wid        ID pracovníka (0 = prenájom).
	 * @param int                            $t          Začiatok termínu ako timestamp.
	 * @param array<int,array<string,mixed>> $day_blocks Blokácie platné pre daný deň.
	 * @return bool True, ak je termín voľný.
	 */
	private function is_free( int $wid, int $t, array $day_blocks ): bool {
		$s = $t;
		$e = $t + $this->duration * 60;

		foreach ( $day_blocks as $b ) {
			if ( $b['resource_id'] && ! in_array( (int) $b['resource_id'], $this->resource_ids, true ) ) {
				continue;
			}
			if ( $b['worker_id'] && (int) $b['worker_id'] !== $wid ) {
				continue;
			}
			if ( $s < $b['_e'] && $e > $b['_s'] ) {
				return false;
			}
		}

		$group = 0;
		foreach ( 0 === $wid ? array() : ( $this->bookings[ $wid ] ?? array() ) as $b ) {
			$bs = $b['_s'] - (int) $b['buffer_before'] * 60;
			$be = $b['_e'] + (int) $b['buffer_after'] * 60;
			if ( ( $s - $this->bb * 60 ) < $be && ( $e + $this->ba * 60 ) > $bs ) {
				if ( $this->capacity > 1 && (int) $b['service_id'] === (int) $this->service['id'] && $b['_s'] === $t ) {
					++$group;
					continue;
				}
				return false;
			}
		}
		if ( $group >= $this->capacity ) {
			return false;
		}

		foreach ( $this->resources as $rid => $qty ) {
			$slots = array();
			foreach ( $this->res_bookings[ $rid ] ?? array() as $b ) {
				// Príprava a upratanie blokujú aj miestnosť / predmet.
				$bs = $b['_s'] - (int) $b['buffer_before'] * 60;
				$be = $b['_e'] + (int) $b['buffer_after'] * 60;
				if ( ( $s - $this->bb * 60 ) < $be && ( $e + $this->ba * 60 ) > $bs ) {
					// Skupinová rezervácia v rovnakom čase zaberá jednu jednotku.
					$slots[ $b['service_id'] . '-' . $b['worker_id'] . '-' . $b['_s'] ] = 1;
				}
			}
			// Pripojiť sa k existujúcemu termínu môže len skupinová služba (kapacita > 1).
			$own         = $this->service['id'] . '-' . $wid . '-' . $t;
			$joins_group = $this->capacity > 1 && isset( $slots[ $own ] );
			if ( count( $slots ) >= $qty && ! $joins_group ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Blokácie (vrátane týždenne opakovaných) platné pre daný deň s vypočítaným začiatkom a koncom.
	 *
	 * @param \DateTimeImmutable $d Začiatok dňa.
	 * @return array<int,array<string,mixed>> Blokácie s kľúčmi `_s` a `_e` (timestampy).
	 */
	private function blocks_for_day( \DateTimeImmutable $d ): array {
		$out       = array();
		$day_start = $d->getTimestamp();
		$day_end   = $d->modify( '+1 day' )->getTimestamp();
		foreach ( $this->blocked as $b ) {
			$bs = Db::ts( $b['start_at'] );
			$be = Db::ts( $b['end_at'] );
			if ( $b['repeat_weekly'] ) {
				$first = Db::dt( $b['start_at'] );
				if ( $first->format( 'N' ) !== $d->format( 'N' ) || $first->getTimestamp() > $day_end ) {
					continue;
				}
				if ( $b['repeat_until'] && $d->format( 'Y-m-d' ) > $b['repeat_until'] ) {
					continue;
				}
				$len = $be - $bs;
				$bs  = self::ts( $d, $first->format( 'H:i' ) );
				$be  = $bs + $len;
			}
			if ( $bs < $day_end && $be > $day_start ) {
				$b['_s'] = $bs;
				$b['_e'] = $be;
				$out[]   = $b;
			}
		}
		return $out;
	}

	/**
	 * Timestamp daného dňa a času 'H:i' (24:00 = polnoc nasledujúceho dňa).
	 *
	 * @param \DateTimeImmutable $d  Začiatok dňa.
	 * @param string             $hm Čas vo formáte H:i.
	 * @return int|null Timestamp alebo null pri neplatnom formáte.
	 */
	private static function ts( \DateTimeImmutable $d, string $hm ): ?int {
		if ( ! preg_match( '/^(\d{1,2}):(\d{2})$/', trim( $hm ), $m ) ) {
			return null;
		}
		$h = (int) $m[1];
		if ( 24 === $h ) {
			return $d->modify( '+1 day' )->getTimestamp();
		}
		return $d->setTime( $h, (int) $m[2] )->getTimestamp();
	}
}
