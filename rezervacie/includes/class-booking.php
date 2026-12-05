<?php
/**
 * Rezervácie – vytváranie, úprava, zmena stavu a načítanie.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Model rezervácie: vytvorenie s kontrolou termínu, úpravy, stavy a dotazy.
 */
class Booking {

	/**
	 * Popisy hodnôt (STATUSES) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function statuses(): array {
		return array(
			'awaiting_payment' => __( 'Awaiting payment', 'rezervacie' ),
			'pending'          => __( 'Awaiting confirmation', 'rezervacie' ),
			'confirmed'        => __( 'Confirmed', 'rezervacie' ),
			'completed'        => __( 'Completed', 'rezervacie' ),
			'no_show'          => __( 'No-show', 'rezervacie' ),
			'cancelled'        => _x( 'Cancelled', 'booking status', 'rezervacie' ),
		);
	}

	/**
	 * Vytvorí rezerváciu.
	 *
	 * $d: service_id, worker_id (0 = ktokoľvek), date (Y-m-d), time (H:i), addons[], answers{field_id:val},
	 *     first_name, last_name, email, phone, note, [status, internal_note, price, force] (admin).
	 *
	 * @param array<string,mixed> $d     Vstupné údaje rezervácie.
	 * @param bool                $admin Či ide o vytvorenie z administrácie (bez obmedzení online rezervácie).
	 * @return array<string,mixed>|\WP_Error Riadok rezervácie alebo chyba.
	 */
	public static function create( array $d, bool $admin = false ) {
		global $wpdb;

		$service_id = (int) ( $d['service_id'] ?? 0 );
		$worker_id  = (int) ( $d['worker_id'] ?? 0 );
		$date       = (string) ( $d['date'] ?? '' );
		$time       = (string) ( $d['time'] ?? '' );
		$addons     = array_map( 'intval', (array) ( $d['addons'] ?? array() ) );

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! preg_match( '/^\d{2}:\d{2}$/', $time ) ) {
			return new \WP_Error( 'rzv_input', __( 'Invalid date or time.', 'rezervacie' ) );
		}

		$customer = Customers::validate( $d, $admin );
		if ( is_wp_error( $customer ) ) {
			return $customer;
		}
		if ( ! $admin && ! empty( $customer['id'] ) && ! empty( $customer['blocked'] ) ) {
			return new \WP_Error( 'rzv_blocked', __( 'Online booking is not possible. Please contact us by phone.', 'rezervacie' ) );
		}

		$answers = Fields::validate( $service_id, (array) ( $d['answers'] ?? array() ), $admin );
		if ( is_wp_error( $answers ) ) {
			return $answers;
		}

		$slots = Slots::make( $service_id, $addons, $worker_id, 0, $admin );
		if ( ! $slots || ! $slots->worker_ids() ) {
			return new \WP_Error( 'rzv_input', __( 'This service is not available.', 'rezervacie' ) );
		}

		$lock = 'rzv_book_' . $wpdb->prefix;
		$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) );
		try {
			$slots->load( $date, $date );
			$start_at = $date . ' ' . $time . ':00';

			// Pracovník 0 = prenájom bez pracovníka, null = nič voľné.
			$ids        = $slots->worker_ids();
			$candidates = $worker_id && in_array( $worker_id, $ids, true ) ? array( $worker_id ) : $ids;
			if ( $admin && ! empty( $d['force'] ) ) {
				$chosen = $candidates[0] ?? null;
			} elseif ( $admin ) {
				$chosen = null;
				foreach ( $candidates as $wid ) {
					if ( $slots->check( $wid, $start_at, true ) ) {
						$chosen = $wid;
						break;
					}
				}
			} else {
				$free   = $slots->day( $date )[ $time ] ?? array();
				$chosen = $free ? $free[0] : null;
			}
			if ( null === $chosen ) {
				return new \WP_Error( 'rzv_taken', __( 'This time slot is no longer available. Please choose another time.', 'rezervacie' ) );
			}

			$service    = Db::row( 'services', $service_id );
			$addon_rows = self::addon_rows( $service_id, $addons );
			$codes      = array_filter( array_merge( (array) ( $d['codes'] ?? array() ), array( (string) ( $d['code'] ?? '' ) ) ) );
			$quote      = Pricing::quote( $service_id, $addons, $codes, (string) ( $customer['email'] ?? '' ), $admin );
			if ( is_wp_error( $quote ) ) {
				return $quote;
			}
			$price = $quote['base'];
			if ( $admin && isset( $d['price'] ) && '' !== $d['price'] ) {
				$price = (float) $d['price'];
			}

			$start_ts = Db::ts( $start_at );
			$end_at   = Db::fmt( $start_ts + $slots->duration() * 60 );

			$customer_id = Customers::upsert( $customer );

			$status = $service['auto_confirm'] ? 'confirmed' : 'pending';
			if ( $admin && ! empty( $d['status'] ) && isset( self::statuses()[ $d['status'] ] ) ) {
				$status = $d['status'];
			}
			$expires = null;
			if ( ! $admin && $quote['online_required'] && $quote['pay_online'] > 0 ) {
				$status  = 'awaiting_payment';
				$expires = Db::fmt( time() + max( 10, (int) Settings::get( 'payment_timeout', 30 ) ) * 60 );
			}

			$now = Db::now();
			$row = array(
				'token'          => self::token(),
				'customer_id'    => $customer_id,
				'service_id'     => $service_id,
				'worker_id'      => $chosen,
				'start_at'       => $start_at,
				'end_at'         => $end_at,
				'status'         => $status,
				'price'          => $price,
				'discount'       => $quote['discount'],
				'coupon_code'    => $quote['coupon'],
				'loyalty_level'  => $quote['loyalty_level'],
				'voucher_id'     => $quote['voucher']['id'] ?? null,
				'voucher_amount' => $quote['voucher_amount'],
				'pay_online'     => $quote['pay_online'],
				'expires_at'     => $expires,
				'addons'         => wp_json_encode( $addon_rows ),
				'answers'        => wp_json_encode( $answers ),
				'note'           => sanitize_textarea_field( $d['note'] ?? '' ),
				'internal_note'  => $admin ? sanitize_textarea_field( $d['internal_note'] ?? '' ) : '',
				'source'         => $admin ? 'admin' : 'web',
				'created_at'     => $now,
				'updated_at'     => $now,
			);
			$row = apply_filters( 'rezervacie_booking_before_insert', $row, $d, $admin );
			if ( is_wp_error( $row ) ) {
				return $row;
			}
			$wpdb->insert( Db::t( 'bookings' ), $row );
			$id = (int) $wpdb->insert_id;
			if ( $id ) {
				Pricing::commit( array( 'id' => $id ), $quote );
			}
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}

		if ( ! $id ) {
			return new \WP_Error( 'rzv_db', __( 'The booking could not be saved.', 'rezervacie' ) );
		}
		$booking = self::get( $id );
		do_action( 'rezervacie_booking_created', $booking, $d, $admin );
		if ( 'awaiting_payment' === $status ) {
			return $booking; // E-maily sa pošlú po zaplatení.
		}
		if ( ! $admin || ! empty( $d['notify'] ) ) {
			Mailer::booking( $booking, 'confirmed' === $status ? 'confirmed' : 'pending' );
		}
		if ( ! $admin ) {
			Mailer::admin_new( $booking );
		}
		return $booking;
	}

	/**
	 * Admin úprava (presun termínu, pracovník, cena, poznámky, stav).
	 *
	 * @param int                 $id ID rezervácie.
	 * @param array<string,mixed> $d  Meniteľné polia rezervácie.
	 * @return array<string,mixed>|\WP_Error Upravená rezervácia alebo chyba.
	 */
	public static function update( int $id, array $d ) {
		global $wpdb;
		$b = self::get( $id );
		if ( ! $b ) {
			return new \WP_Error( 'rzv_404', __( 'Booking not found.', 'rezervacie' ) );
		}
		$upd   = array();
		$moved = false;

		$service_id = isset( $d['service_id'] ) ? (int) $d['service_id'] : (int) $b['service_id'];
		$worker_id  = isset( $d['worker_id'] ) ? (int) $d['worker_id'] : (int) $b['worker_id'];
		$date       = $d['date'] ?? substr( $b['start_at'], 0, 10 );
		$time       = $d['time'] ?? substr( $b['start_at'], 11, 5 );
		$start_at   = $date . ' ' . $time . ':00';
		$addons     = isset( $d['addons'] ) ? array_map( 'intval', (array) $d['addons'] ) : array_map( 'intval', array_column( $b['addons_list'], 'id' ) );

		if ( $service_id !== (int) $b['service_id'] || $worker_id !== (int) $b['worker_id'] || $start_at !== $b['start_at'] || isset( $d['addons'] ) ) {
			$slots = Slots::make( $service_id, $addons, $worker_id, $id, true );
			if ( ! $slots ) {
				return new \WP_Error( 'rzv_input', __( 'Invalid service.', 'rezervacie' ) );
			}
			$slots->load( $date, $date );
			if ( empty( $d['force'] ) && ! $slots->check( $worker_id, $start_at, true ) ) {
				return new \WP_Error( 'rzv_taken', __( 'The time slot conflicts with another booking or block.', 'rezervacie' ) );
			}
			$upd['service_id'] = $service_id;
			$upd['worker_id']  = $worker_id;
			$upd['start_at']   = $start_at;
			$upd['end_at']     = isset( $d['end_at'] ) ? $d['end_at'] : Db::fmt( Db::ts( $start_at ) + $slots->duration() * 60 );
			$upd['addons']     = wp_json_encode( self::addon_rows( $service_id, $addons ) );
			$moved             = $start_at !== $b['start_at'];
			if ( $moved ) {
				$upd['reminder_sent'] = 0;
			}
		}
		foreach ( array( 'price', 'paid', 'discount' ) as $k ) {
			if ( isset( $d[ $k ] ) && '' !== $d[ $k ] ) {
				$upd[ $k ] = (float) $d[ $k ];
			}
		}
		foreach ( array( 'note', 'internal_note' ) as $k ) {
			if ( isset( $d[ $k ] ) ) {
				$upd[ $k ] = sanitize_textarea_field( $d[ $k ] );
			}
		}
		if ( $upd ) {
			$upd['updated_at'] = Db::now();
			$wpdb->update( Db::t( 'bookings' ), $upd, array( 'id' => $id ) );
		}
		if ( ! empty( $d['status'] ) && $d['status'] !== $b['status'] ) {
			self::set_status( $id, $d['status'], ! empty( $d['notify'] ) );
		} elseif ( $moved && ! empty( $d['notify'] ) ) {
			Mailer::booking( self::get( $id ), 'changed' );
		}
		if ( $moved ) {
			Waitlist::on_slot_freed( $b );
		}
		do_action( 'rezervacie_booking_updated', self::get( $id ), $b );
		return self::get( $id );
	}

	/**
	 * Zmení stav rezervácie, vyrieši kódy a poukážky, odošle e-mail a uvoľní termín čakateľom.
	 *
	 * @param int    $id     ID rezervácie.
	 * @param string $status Nový stav (kľúč z self::statuses()).
	 * @param bool   $notify Či poslať zákazníkovi e-mail.
	 * @return array<string,mixed>|\WP_Error Rezervácia po zmene alebo chyba.
	 */
	public static function set_status( int $id, string $status, bool $notify = true ) {
		global $wpdb;
		$b = self::get( $id );
		if ( ! $b || ! isset( self::statuses()[ $status ] ) ) {
			return new \WP_Error( 'rzv_input', __( 'Invalid status.', 'rezervacie' ) );
		}
		if ( $b['status'] === $status ) {
			return $b;
		}
		$wpdb->update(
			Db::t( 'bookings' ),
			array(
				'status'     => $status,
				'updated_at' => Db::now(),
			),
			array( 'id' => $id )
		);
		if ( 'cancelled' === $status ) {
			Pricing::release( $b );
			$wpdb->update(
				Db::t( 'payments' ),
				array( 'status' => 'cancelled' ),
				array(
					'booking_id' => $id,
					'status'     => 'pending',
				)
			);
		} elseif ( 'cancelled' === $b['status'] ) {
			// Obnovenie zrušenej rezervácie – znovu započítať kód / poukážku.
			if ( $b['coupon_code'] ) {
				Coupons::count_use( $b['coupon_code'] );
			}
			if ( $b['voucher_id'] && (float) $b['voucher_amount'] > 0 ) {
				$v = Vouchers::get( (int) $b['voucher_id'] );
				// translators: %d: booking ID.
				Vouchers::redeem( (int) $b['voucher_id'], $id, (float) $b['voucher_amount'], $v && 'value' !== $v['kind'] ? 1 : 0, sprintf( __( 'Booking #%d restored', 'rezervacie' ), $id ) );
			}
		}
		$nb = self::get( $id );
		do_action( 'rezervacie_booking_status', $nb, $b['status'] );
		if ( $notify && in_array( $status, array( 'confirmed', 'cancelled' ), true ) && 'awaiting_payment' !== $b['status'] ) {
			Mailer::booking( $nb, $status );
		}
		if ( 'cancelled' === $status ) {
			Waitlist::on_slot_freed( $b );
		}
		return $nb;
	}

	/**
	 * Zrušenie zákazníkom cez odkaz z e-mailu.
	 *
	 * @param string $token Token rezervácie z odkazu.
	 * @return array<string,mixed>|\WP_Error Zrušená rezervácia alebo chyba.
	 */
	public static function cancel_by_customer( string $token ) {
		$b = self::by_token( $token );
		if ( ! $b ) {
			return new \WP_Error( 'rzv_404', __( 'Booking not found.', 'rezervacie' ) );
		}
		$can = self::can_customer_cancel( $b );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$nb = self::set_status( (int) $b['id'], 'cancelled', true );
		Mailer::admin_cancelled( $nb );
		return $nb;
	}

	/**
	 * Zistí, či môže zákazník rezerváciu ešte sám zrušiť (stav, nastavenie, lehota).
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 * @return true|\WP_Error True, ak je zrušenie možné, inak chyba s dôvodom.
	 */
	public static function can_customer_cancel( array $b ) {
		if ( ! in_array( $b['status'], array( 'pending', 'confirmed', 'awaiting_payment' ), true ) ) {
			return new \WP_Error( 'rzv_state', __( 'This booking can no longer be cancelled.', 'rezervacie' ) );
		}
		if ( ! Settings::get( 'cancel_allowed' ) ) {
			return new \WP_Error( 'rzv_state', __( 'Online cancellation is not allowed. Please contact us.', 'rezervacie' ) );
		}
		$limit = (float) Settings::get( 'cancel_hours_before', 0 ) * HOUR_IN_SECONDS;
		if ( Db::ts( $b['start_at'] ) - time() < $limit ) {
			// translators: %s: number of hours before the appointment.
			return new \WP_Error( 'rzv_late', sprintf( __( 'You can cancel the booking at most %s hours before the appointment. Please contact us.', 'rezervacie' ), Settings::get( 'cancel_hours_before' ) ) );
		}
		return true;
	}

	/**
	 * Načíta rezerváciu podľa ID aj s údajmi zákazníka, služby a pracovníka.
	 *
	 * @param int $id ID rezervácie.
	 * @return array<string,mixed>|null Rezervácia alebo null.
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( self::select_sql() . ' WHERE b.id = %d', ...self::select_args( array( $id ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- select_sql() vracia konštantný SQL text so zástupnými znakmi, hodnoty idú cez prepare().
		return $r ? self::hydrate( $r ) : null;
	}

	/**
	 * Načíta rezerváciu podľa verejného tokenu (po overení formátu tokenu).
	 *
	 * @param string $token Token rezervácie.
	 * @return array<string,mixed>|null Rezervácia alebo null.
	 */
	public static function by_token( string $token ): ?array {
		global $wpdb;
		if ( ! preg_match( '/^[a-zA-Z0-9]{20,64}$/', $token ) ) {
			return null;
		}
		$r = $wpdb->get_row( $wpdb->prepare( self::select_sql() . ' WHERE b.token = %s', ...self::select_args( array( $token ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- select_sql() vracia konštantný SQL text so zástupnými znakmi, hodnoty idú cez prepare().
		return $r ? self::hydrate( $r ) : null;
	}

	/**
	 * Zoznam s filtrami: from, to (Y-m-d), status, worker_id, service_id, customer_id, q, limit, offset.
	 *
	 * @param array<string,mixed> $f Filtre zoznamu.
	 * @return array<int,array<string,mixed>> Zoznam rezervácií.
	 */
	public static function query( array $f = array() ): array {
		global $wpdb;
		[$where, $args] = self::where( $f );
		$sql            = self::select_sql() . " WHERE $where ORDER BY b.start_at " . ( 'DESC' === ( $f['order'] ?? 'ASC' ) ? 'DESC' : 'ASC' );
		$args           = array_merge( self::select_args(), $args );
		if ( ! empty( $f['limit'] ) ) {
			$sql   .= ' LIMIT %d OFFSET %d';
			$args[] = (int) $f['limit'];
			$args[] = (int) ( $f['offset'] ?? 0 );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WHERE je poskladané len z doslovných fragmentov so zástupnými znakmi, smer radenia je z whitelistu, hodnoty idú cez prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A ) ?: array();
		return array_map( array( self::class, 'hydrate' ), $rows );
	}

	/**
	 * Spočíta rezervácie podľa rovnakých filtrov ako query().
	 *
	 * @param array<string,mixed> $f Filtre zoznamu.
	 * @return int Počet rezervácií.
	 */
	public static function count( array $f = array() ): int {
		global $wpdb;
		[$where, $args] = self::where( $f );
		$sql            = "SELECT COUNT(*) FROM %i b LEFT JOIN %i c ON c.id = b.customer_id WHERE $where";
		$args           = array_merge( array( Db::t( 'bookings' ), Db::t( 'customers' ) ), $args );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WHERE je poskladané len z doslovných fragmentov so zástupnými znakmi, hodnoty idú cez prepare().
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, ...$args ) );
	}

	/**
	 * Poskladá podmienku WHERE a hodnoty zástupných znakov z filtrov.
	 *
	 * @param array<string,mixed> $f Filtre zoznamu.
	 * @return array{0:string,1:array<int,mixed>} Reťazec podmienky a pole hodnôt pre prepare().
	 */
	private static function where( array $f ): array {
		global $wpdb;
		$w = array( '1=1' );
		$a = array();
		if ( ! empty( $f['from'] ) ) {
			$w[] = 'b.start_at >= %s';
			$a[] = $f['from'] . ' 00:00:00';
		}
		if ( ! empty( $f['to'] ) ) {
			$w[] = 'b.start_at < %s';
			$a[] = Db::dt( $f['to'] )->modify( '+1 day' )->format( 'Y-m-d' ) . ' 00:00:00';
		}
		if ( ! empty( $f['status'] ) ) {
			$st = array_values( array_intersect( (array) $f['status'], array_keys( self::statuses() ) ) );
			if ( $st ) {
				$w[] = 'b.status IN (' . implode( ',', array_fill( 0, count( $st ), '%s' ) ) . ')';
				array_push( $a, ...$st );
			}
		}
		foreach ( array( 'worker_id', 'service_id', 'customer_id' ) as $k ) {
			if ( ! empty( $f[ $k ] ) ) {
				$w[] = "b.$k = %d";
				$a[] = (int) $f[ $k ];
			}
		}
		if ( ! empty( $f['q'] ) ) {
			$like = '%' . $wpdb->esc_like( $f['q'] ) . '%';
			$w[]  = '(c.first_name LIKE %s OR c.last_name LIKE %s OR c.email LIKE %s OR c.phone LIKE %s OR CONCAT(c.first_name, " ", c.last_name) LIKE %s)';
			array_push( $a, $like, $like, $like, $like, $like );
		}
		return array( implode( ' AND ', $w ), $a );
	}

	/**
	 * Základný SELECT rezervácie s JOIN na zákazníka, službu a pracovníka (názvy tabuliek ako %i).
	 *
	 * @return string SQL so štyrmi zástupnými znakmi %i; hodnoty vráti select_args().
	 */
	private static function select_sql(): string {
		return 'SELECT b.*, c.first_name, c.last_name, c.email, c.phone, c.locale, s.name AS service_name, s.color AS service_color,
                w.name AS worker_name, w.color AS worker_color
                FROM %i b
                LEFT JOIN %i c ON c.id = b.customer_id
                LEFT JOIN %i s ON s.id = b.service_id
                LEFT JOIN %i w ON w.id = b.worker_id';
	}

	/**
	 * Hodnoty pre zástupné znaky %i v select_sql() doplnené o ďalšie argumenty.
	 *
	 * @param array<int,mixed> $extra Ďalšie hodnoty, ktoré nasledujú za názvami tabuliek.
	 * @return array<int,mixed> Argumenty pre $wpdb->prepare().
	 */
	private static function select_args( array $extra = array() ): array {
		return array_merge(
			array( Db::t( 'bookings' ), Db::t( 'customers' ), Db::t( 'services' ), Db::t( 'workers' ) ),
			$extra
		);
	}

	/**
	 * Doplní do riadku rezervácie dekódované prílohy, odpovede, meno zákazníka a popis stavu.
	 *
	 * @param array<string,mixed> $r Surový riadok z databázy.
	 * @return array<string,mixed> Riadok s odvodenými poliami.
	 */
	private static function hydrate( array $r ): array {
		$r['addons_list']   = json_decode( $r['addons'] ?: '[]', true ) ?: array();
		$r['answers_list']  = json_decode( $r['answers'] ?: '[]', true ) ?: array();
		$r['customer_name'] = trim( $r['first_name'] . ' ' . $r['last_name'] );
		$r['status_label']  = self::statuses()[ $r['status'] ] ?? $r['status'];
		return $r;
	}

	/**
	 * Riadky doplnkových služieb (id, názov, cena, trvanie) povolené pre danú službu.
	 *
	 * @param int   $service_id ID služby.
	 * @param int[] $ids        Vybrané ID doplnkov.
	 * @return array<int,array<string,mixed>> Zoznam doplnkov na uloženie do rezervácie.
	 */
	public static function addon_rows( int $service_id, array $ids ): array {
		$allowed = Addons::for_service( $service_id );
		$out     = array();
		foreach ( array_intersect( $ids, $allowed ) as $aid ) {
			$a = Db::row( 'addons', $aid );
			if ( $a ) {
				$out[] = array(
					'id'       => (int) $a['id'],
					'name'     => $a['name'],
					'price'    => (float) $a['price'],
					'duration' => (int) $a['duration'],
				);
			}
		}
		return $out;
	}

	/**
	 * Vygeneruje náhodný token rezervácie pre verejný odkaz.
	 *
	 * @return string Alfanumerický token dĺžky 32.
	 */
	public static function token(): string {
		return wp_generate_password( 32, false, false );
	}

	/**
	 * Verejný odkaz na správu rezervácie zákazníkom.
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 * @return string URL odkazu.
	 */
	public static function manage_url( array $b ): string {
		return Settings::booking_url( array( 'rzv_manage' => $b['token'] ) );
	}
}
