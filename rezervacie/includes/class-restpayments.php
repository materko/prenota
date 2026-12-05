<?php
/**
 * REST obsluha platieb, zľavových kódov a poukážok.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * REST: zľavové kódy, platby, Stripe, poukážky (používa trieda Rest).
 */
trait RestPayments {

	/**
	 * Platobný blok pre formulár / správu rezervácie.
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 * @return array<string,mixed>|null Pokyny na úhradu alebo null, ak sa neplatí.
	 */
	private static function payment_block( array $b ): ?array {
		if ( Pricing::due( $b ) <= 0 || in_array( $b['status'], array( 'cancelled', 'no_show', 'completed' ), true ) ) {
			return null;
		}
		$online = Settings::get( 'online_enabled' ) && Stripe::configured();
		$qr     = Settings::get( 'qr_enabled' ) && Settings::get( 'iban' );
		if ( ! $online && ! $qr ) {
			return null;
		}
		$ins = Payments::for_booking_due( $b );
		if ( ! $ins ) {
			return null;
		}
		$ins['amount_label'] = Settings::money( $ins['amount'] );
		$ins['required']     = 'awaiting_payment' === $b['status'];
		$ins['expires']      = $b['expires_at'] ? wp_date( 'H:i', Db::ts( $b['expires_at'] ), Db::tz() ) : '';
		return $ins;
	}

	/**
	 * Zistí, či existuje aktívny zľavový kód alebo aktívna poukážka.
	 *
	 * @return bool True, ak sa má vo formulári zobraziť pole na kód.
	 */
	private static function codes_enabled(): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE active = 1 AND scope <> 'vouchers' LIMIT 1", Db::t( 'coupons' ) ) )
			|| (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE status = 'active' LIMIT 1", Db::t( 'vouchers' ) ) );
	}

	/**
	 * Prepočíta cenu a zľavy (kódy, poukážky) pre formulár rezervácie.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function quote( \WP_REST_Request $r ) {
		$d = $r->get_json_params() ?: array();
		$e = self::throttle( 'quote', 60 );
		if ( $e ) {
			return $e;
		}
		$q = Pricing::quote( (int) ( $d['service_id'] ?? 0 ), (array) ( $d['addons'] ?? array() ), (array) ( $d['codes'] ?? array() ), sanitize_email( $d['email'] ?? '' ) );
		if ( is_wp_error( $q ) ) {
			$q->add_data( array( 'status' => 400 ) );
			return $q;
		}
		return array(
			'base'             => $q['base'],
			'discount'         => $q['discount'],
			'voucher_amount'   => $q['voucher_amount'],
			'total'            => $q['total'],
			'pay_online'       => $q['pay_online'],
			'online_required'  => $q['online_required'],
			'applied'          => array_map( fn( $a ) => $a + array( 'amount_label' => '−' . Settings::money( $a['amount'] ) ), $q['applied'] ),
			'total_label'      => Settings::money( $q['total'] ),
			'pay_online_label' => Settings::money( $q['pay_online'] ),
		);
	}

	/**
	 * Vytvorí online platbu pre rezerváciu zákazníka a vráti URL na presmerovanie.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function manage_pay( \WP_REST_Request $r ) {
		$b = Booking::by_token( (string) $r['token'] );
		if ( ! $b ) {
			return new \WP_Error( 'rzv_404', __( 'Booking does not exist.', 'rezervacie' ), array( 'status' => 404 ) );
		}
		$ins = self::payment_block( $b );
		if ( ! $ins || empty( $ins['online_url'] ) ) {
			return new \WP_Error( 'rzv_pay', __( 'Online payment is not available.', 'rezervacie' ), array( 'status' => 400 ) );
		}
		$url = Stripe::checkout( Payments::get( (int) $ins['payment_id'] ) );
		if ( is_wp_error( $url ) ) {
			$url->add_data( array( 'status' => 502 ) );
			return $url;
		}
		return array( 'redirect' => $url );
	}

	/**
	 * Overí podpis platby z parametra k.
	 *
	 * @param \WP_REST_Request $r  Požiadavka REST.
	 * @param int              $id ID platby.
	 * @return bool True pri platnom podpise.
	 */
	private static function check_sig( \WP_REST_Request $r, int $id ): bool {
		return hash_equals( Payments::sign( $id ), (string) $r['k'] );
	}

	/**
	 * Odkaz z e-mailu / tlačovej stránky → Stripe Checkout.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return \WP_Error|void Chyba; pri úspechu presmeruje a ukončí skript.
	 */
	public static function pay_redirect( \WP_REST_Request $r ) {
		$id = (int) $r['id'];
		$p  = Payments::get( $id );
		if ( ! $p || ! self::check_sig( $r, $id ) ) {
			return new \WP_Error( 'rzv_404', __( 'Payment does not exist.', 'rezervacie' ), array( 'status' => 404 ) );
		}
		if ( 'paid' === $p['status'] ) {
			self::redirect( self::after_pay_url( $p ) );
		}
		$url = Stripe::checkout( $p );
		if ( is_wp_error( $url ) ) {
			$url->add_data( array( 'status' => 400 ) );
			return $url;
		}
		self::redirect( $url );
	}

	/**
	 * Návrat zo Stripe Checkout: overí platbu a presmeruje zákazníka.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return \WP_Error|void Chyba; pri úspechu presmeruje a ukončí skript.
	 */
	public static function stripe_return( \WP_REST_Request $r ) {
		$id = (int) $r['pid'];
		$p  = Payments::get( $id );
		if ( ! $p || ! self::check_sig( $r, $id ) ) {
			return new \WP_Error( 'rzv_404', __( 'Payment does not exist.', 'rezervacie' ), array( 'status' => 404 ) );
		}
		if ( 'paid' !== $p['status'] ) {
			Stripe::verify_session( $p, (string) $r['session_id'] );
			$p = Payments::get( $id );
		}
		self::redirect( add_query_arg( 'rzv_paid', 'paid' === $p['status'] ? '1' : '0', self::after_pay_url( $p ) ) );
	}

	/**
	 * Webhook Stripe: overí podpis a označí platbu ako zaplatenú.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,bool>|\WP_Error Potvrdenie alebo chyba podpisu.
	 */
	public static function stripe_webhook( \WP_REST_Request $r ) {
		return Stripe::webhook( $r );
	}

	/**
	 * URL, kam sa zákazník vráti po platbe (správa rezervácie, poukážka alebo úvodná stránka).
	 *
	 * @param array<string,mixed> $p Riadok platby.
	 * @return string URL.
	 */
	private static function after_pay_url( array $p ): string {
		$b = $p['booking_id'] ? Booking::get( (int) $p['booking_id'] ) : null;
		if ( $b ) {
			return Booking::manage_url( $b );
		}
		$v = $p['voucher_id'] ? Vouchers::get( (int) $p['voucher_id'] ) : null;
		if ( $v ) {
			return Vouchers::url( $v );
		}
		return home_url( '/' );
	}

	/**
	 * Presmeruje na zadanú URL (HTTP 303) a ukončí skript.
	 *
	 * @param string $url Cieľová URL.
	 */
	private static function redirect( string $url ): void {
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- cieľom je aj externá Stripe Checkout URL, preto wp_safe_redirect nie je použiteľný.
		wp_redirect( $url, 303 );
		exit;
	}

	/**
	 * Jednoduchá stránka s QR kódom (odkaz z e-mailu).
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return \WP_Error|void Chyba; pri úspechu vypíše stránku a ukončí skript.
	 */
	public static function qr_page( \WP_REST_Request $r ) {
		$id = (int) $r['id'];
		$p  = Payments::get( $id );
		if ( ! $p || ! self::check_sig( $r, $id ) || ! Settings::get( 'qr_enabled' ) ) {
			return new \WP_Error( 'rzv_404', __( 'Payment does not exist.', 'rezervacie' ), array( 'status' => 404 ) );
		}
		/* translators: %d: booking ID. Bank payment note - keep short and ASCII-safe. */
		$note = $p['booking_id'] ? sprintf( _x( 'Booking %d', 'payment note', 'rezervacie' ), $p['booking_id'] ) : sprintf( /* translators: %d: voucher ID. Bank payment note - keep short and ASCII-safe. */ _x( 'Voucher %d', 'payment note', 'rezervacie' ), $p['voucher_id'] );
		$ins  = Payments::instructions( $p, $note, null );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		echo '<!doctype html><html lang="' . esc_attr( str_replace( '_', '-', I18n::current() ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html__( 'QR payment', 'rezervacie' ) . '</title>'
			. '<style>body{font-family:system-ui,sans-serif;max-width:420px;margin:30px auto;padding:0 16px;color:#222;text-align:center}#qr svg{width:260px;height:260px}'
			. 'dl{text-align:left;display:grid;grid-template-columns:auto 1fr;gap:4px 12px}dt{color:#777}dd{margin:0;font-weight:600}</style></head><body>';
		echo '<h1>' . esc_html( Settings::get( 'business_name' ) ) . '</h1>';
		if ( 'paid' === $p['status'] ) {
			echo '<p>&#10003; ' . esc_html__( 'This payment is already settled. Thank you.', 'rezervacie' ) . '</p>';
		} elseif ( 'pending' !== $p['status'] ) {
			echo '<p>' . esc_html__( 'This payment is no longer valid.', 'rezervacie' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Scan the QR code in your banking app.', 'rezervacie' ) . '</p><div id="qr" data-qr="' . esc_attr( $ins['qr'] ?? '' ) . '"></div>';
			echo '<dl><dt>' . esc_html__( 'Amount', 'rezervacie' ) . '</dt><dd>' . esc_html( Settings::money( $p['amount'] ) ) . '</dd><dt>IBAN</dt><dd>' . esc_html( $ins['iban'] ?? '' )
				. '</dd><dt>' . esc_html__( 'Reference', 'rezervacie' ) . '</dt><dd>' . esc_html( $p['reference'] ) . '</dd><dt>' . esc_html__( 'Beneficiary', 'rezervacie' ) . '</dt><dd>' . esc_html( $ins['beneficiary'] ?? '' ) . '</dd></dl>';
			// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- samostatná stránka mimo šablóny témy, wp_enqueue_script tu nie je k dispozícii.
			echo '<script src="' . esc_url( REZERVACIE_URL . 'assets/vendor/qrcode.js?ver=' . REZERVACIE_VERSION ) . '"></script>';
			echo '<script>var e=document.getElementById("qr"),q=qrcode(0,"M");q.addData(e.getAttribute("data-qr"));q.make();e.innerHTML=q.createSvgTag({cellSize:4,margin:2,scalable:true});</script>';
		}
		echo '</body></html>';
		exit;
	}

	/**
	 * Verejný zoznam predajných typov poukážok a nastavenia objednávky.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed> Typy poukážok a nastavenia.
	 */
	public static function voucher_types( \WP_REST_Request $r ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- podpis callbacku REST trasy.
		global $wpdb;
		$out = array();
		foreach ( Db::all( 'voucher_types', 'active = 1 AND sell_online = 1' ) as $t ) {
			$svc   = $t['service_id'] ? Db::row( 'services', (int) $t['service_id'] ) : null;
			$out[] = array(
				'id'            => (int) $t['id'],
				'name'          => $t['name'],
				'description'   => (string) $t['description'],
				'kind'          => $t['kind'],
				'price'         => (float) $t['price'],
				'price_label'   => Settings::money( $t['price'] ),
				'value_label'   => 'value' === $t['kind'] ? Settings::money( $t['value'] ) : ( ( 'pass' === $t['kind'] ? (int) $t['entries'] . '× ' : '' ) . ( $svc['name'] ?? '' ) ),
				'validity_days' => (int) $t['validity_days'],
				'image'         => (string) $t['image'],
				'color'         => (string) $t['color'],
			);
		}
		$s = Settings::all();
		return array(
			'types'       => $out,
			'intro'       => $s['voucher_intro'],
			'terms'       => $s['voucher_terms'],
			'terms_url'   => $s['terms_url'],
			'privacy_url' => $s['privacy_url'],
			'business'    => $s['business_name'],
			'currency'    => $s['currency'],
			'online'      => (bool) ( $s['online_enabled'] && Stripe::configured() ),
			'coupons'     => (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE active = 1 AND scope <> 'bookings' LIMIT 1", Db::t( 'coupons' ) ) ),
		);
	}

	/**
	 * Objednávka poukážky zo zákazníckeho formulára.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function voucher_order( \WP_REST_Request $r ) {
		$d = $r->get_json_params() ?: array();
		if ( ! empty( $d['website'] ) ) {
			return new \WP_Error( 'rzv_spam', __( 'Error.', 'rezervacie' ), array( 'status' => 400 ) );
		}
		if ( empty( $d['terms'] ) ) {
			return new \WP_Error( 'rzv_input', __( 'You must accept the terms.', 'rezervacie' ), array( 'status' => 400 ) );
		}
		$e = self::throttle( 'voucher', 10 );
		if ( $e ) {
			return $e;
		}
		$v = Vouchers::order( $d );
		if ( is_wp_error( $v ) ) {
			$v->add_data( array( 'status' => 400 ) );
			return $v;
		}
		$ins      = Payments::pending_for_voucher( (int) $v['id'] );
		$redirect = null;
		if ( $ins && ! empty( $ins['online_url'] ) && ! empty( $d['pay_online'] ) ) {
			$url = Stripe::checkout( Payments::get( (int) $ins['payment_id'] ) );
			if ( ! is_wp_error( $url ) ) {
				$redirect = $url;
			}
		}
		return array(
			'ok'       => true,
			'status'   => $v['status'],
			'code'     => 'active' === $v['status'] ? $v['code'] : null,
			'url'      => Vouchers::url( $v ),
			'payment'  => $ins ? $ins + array( 'amount_label' => Settings::money( $ins['amount'] ) ) : null,
			'redirect' => $redirect,
		);
	}

	/**
	 * Administrácia: ručne zaevidovaná zaplatená platba rezervácie alebo poukážky.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error|null Zaevidovaná platba alebo chyba vstupu.
	 */
	public static function admin_payment( \WP_REST_Request $r ) {
		global $wpdb;
		$d      = $r->get_json_params() ?: array();
		$amount = round( (float) ( $d['amount'] ?? 0 ), 2 );
		if ( $amount <= 0 || ( empty( $d['booking_id'] ) && empty( $d['voucher_id'] ) ) ) {
			return new \WP_Error( 'rzv_input', __( 'Enter an amount.', 'rezervacie' ), array( 'status' => 400 ) );
		}
		// Čakajúcu platbu (QR) nahradí skutočná.
		if ( ! empty( $d['booking_id'] ) ) {
			$wpdb->update(
				Db::t( 'payments' ),
				array( 'status' => 'cancelled' ),
				array(
					'booking_id' => (int) $d['booking_id'],
					'status'     => 'pending',
				)
			);
		}
		$id = Payments::create(
			array(
				'booking_id' => $d['booking_id'] ?? null,
				'voucher_id' => $d['voucher_id'] ?? null,
				'method'     => (string) ( $d['method'] ?? 'cash' ),
				'amount'     => $amount,
				'status'     => 'paid',
				'note'       => $d['note'] ?? '',
			)
		);
		return Payments::get( $id );
	}

	/**
	 * Administrácia: označí platbu ako zaplatenú.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function admin_payment_paid( \WP_REST_Request $r ) {
		$d = $r->get_json_params() ?: array();
		return Payments::mark_paid( (int) $r['id'], (string) ( $d['method'] ?? 'transfer' ) ) ?: new \WP_Error( 'rzv_404', __( 'Does not exist.', 'rezervacie' ), array( 'status' => 404 ) );
	}

	/**
	 * Administrácia: označí poukážku ako zaplatenú (alebo ju aktivuje).
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function admin_voucher_paid( \WP_REST_Request $r ) {
		$v = Vouchers::get( (int) $r['id'] );
		if ( ! $v ) {
			return new \WP_Error( 'rzv_404', __( 'Does not exist.', 'rezervacie' ), array( 'status' => 404 ) );
		}
		$pending = array_values( array_filter( Payments::for_voucher( (int) $v['id'] ), fn( $p ) => 'pending' === $p['status'] ) );
		if ( $pending ) {
			Payments::mark_paid( (int) $pending[0]['id'], 'transfer' );
		} else {
			Vouchers::activate( (int) $v['id'] );
		}
		return Vouchers::get( (int) $v['id'] );
	}
}
