<?php
/**
 * Odber rezervácií vo formáte .ics pre ľubovoľný kalendár (Outlook, Apple, Google, Thunderbird…).
 *
 * @package Rezervacie
 */

namespace Rezervacie\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Verejný koncový bod ?rzv_ical=<pracovník>-<token> chránený tajným tokenom.
 *
 * Zostavenie obsahu kalendára je v jadre (Manager::feed()), táto trieda len overí tvar vstupu a vypíše hlavičky.
 */
class Feed {

	/**
	 * Pripojí obsluhu odberu.
	 */
	public static function init(): void {
		add_action( 'init', array( self::class, 'serve' ), 5 );
	}

	/**
	 * Ak požiadavka obsahuje platný token odberu, vypíše kalendár a skončí.
	 */
	public static function serve(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verejný odber chránený vlastným tajným tokenom.
		$raw = isset( $_GET['rzv_ical'] ) ? sanitize_text_field( wp_unslash( $_GET['rzv_ical'] ) ) : '';
		if ( '' === $raw ) {
			return;
		}
		if ( ! preg_match( '/^(\d+)-([a-f0-9]{32})(\.ics)?$/', $raw, $m ) ) {
			status_header( 404 );
			exit;
		}
		$ics = Manager::feed( (int) $m[1], $m[2] );
		if ( null === $ics ) {
			status_header( 404 );
			exit;
		}
		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: inline; filename="rezervacie.ics"' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/calendar, hodnoty escapuje Ical::build() podľa RFC 5545.
		echo $ics;
		exit;
	}
}
