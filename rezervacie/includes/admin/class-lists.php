<?php
/**
 * Administrácia: skripty zoznamov a synchronizácie kalendárov nad REST jadra.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Zaradí admin-ui/lists.js (rezervácie, čakacia listina, hodnotenia, kontrola) alebo admin-ui/sync.js.
 */
class Lists {

	/**
	 * Zaradí skript stránky a odovzdá mu adresu REST, nonce a adresu stránky (hook load-{stránka}).
	 *
	 * @param string $page Slug stránky (rzv-bookings, rzv-waitlist, rzv-ratings, rzv-health alebo rzv-sync).
	 */
	public static function assets( string $page ): void {
		$host = array(
			'api'    => esc_url_raw( rest_url( 'rzv/v1' ) ),
			'nonce'  => wp_create_nonce( 'wp_rest' ),
			// Ako wp.apiFetch: texty a chyby z REST v jazyku používateľa.
			'query'  => '?_locale=user',
			'page'   => admin_url( 'admin.php?page=' . $page ),
			'screen' => $page,
		);
		$file = 'rzv-sync' === $page ? 'sync' : 'lists';
		$var  = 'rzv-sync' === $page ? 'rzvSyncHost' : 'rzvListsHost';
		wp_enqueue_script( 'rzv-' . $file, REZERVACIE_URL . 'admin-ui/' . $file . '.js', array( 'wp-i18n' ), REZERVACIE_VERSION, true );
		wp_set_script_translations( 'rzv-' . $file, 'rezervacie', REZERVACIE_DIR . 'languages' );
		wp_add_inline_script( 'rzv-' . $file, 'window.' . $var . ' = ' . wp_json_encode( $host ) . ';', 'before' );
	}

	/**
	 * Funkcia pre hook load-{stránka}, ktorá zaradí skript stránky.
	 *
	 * @param string $page Slug stránky.
	 * @return callable
	 */
	public static function loader( string $page ): callable {
		return function () use ( $page ) {
			self::assets( $page );
		};
	}
}
