<?php
/**
 * REST API pluginu (verejné a administračné koncové body).
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Registrácia a obsluha REST koncových bodov pluginu.
 */
class Rest {

	use RestPayments;

	/**
	 * Menný priestor REST trás.
	 */
	const NS = 'rzv/v1';

	/**
	 * Zaregistruje všetky REST trasy pluginu (verejné aj administračné).
	 */
	public static function register(): void {
		$pub = '__return_true';
		$adm = fn() => current_user_can( 'rzv_manage' );
		$cal = array( Access::class, 'calendar' ); // Správca alebo pracovník (len vlastný kalendár, pozri Access).

		$routes = array(
			array( '/catalog', 'GET', 'catalog', $pub ),
			array( '/days', 'GET', 'days', $pub ),
			array( '/times', 'GET', 'times', $pub ),
			array( '/bookings', 'POST', 'book', $pub ),
			array( '/waitlist', 'POST', 'waitlist', $pub ),
			array( '/manage/(?P<token>[a-zA-Z0-9]+)', 'GET', 'manage_get', $pub ),
			array( '/manage/(?P<token>[a-zA-Z0-9]+)/cancel', 'POST', 'manage_cancel', $pub ),
			array( '/manage/(?P<token>[a-zA-Z0-9]+)/pay', 'POST', 'manage_pay', $pub ),
			array( '/quote', 'POST', 'quote', $pub ),
			array( '/pay/(?P<id>\d+)', 'GET', 'pay_redirect', $pub ),
			array( '/qr/(?P<id>\d+)', 'GET', 'qr_page', $pub ),
			array( '/stripe/return', 'GET', 'stripe_return', $pub ),
			array( '/stripe/webhook', 'POST', 'stripe_webhook', $pub ),
			array( '/voucher-types', 'GET', 'voucher_types', $pub ),
			array( '/vouchers/order', 'POST', 'voucher_order', $pub ),
			array( '/admin/payments', 'POST', 'admin_payment', $adm ),
			array( '/admin/payments/(?P<id>\d+)/paid', 'POST', 'admin_payment_paid', $adm ),
			array( '/admin/vouchers/(?P<id>\d+)/paid', 'POST', 'admin_voucher_paid', $adm ),

			array( '/admin/calendar', 'GET', 'admin_calendar', $cal ),
			array( '/admin/times', 'GET', 'admin_times', $cal ),
			array( '/admin/bookings', 'POST', 'admin_create', $cal ),
			array( '/admin/bookings/(?P<id>\d+)', 'GET', 'admin_get', $cal ),
			array( '/admin/bookings/(?P<id>\d+)', 'POST', 'admin_update', $cal ),
			array( '/admin/customers', 'GET', 'admin_customers', $cal ),
			array( '/admin/blocked', 'POST', 'admin_block', $cal ),
			array( '/admin/blocked/(?P<id>\d+)', 'DELETE', 'admin_unblock', $cal ),
			array( '/admin/tree', 'GET', 'admin_tree_get', $adm ),
			array( '/admin/tree', 'POST', 'admin_tree_save', $adm ),
			array( '/admin/quickfix', 'POST', 'admin_quickfix', $adm ),
		);
		add_filter( 'rest_request_before_callbacks', array( self::class, 'request_locale' ), 10, 3 );
		foreach ( $routes as [$path, $method, $cb, $perm] ) {
			register_rest_route(
				self::NS,
				$path,
				array(
					'methods'             => $method,
					'callback'            => array( self::class, $cb ),
					'permission_callback' => $perm,
				)
			);
		}
	}

	/**
	 * Verejný katalóg: kategórie, služby, pracovníci, doplnky a nastavenia formulára.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed> Dáta katalógu.
	 */
	public static function catalog( \WP_REST_Request $r ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- podpis callbacku REST trasy.
		$cats = array_map(
			fn( $c ) => array(
				'id'          => (int) $c['id'],
				'parent_id'   => (int) $c['parent_id'],
				'name'        => $c['name'],
				'description' => (string) $c['description'],
			),
			Db::all( 'categories', 'visible = 1' )
		);

		$sw      = Db::pivot_map( 'service_worker', 'service_id', 'worker_id' );
		$sa      = Addons::map();
		$workers = array();
		foreach ( Db::all( 'workers', 'active = 1 AND visible = 1' ) as $w ) {
			$workers[] = array(
				'id'          => (int) $w['id'],
				'name'        => $w['name'],
				'description' => (string) $w['description'],
				'photo'       => (string) $w['photo'],
			);
		}
		$visible_workers = array_column( $workers, 'id' );
		$active_workers  = array_map( 'intval', array_column( Db::all( 'workers', 'active = 1' ), 'id' ) );

		$services = array();
		foreach ( Db::all( 'services', 'active = 1 AND visible = 1' ) as $s ) {
			$wids   = array_values( array_intersect( $sw[ (int) $s['id'] ] ?? array(), $visible_workers ) );
			$rental = ( $s['kind'] ?? 'service' ) === 'rental';
			if ( (int) $s['duration'] <= 0 ) {
				continue; // Bez trvania sa nedá rezervovať (pozri Rezervácie → Kontrola).
			}
			if ( $rental && ! Db::pivot( 'service_resource', 'service_id', (int) $s['id'], 'resource_id' ) ) {
				continue; // Prenájom bez predmetu sa nedá rezervovať.
			}
			if ( ! $rental && ! array_intersect( $sw[ (int) $s['id'] ] ?? array(), $active_workers ) ) {
				continue; // Bez aktívneho pracovníka sa nedá rezervovať.
			}
			$services[] = array(
				'id'          => (int) $s['id'],
				'category_id' => (int) $s['category_id'],
				'kind'        => $rental ? 'rental' : 'service',
				'name'        => $s['name'],
				'description' => (string) $s['description'],
				'duration'    => (int) $s['duration'],
				'price'       => (float) $s['price'],
				'price_from'  => (bool) $s['price_from'],
				'capacity'    => (int) $s['capacity'],
				'workers'     => $rental ? array() : $wids,
				'addons'      => $sa[ (int) $s['id'] ] ?? array(),
				'fields'      => Fields::for_service( (int) $s['id'] ),
			);
		}
		$addons = array_map(
			fn( $a ) => array(
				'id'          => (int) $a['id'],
				'name'        => $a['name'],
				'description' => (string) $a['description'],
				'duration'    => (int) $a['duration'],
				'price'       => (float) $a['price'],
			),
			Db::all( 'addons', 'active = 1' )
		);

		// Dni v týždni, kedy pracuje aspoň jeden aktívny pracovník (pre čakaciu listinu).
		$open_days = array();
		foreach ( Db::all( 'workers', 'active = 1' ) as $w ) {
			foreach ( Slots::worker_hours( $w ) as $n => $d ) {
				if ( ! empty( $d['open'] ) ) {
					$open_days[ (int) $n ] = (int) $n;
				}
			}
		}

		$s = Settings::all();
		return array(
			'business'   => $s['business_name'],
			'categories' => $cats,
			'services'   => $services,
			'workers'    => $workers,
			'addons'     => $addons,
			'settings'   => array(
				'currency'      => $s['currency'],
				'days_ahead'    => (int) $s['days_ahead'],
				'worker_choice' => (bool) $s['allow_worker_choice'],
				'waitlist'      => (bool) $s['waitlist'],
				'require_phone' => (bool) $s['require_phone'],
				'terms_url'     => $s['terms_url'],
				'privacy_url'   => $s['privacy_url'],
				'consents'      => Consents::public_config(),
				'show_prices'   => (bool) $s['show_prices'],
				'show_duration' => (bool) $s['show_duration'],
				'layout'        => (string) $s['look_layout'],
				'steps'         => (bool) $s['look_steps'],
				'cancel_policy' => $s['cancel_policy'],
				'open_days'     => array_values( $open_days ),
				'codes'         => self::codes_enabled(),
				'loyalty'       => Loyalty::enabled(),
				'qr'            => (bool) ( $s['qr_enabled'] && $s['iban'] ),
				'online'        => (bool) ( $s['online_enabled'] && Stripe::configured() ),
			),
			'extra'      => apply_filters( 'rezervacie_catalog_extra', new \stdClass() ),
		);
	}

	/**
	 * Voľné dni v mesiaci pre vybranú službu.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function days( \WP_REST_Request $r ) {
		$slots = Slots::make( (int) $r['service'], self::ids( $r['addons'] ), (int) $r['worker'] );
		if ( ! $slots ) {
			return new \WP_Error( 'rzv_input', __( 'Service is not available.', 'rezervacie' ), array( 'status' => 400 ) );
		}
		$month        = preg_match( '/^\d{4}-\d{2}$/', (string) $r['month'] ) ? $r['month'] : wp_date( 'Y-m' );
		$first        = Db::dt( $month . '-01' );
		$today        = Db::dt( wp_date( 'Y-m-d' ) );
		$last_allowed = $today->modify( '+' . (int) Settings::get( 'days_ahead', 30 ) . ' days' );
		$from         = max( $first, $today );
		$to           = min( $first->modify( 'last day of this month' ), $last_allowed );
		if ( $from > $to ) {
			return array( 'days' => array() );
		}
		return array(
			'days' => $slots->days( $from->format( 'Y-m-d' ), $to->format( 'Y-m-d' ) ),
			'max'  => $last_allowed->format( 'Y-m-d' ),
		);
	}

	/**
	 * Voľné časy v zvolený deň pre vybranú službu.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function times( \WP_REST_Request $r ) {
		$slots = Slots::make( (int) $r['service'], self::ids( $r['addons'] ), (int) $r['worker'] );
		$date  = (string) $r['date'];
		if ( ! $slots || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return new \WP_Error( 'rzv_input', __( 'Invalid request.', 'rezervacie' ), array( 'status' => 400 ) );
		}
		$slots->load( $date, $date );
		return array( 'times' => array_keys( $slots->day( $date ) ) );
	}

	/**
	 * Vytvorí rezerváciu zo zákazníckeho formulára (s ochranou proti spamu a obmedzením počtu pokusov).
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function book( \WP_REST_Request $r ) {
		$d = $r->get_json_params() ?: $r->get_params();
		if ( ! empty( $d['website'] ) ) { // Honeypot.
			return new \WP_Error( 'rzv_spam', __( 'Error.', 'rezervacie' ), array( 'status' => 400 ) );
		}
		$e = self::throttle( 'book', 10 );
		if ( $e ) {
			return $e;
		}
		if ( empty( $d['terms'] ) ) {
			return new \WP_Error( 'rzv_input', __( 'You must accept the terms.', 'rezervacie' ), array( 'status' => 400 ) );
		}
		$b = Booking::create( $d, false );
		if ( is_wp_error( $b ) ) {
			$b->add_data( array( 'status' => 400 ) );
			return $b;
		}
		$payment = self::payment_block( $b );
		if ( 'awaiting_payment' === $b['status'] && ! empty( $payment['online_url'] ) ) {
			$url = Stripe::checkout( Payments::get( (int) $payment['payment_id'] ) );
			if ( is_wp_error( $url ) ) {
				// Platobná brána zlyhala – termín uvoľniť, nech ho neblokujeme.
				Booking::set_status( (int) $b['id'], 'cancelled', false );
				$url->add_data( array( 'status' => 502 ) );
				return $url;
			}
			$payment['redirect'] = $url;
		}
		return array(
			'ok'      => true,
			'status'  => $b['status'],
			'token'   => $b['token'],
			'payment' => $payment,
			'summary' => self::public_booking( $b ),
			'extra'   => apply_filters( 'rezervacie_booking_response_extra', new \stdClass(), $b ),
		);
	}

	/**
	 * Pridá zákazníka na čakaciu listinu.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function waitlist( \WP_REST_Request $r ) {
		$d = $r->get_json_params() ?: $r->get_params();
		if ( ! empty( $d['website'] ) ) {
			return new \WP_Error( 'rzv_spam', __( 'Error.', 'rezervacie' ), array( 'status' => 400 ) );
		}
		$e = self::throttle( 'wait', 10 );
		if ( $e ) {
			return $e;
		}
		$res = Waitlist::add( $d );
		if ( is_wp_error( $res ) ) {
			$res->add_data( array( 'status' => 400 ) );
			return $res;
		}
		return array( 'ok' => true );
	}

	/**
	 * Zobrazí rezerváciu zákazníkovi podľa tokenu.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function manage_get( \WP_REST_Request $r ) {
		$b = Booking::by_token( (string) $r['token'] );
		if ( ! $b ) {
			return new \WP_Error( 'rzv_404', __( 'Booking does not exist.', 'rezervacie' ), array( 'status' => 404 ) );
		}
		$can = Booking::can_customer_cancel( $b );
		return array(
			'booking'    => self::public_booking( $b ),
			'can_cancel' => true === $can,
			'payment'    => self::payment_block( $b ),
			'loyalty'    => Loyalty::describe( Loyalty::for_customer( (int) $b['customer_id'] ) ),
			'rate_url'   => Settings::get( 'ratings_enabled' ) && in_array( $b['status'], array( 'completed', 'confirmed' ), true ) && Db::ts( $b['start_at'] ) < time() && ! Ratings::for_booking( (int) $b['id'] ) ? Ratings::url( $b ) : '',
			'reason'     => is_wp_error( $can ) ? $can->get_error_message() : '',
			'extra'      => apply_filters( 'rezervacie_manage_extra', new \stdClass(), $b ),
		);
	}

	/**
	 * Zruší rezerváciu zákazníkom podľa tokenu.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function manage_cancel( \WP_REST_Request $r ) {
		$b = Booking::cancel_by_customer( (string) $r['token'] );
		if ( is_wp_error( $b ) ) {
			$b->add_data( array( 'status' => 400 ) );
			return $b;
		}
		return array(
			'ok'      => true,
			'booking' => self::public_booking( $b ),
		);
	}

	/**
	 * Zostaví verejné údaje rezervácie pre zákazníka.
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 * @return array<string,mixed> Údaje na zobrazenie.
	 */
	public static function public_booking( array $b ): array {
		$ts = Db::ts( $b['start_at'] );
		return array(
			'service'      => $b['service_name'],
			'worker'       => $b['worker_name'],
			'date'         => wp_date( _x( 'l, n/j/Y', 'date format', 'rezervacie' ), $ts, Db::tz() ),
			'time'         => wp_date( 'H:i', $ts, Db::tz() ),
			'end'          => wp_date( 'H:i', Db::ts( $b['end_at'] ), Db::tz() ),
			'price'        => Settings::money( Pricing::total( $b ) ),
			'paid'         => (float) $b['paid'] > 0 ? Settings::money( $b['paid'] ) : '',
			'due'          => Pricing::due( $b ) > 0 && (float) $b['paid'] > 0 ? Settings::money( Pricing::due( $b ) ) : '',
			'discounts'    => array_values(
				array_filter(
					array(
						/* translators: %1$s: coupon code and/or loyalty level, %2$s: discount amount. */
						(float) $b['discount'] > 0 ? sprintf( __( 'Discount %1$s: -%2$s', 'rezervacie' ), trim( $b['coupon_code'] . ' ' . ( $b['loyalty_level'] ? sprintf( __( 'loyalty %s', 'rezervacie' ), $b['loyalty_level'] ) : '' ) ), Settings::money( $b['discount'] ) ) : '',
						/* translators: %s: voucher amount. */
						(float) $b['voucher_amount'] > 0 ? sprintf( __( 'Voucher: -%s', 'rezervacie' ), Settings::money( $b['voucher_amount'] ) ) : '',
					)
				)
			),
			'addons'       => array_column( $b['addons_list'], 'name' ),
			'status'       => $b['status'],
			'status_label' => $b['status_label'],
			'customer'     => $b['customer_name'],
		);
	}

	/**
	 * Administrácia: rezervácie a blokované časy v rozsahu dátumov pre kalendár.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function admin_calendar( \WP_REST_Request $r ) {
		global $wpdb;
		$from = (string) $r['from'];
		$to   = (string) $r['to'];
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) {
			return new \WP_Error( 'rzv_input', __( 'Invalid range.', 'rezervacie' ), array( 'status' => 400 ) );
		}
		$f = array(
			'from' => $from,
			'to'   => $to,
		);
		if ( ! $r['cancelled'] ) {
			$f['status'] = array( 'awaiting_payment', 'pending', 'confirmed', 'completed', 'no_show' );
		}
		$me = Access::worker_id();
		if ( $me > 0 ) {
			$f['worker_id'] = $me;
		} elseif ( $r['worker'] ) {
			$f['worker_id'] = (int) $r['worker'];
		}
		$tags     = Tags::map();
		$bookings = array_map(
			fn( $b ) => array(
				'id'         => (int) $b['id'],
				'start'      => $b['start_at'],
				'end'        => $b['end_at'],
				'status'     => $b['status'],
				'worker_id'  => (int) $b['worker_id'],
				'service_id' => (int) $b['service_id'],
				'title'      => $b['customer_name'],
				'tags'       => $tags[ (int) $b['customer_id'] ] ?? array(),
				'service'    => $b['service_name'],
				'phone'      => $b['phone'],
				'color'      => $b['service_color'] ?: ( $b['worker_color'] ?: '' ),
				'note'       => (string) $b['note'],
			),
			Booking::query( $f )
		);

		$end     = Db::dt( $to )->modify( '+1 day' )->format( 'Y-m-d' );
		$blocked = array();
		foreach ( $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE (start_at < %s AND end_at > %s) OR repeat_weekly = 1',
				Db::t( 'blocked' ),
				$end . ' 00:00:00',
				$from . ' 00:00:00'
			),
			ARRAY_A
		) ?: array() as $bl ) {
			if ( $me > 0 && $bl['worker_id'] && (int) $bl['worker_id'] !== $me ) {
				continue; // Pracovník nevidí voľno kolegov.
			}
			if ( ! $bl['repeat_weekly'] ) {
				$blocked[] = array(
					'id'        => (int) $bl['id'],
					'start'     => $bl['start_at'],
					'end'       => $bl['end_at'],
					'worker_id' => (int) $bl['worker_id'],
					'note'      => (string) $bl['note'],
				);
				continue;
			}
			// Rozvinúť týždenné opakovanie.
			$first = Db::dt( $bl['start_at'] );
			$len   = Db::ts( $bl['end_at'] ) - $first->getTimestamp();
			$d     = Db::dt( $from );
			while ( $d->format( 'Y-m-d' ) <= $to ) {
				if ( $d->format( 'N' ) === $first->format( 'N' ) && $d >= $first->setTime( 0, 0 ) && ( ! $bl['repeat_until'] || $d->format( 'Y-m-d' ) <= $bl['repeat_until'] ) ) {
					$s         = $d->setTime( (int) $first->format( 'H' ), (int) $first->format( 'i' ) );
					$blocked[] = array(
						'id'        => (int) $bl['id'],
						'start'     => $s->format( 'Y-m-d H:i:s' ),
						'end'       => Db::fmt( $s->getTimestamp() + $len ),
						'worker_id' => (int) $bl['worker_id'],
						'note'      => (string) $bl['note'],
						'repeat'    => true,
					);
				}
				$d = $d->modify( '+1 day' );
			}
		}
		return array(
			'bookings' => $bookings,
			'blocked'  => $blocked,
		);
	}

	/**
	 * Administrácia: voľné časy v zvolený deň (s možnosťou vylúčiť upravovanú rezerváciu).
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function admin_times( \WP_REST_Request $r ) {
		$me     = Access::worker_id();
		$worker = $me > 0 ? $me : (int) $r['worker'];
		if ( $me > 0 && $r['exclude'] && ! self::own_booking( (int) $r['exclude'] ) ) {
			return Access::denied();
		}
		$slots = Slots::make( (int) $r['service'], self::ids( $r['addons'] ), $worker, (int) $r['exclude'], true );
		$date  = (string) $r['date'];
		if ( ! $slots || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return new \WP_Error( 'rzv_input', __( 'Invalid request.', 'rezervacie' ), array( 'status' => 400 ) );
		}
		$slots->load( $date, $date );
		return array(
			'times'    => $slots->day( $date ),
			'duration' => $slots->duration(),
		);
	}

	/**
	 * Administrácia: detail rezervácie vrátane platieb.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function admin_get( \WP_REST_Request $r ) {
		$b = Booking::get( (int) $r['id'] );
		if ( ! $b ) {
			return new \WP_Error( 'rzv_404', __( 'Does not exist.', 'rezervacie' ), array( 'status' => 404 ) );
		}
		if ( Access::is_worker() && Access::worker_id() !== (int) $b['worker_id'] ) {
			return Access::denied();
		}
		$b['payments']     = array_map(
			fn( $p ) => $p + array(
				'method_label' => Payments::methods()[ $p['method'] ] ?? $p['method'],
				'status_label' => Payments::statuses()[ $p['status'] ] ?? $p['status'],
			),
			Payments::for_booking( (int) $b['id'] )
		);
		$b['total']        = Pricing::total( $b );
		$b['due']          = Pricing::due( $b );
		$b['voucher_code'] = $b['voucher_id'] ? ( Vouchers::get( (int) $b['voucher_id'] )['code'] ?? '' ) : '';
		$b['tags']         = Tags::for_customer( (int) $b['customer_id'] );
		return $b;
	}

	/**
	 * Administrácia: ručné vytvorenie rezervácie.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function admin_create( \WP_REST_Request $r ) {
		$d  = $r->get_json_params() ?: array();
		$me = Access::worker_id();
		if ( $me > 0 ) {
			// Pracovník zapisuje len k sebe a len služby, ktoré robí.
			$d['worker_id'] = $me;
			$slots          = Slots::make( (int) ( $d['service_id'] ?? 0 ), array_map( 'intval', (array) ( $d['addons'] ?? array() ) ), $me, 0, true );
			if ( ! $slots || ! in_array( $me, $slots->worker_ids(), true ) ) {
				return new \WP_Error( 'rzv_input', __( 'This service is not assigned to you.', 'rezervacie' ), array( 'status' => 400 ) );
			}
		}
		$b = Booking::create( $d, true );
		if ( is_wp_error( $b ) ) {
			$b->add_data( array( 'status' => 400 ) );
		}
		return $b;
	}

	/**
	 * Administrácia: úprava rezervácie.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function admin_update( \WP_REST_Request $r ) {
		$d  = $r->get_json_params() ?: array();
		$me = Access::worker_id();
		if ( $me > 0 ) {
			if ( ! self::own_booking( (int) $r['id'] ) ) {
				return Access::denied();
			}
			$d['worker_id'] = $me; // Presun ku kolegovi robí správca.
		}
		$b = Booking::update( (int) $r['id'], $d );
		if ( is_wp_error( $b ) ) {
			$b->add_data( array( 'status' => 400 ) );
		}
		return $b;
	}

	/**
	 * Administrácia: vyhľadávanie zákazníkov podľa mena, e-mailu alebo telefónu.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<int,array<string,mixed>> Nájdení zákazníci.
	 */
	public static function admin_customers( \WP_REST_Request $r ) {
		global $wpdb;
		$raw = trim( (string) $r['q'] );
		$q   = '%' . $wpdb->esc_like( $raw ) . '%';
		// Telefón hľadať bez medzier a aj v tvare +421… (0911 → +421911).
		$digits = preg_replace( '/[^\d+]/', '', $raw );
		$p1     = '%' . $wpdb->esc_like( $digits ?: $raw ) . '%';
		$p2     = $p1;
		if ( '' !== $digits && '0' === $digits[0] && '0' !== ( $digits[1] ?? '' ) ) {
			$p2 = '%' . $wpdb->esc_like( '+421' . substr( $digits, 1 ) ) . '%';
		}
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, first_name, last_name, email, phone FROM %i' .
				' WHERE CONCAT(first_name, " ", last_name) LIKE %s OR email LIKE %s OR phone LIKE %s OR phone LIKE %s ORDER BY last_name LIMIT 20',
				Db::t( 'customers' ),
				$q,
				$q,
				$p1,
				$p2
			),
			ARRAY_A
		) ?: array();
	}

	/**
	 * Administrácia: vytvorenie blokovaného času.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function admin_block( \WP_REST_Request $r ) {
		global $wpdb;
		$d = $r->get_json_params() ?: array();
		if ( Access::is_worker() ) {
			$d['worker_id'] = Access::worker_id(); // Pracovník blokuje len svoj čas, nie celú prevádzku.
		}
		$s = (string) ( $d['start'] ?? '' );
		$e = (string) ( $d['end'] ?? '' );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/', $s ) || ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/', $e ) || $e <= $s ) {
			return new \WP_Error( 'rzv_input', __( 'Invalid time.', 'rezervacie' ), array( 'status' => 400 ) );
		}
		$wpdb->insert(
			Db::t( 'blocked' ),
			array(
				'worker_id' => ! empty( $d['worker_id'] ) ? (int) $d['worker_id'] : null,
				'start_at'  => substr( $s, 0, 16 ) . ':00',
				'end_at'    => substr( $e, 0, 16 ) . ':00',
				'note'      => sanitize_text_field( $d['note'] ?? '' ),
			)
		);
		return array( 'id' => (int) $wpdb->insert_id );
	}

	/**
	 * Administrácia: zrušenie blokovaného času.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,bool>|\WP_Error Potvrdenie.
	 */
	public static function admin_unblock( \WP_REST_Request $r ) {
		global $wpdb;
		if ( Access::is_worker() ) {
			$owner = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT worker_id FROM %i WHERE id = %d', Db::t( 'blocked' ), (int) $r['id'] ) );
			if ( Access::worker_id() !== $owner ) {
				return Access::denied();
			}
		}
		$wpdb->delete( Db::t( 'blocked' ), array( 'id' => (int) $r['id'] ) );
		return array( 'ok' => true );
	}

	/**
	 * Administrácia: strom kategórií a služieb pre editor „Služby a kategórie“.
	 *
	 * @return array<string,mixed> Strom s revíziou.
	 */
	public static function admin_tree_get() {
		return Tree::get();
	}

	/**
	 * Administrácia: uloženie celého stromu kategórií a služieb.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error Nový strom alebo chyba.
	 */
	public static function admin_tree_save( \WP_REST_Request $r ) {
		$res = Tree::save( $r->get_json_params() ?: array() );
		if ( is_wp_error( $res ) ) {
			$res->add_data( array( 'status' => 'rzv_conflict' === $res->get_error_code() ? 409 : 400 ) );
		}
		return $res;
	}

	/**
	 * Administrácia: rýchle doplnenie chýbajúceho údaja (trvanie, cena) z obrazovky Kontrola.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error Potvrdenie alebo chyba.
	 */
	public static function admin_quickfix( \WP_REST_Request $r ) {
		global $wpdb;
		$d     = $r->get_json_params() ?: array();
		$table = 'addon' === ( $d['type'] ?? '' ) ? 'addons' : 'services';
		$row   = Db::row( $table, (int) ( $d['id'] ?? 0 ) );
		$field = (string) ( $d['field'] ?? '' );
		if ( ! $row || ! in_array( $field, array( 'duration', 'price' ), true ) ) {
			return new \WP_Error( 'rzv_input', __( 'Invalid request.', 'rezervacie' ), array( 'status' => 400 ) );
		}
		$val = 'duration' === $field ? max( 0, (int) ( $d['value'] ?? 0 ) ) : round( max( 0, (float) str_replace( ',', '.', (string) ( $d['value'] ?? 0 ) ) ), 2 );
		$wpdb->update( Db::t( $table ), array( $field => $val ), array( 'id' => (int) $row['id'] ) );
		Cennik::push( $table, (int) $row['id'] );
		return array(
			'ok'     => true,
			'issues' => Health::counts(),
		);
	}

	/**
	 * Prevedie zoznam ID (pole alebo reťazec oddelený čiarkami) na celé čísla bez núl.
	 *
	 * @param mixed $v Pole alebo reťazec ID.
	 * @return int[] Zoznam ID.
	 */
	private static function ids( $v ): array {
		if ( is_array( $v ) ) {
			return array_filter( array_map( 'intval', $v ) );
		}
		return array_filter( array_map( 'intval', explode( ',', (string) $v ) ) );
	}

	/**
	 * Či rezervácia patrí prihlásenému pracovníkovi.
	 *
	 * @param int $id ID rezervácie.
	 */
	private static function own_booking( int $id ): bool {
		$b = Booking::get( $id );
		return $b && Access::worker_id() === (int) $b['worker_id'];
	}

	/**
	 * Verejné požiadavky formulára: texty odpovede v jazyku stránky (parameter lang).
	 *
	 * @param mixed            $response Odpoveď (nemení sa).
	 * @param array<mixed>     $handler  Obsluha cesty.
	 * @param \WP_REST_Request $request  Požiadavka.
	 * @return mixed
	 */
	public static function request_locale( $response, $handler, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- podpis filtra.
		$route = (string) $request->get_route();
		if ( 0 === strpos( $route, '/' . self::NS . '/' ) && 0 !== strpos( $route, '/' . self::NS . '/admin/' ) && $request['lang'] ) {
			I18n::apply( I18n::sanitize( $request['lang'] ) );
		}
		return $response;
	}

	/**
	 * Obmedzí počet pokusov z jednej IP adresy za hodinu (administrátora neobmedzuje).
	 *
	 * @param string $key      Kľúč akcie.
	 * @param int    $per_hour Povolený počet pokusov za hodinu.
	 * @return \WP_Error|null Chyba pri prekročení limitu, inak null.
	 */
	private static function throttle( string $key, int $per_hour ): ?\WP_Error {
		if ( current_user_can( 'rzv_manage' ) ) {
			return null;
		}
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$t  = 'rzv_thr_' . $key . '_' . md5( $ip );
		$c  = Bridge\Wp::kernel()->cache();
		$n  = (int) $c->get( $t );
		if ( $n >= $per_hour ) {
			return new \WP_Error( 'rzv_throttle', __( 'Too many attempts. Please try again later.', 'rezervacie' ), array( 'status' => 429 ) );
		}
		$c->set( $t, $n + 1, HOUR_IN_SECONDS );
		return null;
	}
}
