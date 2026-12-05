<?php
/**
 * Platby cez Stripe Checkout (REST API bez SDK).
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Stripe Checkout cez REST API (bez SDK).
 */
class Stripe {

	/**
	 * Základná URL Stripe API.
	 */
	const API = 'https://api.stripe.com/v1/';

	/**
	 * Jazyk stránky Stripe Checkout podľa jazyka zákazníka (Stripe pozná kód jazyka, napr. sk, cs, en, de).
	 */
	private static function locale(): string {
		$lang = strtolower( substr( I18n::current(), 0, 2 ) );
		return in_array( $lang, array( 'bg', 'cs', 'da', 'de', 'el', 'en', 'es', 'et', 'fi', 'fr', 'hr', 'hu', 'it', 'lt', 'lv', 'nl', 'pl', 'pt', 'ro', 'sk', 'sl', 'sv', 'uk' ), true ) ? $lang : 'auto';
	}

	/**
	 * Zistí, či je v nastaveniach platný tajný kľúč Stripe.
	 *
	 * @return bool True, ak kľúč vyzerá ako sk_/rk_ test alebo live.
	 */
	public static function configured(): bool {
		return (bool) preg_match( '/^(sk|rk)_(test|live)_/', (string) Settings::get( 'stripe_secret' ) );
	}

	/**
	 * Zistí, či je nastavený testovací kľúč Stripe.
	 *
	 * @return bool True pri kľúči s _test_.
	 */
	public static function test_mode(): bool {
		return str_contains( (string) Settings::get( 'stripe_secret' ), '_test_' );
	}

	/**
	 * Zavolá Stripe API a vráti dekódovanú odpoveď.
	 *
	 * @param string              $method HTTP metóda.
	 * @param string              $path   Cesta za základnou URL API.
	 * @param array<string,mixed> $body   Telo požiadavky (formulárové polia).
	 * @return array<string,mixed>|\WP_Error Dekódovaná odpoveď alebo chyba.
	 */
	private static function request( string $method, string $path, array $body = array() ) {
		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array(
				'Authorization'  => 'Bearer ' . Settings::get( 'stripe_secret' ),
				'Stripe-Version' => '2024-06-20',
			),
		);
		if ( $body ) {
			$args['body'] = $body;
		}
		$res = wp_remote_request( self::API . $path, $args );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$json = json_decode( wp_remote_retrieve_body( $res ), true );
		$code = wp_remote_retrieve_response_code( $res );
		if ( $code >= 300 ) {
			return new \WP_Error( 'rzv_stripe', 'Stripe: ' . ( $json['error']['message'] ?? 'HTTP ' . $code ) );
		}
		return $json;
	}

	/**
	 * Vytvorí Checkout Session pre čakajúcu platbu a vráti URL na presmerovanie.
	 *
	 * @param array<string,mixed> $p Riadok platby.
	 * @return string|\WP_Error URL Stripe Checkout alebo chyba.
	 */
	public static function checkout( array $p ) {
		if ( 'pending' !== $p['status'] ) {
			return new \WP_Error( 'rzv_pay', __( 'Payment has already been processed.', 'rezervacie' ) );
		}
		$name  = __( 'Payment', 'rezervacie' );
		$email = '';
		$back  = Settings::booking_url();
		if ( $p['booking_id'] ) {
			$b = Booking::get( (int) $p['booking_id'] );
			if ( ! $b || in_array( $b['status'], array( 'cancelled', 'no_show' ), true ) ) {
				return new \WP_Error( 'rzv_pay', __( 'Booking is no longer valid.', 'rezervacie' ) );
			}
			$name  = $b['service_name'] . ' – ' . wp_date( _x( 'n/j/Y H:i', 'date format', 'rezervacie' ), Db::ts( $b['start_at'] ), Db::tz() );
			$email = $b['email'];
			$back  = Booking::manage_url( $b );
		} elseif ( $p['voucher_id'] ) {
			$v = Vouchers::get( (int) $p['voucher_id'] );
			if ( ! $v || 'unpaid' !== $v['status'] ) {
				return new \WP_Error( 'rzv_pay', __( 'Voucher is no longer available for payment.', 'rezervacie' ) );
			}
			/* translators: %s: voucher name. */
			$name  = sprintf( __( 'Voucher %s', 'rezervacie' ), $v['name'] );
			$email = (string) $v['buyer_email'];
			$back  = Vouchers::url( $v );
		}
		$return = rest_url( Rest::NS . '/stripe/return' ) . '?pid=' . $p['id'] . '&k=' . Payments::sign( (int) $p['id'] ) . '&session_id={CHECKOUT_SESSION_ID}';
		$body   = array(
			'mode'                                       => 'payment',
			'line_items[0][quantity]'                    => 1,
			'line_items[0][price_data][currency]'        => 'eur',
			'line_items[0][price_data][unit_amount]'     => (int) round( (float) $p['amount'] * 100 ),
			'line_items[0][price_data][product_data][name]' => mb_substr( $name, 0, 200 ),
			'success_url'                                => $return,
			'cancel_url'                                 => add_query_arg( 'rzv_pay', 'cancel', $back ),
			'client_reference_id'                        => 'rzv-' . $p['id'],
			'metadata[rzv_payment]'                      => (string) $p['id'],
			'payment_intent_data[metadata][rzv_payment]' => (string) $p['id'],
			'locale'                                     => self::locale(),
		);
		if ( is_email( $email ) ) {
			$body['customer_email'] = $email;
		}
		$timeout = (int) Settings::get( 'payment_timeout', 30 );
		if ( $p['booking_id'] && $timeout >= 30 ) {
			$body['expires_at'] = time() + $timeout * 60; // Stripe vyžaduje min. 30 min.
		}
		$s = self::request( 'POST', 'checkout/sessions', $body );
		if ( is_wp_error( $s ) ) {
			return $s;
		}
		global $wpdb;
		$wpdb->update( Db::t( 'payments' ), array( 'provider_ref' => $s['id'] ), array( 'id' => (int) $p['id'] ) );
		return $s['url'];
	}

	/**
	 * Overenie po návrate zo Stripe (funguje aj bez webhooku).
	 *
	 * @param array<string,mixed> $p          Riadok platby.
	 * @param string              $session_id Identifikátor Checkout Session.
	 * @return bool True, ak je platba uhradená.
	 */
	public static function verify_session( array $p, string $session_id ): bool {
		if ( ! preg_match( '/^cs_[A-Za-z0-9_]+$/', $session_id ) ) {
			return false;
		}
		$s = self::request( 'GET', 'checkout/sessions/' . rawurlencode( $session_id ) );
		if ( is_wp_error( $s ) ) {
			return false;
		}
		if ( ( $s['metadata']['rzv_payment'] ?? '' ) !== (string) $p['id'] ) {
			return false;
		}
		if ( ( $s['payment_status'] ?? '' ) === 'paid' ) {
			Payments::mark_paid( (int) $p['id'], 'stripe', (string) ( $s['payment_intent'] ?? $s['id'] ) );
			return true;
		}
		return false;
	}

	/**
	 * Webhook: checkout.session.completed / async_payment_succeeded.
	 *
	 * @param \WP_REST_Request $r Požiadavka webhooku.
	 * @return array<string,bool>|\WP_Error Potvrdenie alebo chyba podpisu.
	 */
	public static function webhook( \WP_REST_Request $r ) {
		$payload = $r->get_body();
		$sig     = (string) $r->get_header( 'stripe-signature' );
		if ( ! self::verify_signature( $payload, $sig, (string) Settings::get( 'stripe_webhook_secret' ) ) ) {
			return new \WP_Error( 'rzv_sig', __( 'Invalid signature.', 'rezervacie' ), array( 'status' => 400 ) );
		}
		$e    = json_decode( $payload, true );
		$type = $e['type'] ?? '';
		$obj  = $e['data']['object'] ?? array();
		if ( in_array( $type, array( 'checkout.session.completed', 'checkout.session.async_payment_succeeded' ), true ) && ( $obj['payment_status'] ?? '' ) === 'paid' ) {
			$pid = (int) ( $obj['metadata']['rzv_payment'] ?? 0 );
			if ( $pid && Payments::get( $pid ) ) {
				Payments::mark_paid( $pid, 'stripe', (string) ( $obj['payment_intent'] ?? $obj['id'] ?? '' ) );
			}
		}
		return array( 'received' => true );
	}

	/**
	 * Overí podpis webhooku Stripe (HMAC SHA-256 s toleranciou času).
	 *
	 * @param string $payload   Surové telo požiadavky.
	 * @param string $header    Hlavička Stripe-Signature.
	 * @param string $secret    Webhook secret.
	 * @param int    $tolerance Povolená odchýlka času v sekundách.
	 * @return bool True pri platnom podpise.
	 */
	public static function verify_signature( string $payload, string $header, string $secret, int $tolerance = 300 ): bool {
		if ( '' === $secret || '' === $header ) {
			return false;
		}
		$t    = null;
		$sigs = array();
		foreach ( explode( ',', $header ) as $part ) {
			[$k, $v] = array_pad( explode( '=', trim( $part ), 2 ), 2, '' );
			if ( 't' === $k ) {
				$t = (int) $v;
			} elseif ( 'v1' === $k ) {
				$sigs[] = $v;
			}
		}
		if ( ! $t || ! $sigs || abs( time() - $t ) > $tolerance ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $t . '.' . $payload, $secret );
		foreach ( $sigs as $s ) {
			if ( hash_equals( $expected, $s ) ) {
				return true;
			}
		}
		return false;
	}
}
