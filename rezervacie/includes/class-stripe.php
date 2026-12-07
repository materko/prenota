<?php
/**
 * Platby cez Stripe Checkout (REST API bez SDK) – fasáda nad Prenota\Core\Domain\Stripe.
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
	 * Zistí, či je v nastaveniach platný tajný kľúč Stripe.
	 *
	 * @return bool True, ak kľúč vyzerá ako sk_/rk_ test alebo live.
	 */
	public static function configured(): bool {
		return self::core()->configured();
	}

	/**
	 * Zistí, či je nastavený testovací kľúč Stripe.
	 *
	 * @return bool True pri kľúči s _test_.
	 */
	public static function test_mode(): bool {
		return self::core()->testMode();
	}

	/**
	 * Vytvorí Checkout Session pre čakajúcu platbu a vráti URL na presmerovanie.
	 *
	 * @param array<string,mixed> $p Riadok platby.
	 * @return string|\WP_Error URL Stripe Checkout alebo chyba.
	 */
	public static function checkout( array $p ) {
		return Bridge\Errors::call( fn() => self::core()->checkout( $p ) );
	}

	/**
	 * Overenie po návrate zo Stripe (funguje aj bez webhooku).
	 *
	 * @param array<string,mixed> $p          Riadok platby.
	 * @param string              $session_id Identifikátor Checkout Session.
	 * @return bool True, ak je platba uhradená.
	 */
	public static function verify_session( array $p, string $session_id ): bool {
		return self::core()->verifySession( $p, $session_id );
	}

	/**
	 * Webhook: checkout.session.completed / async_payment_succeeded.
	 *
	 * @param \WP_REST_Request $r Požiadavka webhooku.
	 * @return array<string,bool>|\WP_Error Potvrdenie alebo chyba podpisu.
	 */
	public static function webhook( \WP_REST_Request $r ) {
		return Bridge\Errors::call(
			fn() => self::core()->webhook( (string) $r->get_body(), (string) $r->get_header( 'stripe-signature' ) )
		);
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
		return self::core()->verifySignature( $payload, $header, $secret, $tolerance );
	}

	/**
	 * Doména Stripe v jadre.
	 */
	private static function core(): \Prenota\Core\Domain\Stripe {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Domain\Stripe::class );
	}
}
