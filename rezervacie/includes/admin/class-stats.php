<?php
/**
 * Administrácia: štatistiky rezervácií, tržieb, pracovníkov a služieb.
 *
 * - Dáta stránky zostaví jadro (Prenota\Core\Admin\Stats\StatsPage, trasa GET /admin/stats).
 * - Stránku vykreslí admin-ui/stats.js; PHP vypíše len kontajner a zaradí skript.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Štatistiky: kontajner stránky a skript admin-ui.
 */
class Stats {

	/**
	 * Vypíše kontajner stránky Štatistiky; obsah doplní admin-ui/stats.js.
	 *
	 * @return void
	 */
	public static function render(): void {
		echo '<div class="wrap rzv-admin rzv-stats" id="rzv-stats"></div>';
	}

	/**
	 * Zaradí skript stránky a odovzdá mu adresu REST, nonce a adresu stránky (hook load-{stránka}).
	 *
	 * @return void
	 */
	public static function assets(): void {
		$host = array(
			'api'   => esc_url_raw( rest_url( 'rzv/v1' ) ),
			'nonce' => wp_create_nonce( 'wp_rest' ),
			// Ako wp.apiFetch: texty a chyby z REST v jazyku používateľa.
			'query' => '?_locale=user',
			'page'  => admin_url( 'admin.php?page=rzv-stats' ),
		);
		wp_enqueue_script( 'rzv-stats', REZERVACIE_URL . 'admin-ui/stats.js', array( 'wp-i18n' ), REZERVACIE_VERSION, true );
		wp_set_script_translations( 'rzv-stats', 'rezervacie', REZERVACIE_DIR . 'languages' );
		wp_add_inline_script( 'rzv-stats', 'window.rzvStatsHost = ' . wp_json_encode( $host ) . ';', 'before' );
	}
}
