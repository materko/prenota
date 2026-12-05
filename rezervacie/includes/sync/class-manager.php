<?php
/**
 * Obojsmerná synchronizácia rezervácií s externými kalendármi.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Sync;

use Rezervacie\Booking;
use Rezervacie\Db;
use Rezervacie\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Riadi pripojenia, frontu zápisov do kalendárov a preberanie zmien z kalendárov.
 *
 * Smer von: zmena rezervácie označí jej udalosti ako neaktuálne (dirty) a cron ich zapíše.
 * Smer dnu: cudzie udalosti sa stávajú blokovaným časom; presun alebo zmazanie udalosti
 * rezervácie v kalendári sa (ak je to povolené) prenesie späť na rezerváciu.
 */
class Manager {

	const OPTION = 'rzv_sync';

	/**
	 * Koľkokrát sa skúša zapísať jedna udalosť, kým sa vzdá do ďalšej zmeny rezervácie.
	 */
	const MAX_ATTEMPTS = 8;

	/**
	 * Stavy rezervácie, ktoré majú mať udalosť v kalendári.
	 */
	const PUSH_STATUSES = array( 'pending', 'confirmed', 'completed' );

	/**
	 * Pripojenie, z ktorého sa práve preberá zmena (jeho udalosť netreba zapisovať späť).
	 *
	 * @var int|null
	 */
	private static ?int $source = null;

	/**
	 * Typy pripojení.
	 *
	 * @return array<string,string> Kľúč poskytovateľa => názov.
	 */
	public static function providers(): array {
		return array(
			'google' => __( 'Google Calendar (Gmail)', 'rezervacie' ),
			'caldav' => __( 'CalDAV (Nextcloud, iCloud, Fastmail, SOGo…)', 'rezervacie' ),
			'ics'    => __( 'ICS subscription feed (read-only)', 'rezervacie' ),
		);
	}

	/**
	 * Pripojí hooky rezervácií a cronu.
	 */
	public static function init(): void {
		foreach ( array( 'rezervacie_booking_created', 'rezervacie_booking_updated', 'rezervacie_booking_status', 'rezervacie_booking_paid' ) as $hook ) {
			add_action( $hook, array( self::class, 'on_booking' ), 20, 1 );
		}
		add_action( 'rzv_cron', array( self::class, 'run' ), 20 );
		add_action( 'rezervacie_sync_push', array( self::class, 'on_push' ) );
		Feed::init();
	}

	/**
	 * Globálne nastavenia synchronizácie (prihlasovacie údaje aplikácie Google, tajomstvo odberov).
	 *
	 * @return array{google_client_id:string,google_client_secret:string,feed_secret:string} Nastavenia.
	 */
	public static function options(): array {
		$opt = (array) get_option( self::OPTION, array() );
		$out = array(
			'google_client_id'     => (string) ( $opt['google_client_id'] ?? '' ),
			'google_client_secret' => (string) ( $opt['google_client_secret'] ?? '' ),
			'feed_secret'          => (string) ( $opt['feed_secret'] ?? '' ),
		);
		if ( '' === $out['feed_secret'] ) {
			$out['feed_secret'] = wp_generate_password( 40, false, false );
			update_option( self::OPTION, $out, false );
		}
		return $out;
	}

	/**
	 * Uloží globálne nastavenia synchronizácie.
	 *
	 * @param array<string,string> $changes Meniace sa kľúče.
	 */
	public static function save_options( array $changes ): void {
		update_option( self::OPTION, array_merge( self::options(), $changes ), false );
	}

	/**
	 * Zoznam pripojení.
	 *
	 * @param bool $active_only Len zapnuté pripojenia.
	 * @return array<int,array<string,mixed>> Pripojenia s dekódovaným config.
	 */
	public static function calendars( bool $active_only = false ): array {
		$rows = Db::all( 'calendars', $active_only ? 'active = 1' : '1=1', 'id ASC' );
		return array_map( array( self::class, 'hydrate' ), $rows );
	}

	/**
	 * Jedno pripojenie.
	 *
	 * @param int $id ID pripojenia.
	 * @return array<string,mixed>|null Pripojenie alebo null.
	 */
	public static function get( int $id ): ?array {
		$row = Db::row( 'calendars', $id );
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * Vytvorí alebo upraví pripojenie.
	 *
	 * @param int                 $id   ID pripojenia, 0 pre nové.
	 * @param array<string,mixed> $data Stĺpce; config ako pole.
	 * @return int ID pripojenia.
	 */
	public static function save( int $id, array $data ): int {
		global $wpdb;
		$row = array();
		foreach ( array( 'name', 'provider' ) as $k ) {
			if ( isset( $data[ $k ] ) ) {
				$row[ $k ] = sanitize_text_field( (string) $data[ $k ] );
			}
		}
		foreach ( array( 'do_push', 'do_pull', 'pull_changes', 'details', 'active' ) as $k ) {
			if ( isset( $data[ $k ] ) ) {
				$row[ $k ] = $data[ $k ] ? 1 : 0;
			}
		}
		if ( array_key_exists( 'worker_id', $data ) ) {
			$row['worker_id'] = (int) $data['worker_id'] > 0 ? (int) $data['worker_id'] : null;
		}
		if ( isset( $data['config'] ) ) {
			$row['config'] = wp_json_encode( (array) $data['config'] );
		}
		if ( $id ) {
			$wpdb->update( Db::t( 'calendars' ), $row, array( 'id' => $id ) );
			return $id;
		}
		$wpdb->insert( Db::t( 'calendars' ), $row );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Uloží len nastavenia pripojenia (napr. obnovený token).
	 *
	 * @param int                 $id     ID pripojenia.
	 * @param array<string,mixed> $config Nastavenia.
	 */
	public static function save_config( int $id, array $config ): void {
		global $wpdb;
		$wpdb->update( Db::t( 'calendars' ), array( 'config' => wp_json_encode( $config ) ), array( 'id' => $id ) );
	}

	/**
	 * Zmaže pripojenie, jeho prevzaté blokované časy a väzby na udalosti.
	 *
	 * Udalosti už zapísané v externom kalendári tam zostávajú.
	 *
	 * @param int $id ID pripojenia.
	 */
	public static function remove( int $id ): void {
		global $wpdb;
		$wpdb->delete( Db::t( 'blocked' ), array( 'calendar_id' => $id ) );
		$wpdb->delete( Db::t( 'calendar_events' ), array( 'calendar_id' => $id ) );
		$wpdb->delete( Db::t( 'calendars' ), array( 'id' => $id ) );
	}

	/**
	 * Poskytovateľ pre pripojenie.
	 *
	 * @param array<string,mixed> $calendar Pripojenie.
	 * @return Provider Poskytovateľ.
	 * @throws \RuntimeException Pri neznámom type pripojenia.
	 */
	public static function provider( array $calendar ): Provider {
		switch ( $calendar['provider'] ?? '' ) {
			case 'google':
				return new Google( $calendar );
			case 'caldav':
				return new Caldav( $calendar );
			case 'ics':
				return new Icsurl( $calendar );
		}
		throw new \RuntimeException( __( 'Unknown calendar type.', 'rezervacie' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escapuje sa pri výpise.
	}

	/**
	 * Reakcia na vytvorenie alebo zmenu rezervácie.
	 *
	 * @param mixed $booking Riadok rezervácie z hooku.
	 */
	public static function on_booking( $booking ): void {
		if ( is_array( $booking ) && ! empty( $booking['id'] ) ) {
			self::queue( (int) $booking['id'] );
		}
	}

	/**
	 * Zaradí udalosti rezervácie na zápis do všetkých príslušných kalendárov.
	 *
	 * @param int $booking_id ID rezervácie.
	 */
	public static function queue( int $booking_id ): void {
		global $wpdb;
		$b = Booking::get( $booking_id );
		if ( ! $b ) {
			return;
		}
		$t = Db::t( 'calendar_events' );
		foreach ( self::calendars( true ) as $cal ) {
			if ( self::wanted( $b, $cal ) && self::$source !== (int) $cal['id'] ) {
				$wpdb->query(
					$wpdb->prepare( 'INSERT IGNORE INTO %i (calendar_id, booking_id, dirty) VALUES (%d, %d, 1)', $t, $cal['id'], $booking_id )
				);
			}
		}
		$wpdb->query(
			$wpdb->prepare( 'UPDATE %i SET dirty = 1, attempts = 0 WHERE booking_id = %d AND calendar_id <> %d', $t, $booking_id, (int) self::$source )
		);
		if ( $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE dirty = 1 LIMIT 1', $t ) ) && ! wp_next_scheduled( 'rezervacie_sync_push' ) ) {
			wp_schedule_single_event( time(), 'rezervacie_sync_push' );
		}
	}

	/**
	 * Obsluha jednorazovej cron udalosti po zmene rezervácie.
	 */
	public static function on_push(): void {
		self::push();
	}

	/**
	 * Zapíše čakajúce udalosti do kalendárov.
	 *
	 * @return int Počet úspešne spracovaných udalostí.
	 */
	public static function push(): int {
		global $wpdb;
		$t        = Db::t( 'calendar_events' );
		$rows     = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE dirty = 1 AND attempts < %d ORDER BY id ASC LIMIT 50', $t, self::MAX_ATTEMPTS ),
			ARRAY_A
		);
		$done     = 0;
		$deadline = time() + 25;
		$cals     = array();
		foreach ( $rows ? $rows : array() as $row ) {
			if ( time() > $deadline ) {
				break;
			}
			$cid = (int) $row['calendar_id'];
			if ( ! array_key_exists( $cid, $cals ) ) {
				$cals[ $cid ] = self::get( $cid );
			}
			$cal = $cals[ $cid ];
			if ( ! $cal ) {
				$wpdb->delete( $t, array( 'id' => $row['id'] ) );
				continue;
			}
			$b = Booking::get( (int) $row['booking_id'] );
			try {
				$provider = self::provider( $cal );
				if ( $b && self::wanted( $b, $cal ) ) {
					$remote = $provider->upsert( self::event( $b, $cal ), (string) $row['remote_id'] );
					$wpdb->update(
						$t,
						array(
							'remote_id' => $remote,
							'start_at'  => $b['start_at'],
							'end_at'    => $b['end_at'],
							'dirty'     => 0,
							'attempts'  => 0,
						),
						array( 'id' => $row['id'] )
					);
				} else {
					if ( '' !== (string) $row['remote_id'] && $provider->can_push() ) {
						$provider->delete( (string) $row['remote_id'] );
					}
					$wpdb->delete( $t, array( 'id' => $row['id'] ) );
				}
				++$done;
			} catch ( \RuntimeException $e ) {
				$wpdb->update( $t, array( 'attempts' => (int) $row['attempts'] + 1 ), array( 'id' => $row['id'] ) );
				self::status( $cid, $e->getMessage(), false );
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
	public static function pull( array $cal ): array {
		global $wpdb;
		$cid      = (int) $cal['id'];
		$provider = self::provider( $cal );
		$from     = Db::ts( wp_date( 'Y-m-d' ) . ' 00:00:00' );
		$to       = $from + max( 60, (int) Settings::get( 'days_ahead', 30 ) + 7 ) * DAY_IN_SECONDS;
		$events   = $provider->list_events( $from, $to );
		$stats    = array(
			'blocks'    => 0,
			'moved'     => 0,
			'cancelled' => 0,
		);

		$by_remote  = array();
		$by_booking = array();
		$maps       = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE calendar_id = %d', Db::t( 'calendar_events' ), $cid ), ARRAY_A );
		foreach ( $maps ? $maps : array() as $m ) {
			$by_booking[ (int) $m['booking_id'] ] = $m;
			if ( '' !== (string) $m['remote_id'] ) {
				$by_remote[ $m['remote_id'] ] = $m;
			}
		}
		$blocks = array();
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE calendar_id = %d', Db::t( 'blocked' ), $cid ), ARRAY_A );
		foreach ( $rows ? $rows : array() as $r ) {
			$blocks[ $r['remote_id'] ] = $r;
		}

		$seen_maps   = array();
		$seen_blocks = array();
		$deleted     = array();
		foreach ( $events as $e ) {
			$map = $by_remote[ $e['id'] ] ?? null;
			if ( ! $map && $e['booking_id'] > 0 && self::is_own( $e ) ) {
				$map = $by_booking[ $e['booking_id'] ] ?? null;
				if ( ! $map ) {
					continue; // Naša udalosť bez väzby (napr. vlastný odber .ics) – nikdy z nej nerobíme blokovaný čas.
				}
			}
			if ( $map ) {
				$seen_maps[ (int) $map['id'] ] = true;
				if ( $e['cancelled'] ) {
					$deleted[] = $map;
				} elseif ( ! $map['dirty'] && ! $e['all_day'] && null !== $map['start_at']
					&& ( Db::ts( $map['start_at'] ) !== $e['start'] || Db::ts( $map['end_at'] ) !== $e['end'] ) ) {
					$stats['moved'] += self::remote_moved( $cal, $map, $e ) ? 1 : 0;
				}
				continue;
			}
			if ( ! $cal['do_pull'] || $e['cancelled'] || ! $e['busy'] || $e['end'] <= $e['start'] ) {
				continue;
			}
			$key                 = md5( $e['id'] . '#' . $e['occ'] );
			$seen_blocks[ $key ] = true;
			$block               = array(
				'worker_id'     => $cal['worker_id'] ? (int) $cal['worker_id'] : null,
				'start_at'      => Db::fmt( $e['start'] ),
				'end_at'        => Db::fmt( $e['end'] ),
				'repeat_weekly' => 0,
				'note'          => mb_substr( $cal['name'] . ': ' . ( '' !== $e['summary'] ? $e['summary'] : __( 'Busy', 'rezervacie' ) ), 0, 250 ),
				'calendar_id'   => $cid,
				'remote_id'     => $key,
			);
			$old                 = $blocks[ $key ] ?? null;
			if ( ! $old ) {
				$wpdb->insert( Db::t( 'blocked' ), $block );
				++$stats['blocks'];
			} elseif ( $old['start_at'] !== $block['start_at'] || $old['end_at'] !== $block['end_at'] || $old['note'] !== $block['note']
				|| (int) $old['worker_id'] !== (int) $block['worker_id'] ) {
				$wpdb->update( Db::t( 'blocked' ), $block, array( 'id' => $old['id'] ) );
				++$stats['blocks'];
			}
		}
		foreach ( $blocks as $key => $old ) {
			if ( ! isset( $seen_blocks[ $key ] ) ) {
				$wpdb->delete( Db::t( 'blocked' ), array( 'id' => $old['id'] ) );
				++$stats['blocks'];
			}
		}

		// Udalosti rezervácií, ktoré v okne chýbajú – zmazanie musí kalendár výslovne potvrdiť.
		$in_window = 0;
		foreach ( $by_remote as $m ) {
			if ( null === $m['start_at'] || Db::ts( $m['start_at'] ) < $from || Db::ts( $m['start_at'] ) >= $to ) {
				continue;
			}
			++$in_window;
			if ( ! isset( $seen_maps[ (int) $m['id'] ] ) && ! $m['dirty'] && $provider->can_push() && ! $provider->exists( $m['remote_id'] ) ) {
				$deleted[] = $m;
			}
		}
		if ( count( $deleted ) > 5 && count( $deleted ) * 2 > $in_window ) {
			throw new \RuntimeException(
				esc_html(
					sprintf(
						/* translators: %1$d: number of missing booking events, %2$d: number of booking events checked. */
						__( 'Suspiciously many booking events are missing from the calendar (%1$d of %2$d) – changes were not pulled. Check the calendar.', 'rezervacie' ),
						count( $deleted ),
						$in_window
					)
				)
			);
		}
		foreach ( $deleted as $m ) {
			$stats['cancelled'] += self::remote_deleted( $cal, $m ) ? 1 : 0;
		}
		return $stats;
	}

	/**
	 * Pravidelná synchronizácia: zápis čakajúcich udalostí a prevzatie zmien zo všetkých kalendárov.
	 */
	public static function run(): void {
		$cache = \Rezervacie\Bridge\Wp::kernel()->cache();
		if ( $cache->get( 'rzv_sync_lock' ) ) {
			return;
		}
		$cache->set( 'rzv_sync_lock', 1, 5 * MINUTE_IN_SECONDS );
		try {
			self::push();
			foreach ( self::calendars( true ) as $cal ) {
				self::sync( $cal );
			}
			self::push();
		} finally {
			$cache->delete( 'rzv_sync_lock' );
		}
	}

	/**
	 * Prevezme zmeny z jedného kalendára a zapíše výsledok do jeho stavu.
	 *
	 * @param array<string,mixed> $cal Pripojenie.
	 * @return string Správa o výsledku pre správcu.
	 */
	public static function sync( array $cal ): string {
		if ( ! $cal['do_pull'] && ! ( $cal['do_push'] && $cal['pull_changes'] ) ) {
			self::status( (int) $cal['id'], '', true );
			return __( 'This calendar is write-only – nothing to pull.', 'rezervacie' );
		}
		try {
			$s = self::pull( $cal );
			self::status( (int) $cal['id'], '', true );
			return sprintf(
				/* translators: %1$d: number of blocked times, %2$d: number of moved bookings, %3$d: number of cancelled bookings. */
				__( 'Done: %1$d blocked times, %2$d moved bookings, %3$d cancelled bookings.', 'rezervacie' ),
				$s['blocks'],
				$s['moved'],
				$s['cancelled']
			);
		} catch ( \RuntimeException $e ) {
			self::status( (int) $cal['id'], $e->getMessage(), false );
			/* translators: %s: error message. */
			return sprintf( __( 'Error: %s', 'rezervacie' ), $e->getMessage() );
		}
	}

	/**
	 * Tajná adresa odberu .ics pre pracovníka alebo celú prevádzku.
	 *
	 * @param int $worker_id ID pracovníka, 0 = všetky rezervácie.
	 * @return string URL odberu.
	 */
	public static function feed_url( int $worker_id ): string {
		return add_query_arg( 'rzv_ical', $worker_id . '-' . self::feed_token( $worker_id ), home_url( '/' ) );
	}

	/**
	 * Token odberu odvodený z tajomstva.
	 *
	 * @param int $worker_id ID pracovníka, 0 = všetky rezervácie.
	 * @return string 32 hexadecimálnych znakov.
	 */
	public static function feed_token( int $worker_id ): string {
		return substr( hash_hmac( 'sha256', 'feed:' . $worker_id, self::options()['feed_secret'] ), 0, 32 );
	}

	/**
	 * Udalosť kalendára pre rezerváciu.
	 *
	 * @param array<string,mixed> $b   Rezervácia.
	 * @param array<string,mixed> $cal Pripojenie (rozhoduje o zobrazení údajov zákazníka), prázdne pole = všetky údaje.
	 * @return array<string,mixed> Udalosť: uid, start, end, summary, description, location, tentative, booking_id.
	 */
	public static function event( array $b, array $cal = array() ): array {
		$details = ! $cal || ! empty( $cal['details'] );
		$summary = (string) $b['service_name'];
		$lines   = array();
		if ( $details ) {
			$summary .= ' – ' . $b['customer_name'];
			/* translators: %s: customer name. */
			$lines[] = sprintf( __( 'Customer: %s', 'rezervacie' ), $b['customer_name'] );
			if ( $b['phone'] ) {
				/* translators: %s: customer phone number. */
				$lines[] = sprintf( __( 'Phone: %s', 'rezervacie' ), $b['phone'] );
			}
			if ( $b['email'] ) {
				/* translators: %s: customer email address. */
				$lines[] = sprintf( __( 'Email: %s', 'rezervacie' ), $b['email'] );
			}
			if ( $b['addons_list'] ) {
				/* translators: %s: comma-separated list of add-on names. */
				$lines[] = sprintf( __( 'Add-ons: %s', 'rezervacie' ), implode( ', ', array_column( $b['addons_list'], 'name' ) ) );
			}
			if ( $b['note'] ) {
				/* translators: %s: booking note. */
				$lines[] = sprintf( __( 'Note: %s', 'rezervacie' ), $b['note'] );
			}
		}
		if ( $b['worker_name'] ) {
			/* translators: %s: staff member name. */
			$lines[] = sprintf( __( 'Staff member: %s', 'rezervacie' ), $b['worker_name'] );
		}
		/* translators: %s: booking status label. */
		$lines[] = sprintf( __( 'Status: %s', 'rezervacie' ), $b['status_label'] );
		/* translators: %1$d: booking ID, %2$s: business name. */
		$lines[] = sprintf( __( 'Booking #%1$d – %2$s', 'rezervacie' ), $b['id'], Settings::get( 'business_name', get_bloginfo( 'name' ) ) );
		return array(
			'uid'         => 'rzv-' . $b['id'] . '-' . self::site_tag(),
			'start'       => Db::ts( $b['start_at'] ),
			'end'         => Db::ts( $b['end_at'] ),
			'summary'     => $summary,
			'description' => implode( "\n", $lines ),
			'location'    => '',
			'tentative'   => 'pending' === $b['status'],
			'booking_id'  => (int) $b['id'],
		);
	}

	/**
	 * Značka tohto webu v UID udalostí (odlíši udalosti iných inštalácií pluginu).
	 *
	 * @return string Napr. a1b2c3d4@example.sk.
	 */
	public static function site_tag(): string {
		return substr( md5( home_url() ), 0, 8 ) . '@' . (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/**
	 * Či má rezervácia mať udalosť v danom kalendári.
	 *
	 * @param array<string,mixed> $b   Rezervácia.
	 * @param array<string,mixed> $cal Pripojenie.
	 * @return bool True, ak sa má udalosť zapísať.
	 */
	private static function wanted( array $b, array $cal ): bool {
		return $cal['active'] && $cal['do_push'] && 'ics' !== $cal['provider']
			&& in_array( $b['status'], self::PUSH_STATUSES, true )
			&& ( ! $cal['worker_id'] || (int) $cal['worker_id'] === (int) $b['worker_id'] );
	}

	/**
	 * Či udalosť s číslom rezervácie pochádza z tohto webu.
	 *
	 * @param array<string,mixed> $e Udalosť z kalendára.
	 * @return bool True pre vlastnú udalosť.
	 */
	private static function is_own( array $e ): bool {
		return ! isset( $e['uid'] ) || false !== strpos( (string) $e['uid'], self::site_tag() );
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
	private static function remote_moved( array $cal, array $map, array $e ): bool {
		global $wpdb;
		$t = Db::t( 'calendar_events' );
		$b = Booking::get( (int) $map['booking_id'] );
		if ( ! $b || ! in_array( $b['status'], array( 'pending', 'confirmed' ), true ) ) {
			return false;
		}
		if ( ! $cal['pull_changes'] ) {
			// Kalendár je len zrkadlo – udalosť vrátime na termín rezervácie.
			$wpdb->update( $t, array( 'dirty' => 1 ), array( 'id' => $map['id'] ) );
			return false;
		}
		$start        = Db::fmt( $e['start'] );
		$end          = Db::fmt( $e['end'] );
		self::$source = (int) $cal['id'];
		try {
			if ( $start !== $b['start_at'] ) {
				$res = Booking::update(
					(int) $b['id'],
					array(
						'date'   => substr( $start, 0, 10 ),
						'time'   => substr( $start, 11, 5 ),
						'end_at' => $end,
						'force'  => 1,
						'notify' => 1,
					)
				);
				if ( is_wp_error( $res ) ) {
					throw new \RuntimeException(
						esc_html(
							sprintf(
								/* translators: %1$d: booking ID, %2$s: error message. */
								__( 'Moving booking #%1$d failed: %2$s', 'rezervacie' ),
								$b['id'],
								$res->get_error_message()
							)
						)
					);
				}
			} else {
				$wpdb->update(
					Db::t( 'bookings' ),
					array(
						'end_at'     => $end,
						'updated_at' => Db::now(),
					),
					array( 'id' => $b['id'] )
				);
				self::queue( (int) $b['id'] );
			}
			$wpdb->update(
				$t,
				array(
					'start_at' => $start,
					'end_at'   => $end,
					'dirty'    => 0,
				),
				array( 'id' => $map['id'] )
			);
		} finally {
			self::$source = null;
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
	private static function remote_deleted( array $cal, array $map ): bool {
		global $wpdb;
		$t = Db::t( 'calendar_events' );
		$b = Booking::get( (int) $map['booking_id'] );
		if ( ! $b || ! in_array( $b['status'], array( 'pending', 'confirmed' ), true ) || Db::ts( $b['start_at'] ) < time() ) {
			$wpdb->delete( $t, array( 'id' => $map['id'] ) );
			return false;
		}
		if ( ! $cal['pull_changes'] ) {
			// Kalendár je len zrkadlo – udalosť vytvoríme znova.
			$wpdb->update(
				$t,
				array(
					'remote_id' => null,
					'dirty'     => 1,
					'attempts'  => 0,
				),
				array( 'id' => $map['id'] )
			);
			return false;
		}
		$wpdb->delete( $t, array( 'id' => $map['id'] ) );
		self::$source = (int) $cal['id'];
		try {
			$res = Booking::set_status( (int) $b['id'], 'cancelled', true );
		} finally {
			self::$source = null;
		}
		return ! is_wp_error( $res );
	}

	/**
	 * Zapíše stav poslednej synchronizácie pripojenia.
	 *
	 * @param int    $id     ID pripojenia.
	 * @param string $error  Chybová správa alebo prázdny reťazec.
	 * @param bool   $synced Či prebehlo celé preberanie (aktualizuje čas poslednej synchronizácie).
	 */
	private static function status( int $id, string $error, bool $synced ): void {
		global $wpdb;
		$row = array( 'last_error' => '' !== $error ? mb_substr( $error, 0, 500 ) : null );
		if ( $synced ) {
			$row['last_sync'] = Db::now();
		}
		$wpdb->update( Db::t( 'calendars' ), $row, array( 'id' => $id ) );
	}

	/**
	 * Doplní riadok pripojenia o dekódované nastavenia.
	 *
	 * @param array<string,mixed> $row Riadok tabuľky calendars.
	 * @return array<string,mixed> Pripojenie s poľom config.
	 */
	private static function hydrate( array $row ): array {
		$config        = json_decode( (string) ( $row['config'] ?? '' ), true );
		$row['config'] = is_array( $config ) ? $config : array();
		foreach ( array( 'do_push', 'do_pull', 'pull_changes', 'details', 'active' ) as $k ) {
			$row[ $k ] = (int) $row[ $k ];
		}
		return $row;
	}
}
