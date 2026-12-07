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
	 * Ak požiadavka obsahuje token odberu, vypíše kalendár (alebo 404 pri neplatnom tvare/tokene) a skončí.
	 */
	public static function serve(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verejný odber chránený vlastným tajným tokenom.
		$raw = isset( $_GET['rzv_ical'] ) ? sanitize_text_field( wp_unslash( $_GET['rzv_ical'] ) ) : '';
		if ( '' === $raw ) {
			return;
		}
		\Rezervacie\Bridge\Page::send( Manager::feed_page( $raw ) );
	}
}
