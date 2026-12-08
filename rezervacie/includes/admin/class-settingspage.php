<?php
/**
 * Administračná stránka s nastaveniami pluginu.
 *
 * - Obrazovku vykreslí admin-ui/settings.js nad REST GET a POST /rzv/v1/admin/settings.
 * - Záložky, polia a ukladanie sú v jadre (Prenota\Core\Settings\Tabs a Api\SettingsApi).
 * - Táto trieda vypíše len kontajner a zaradí skript a štýl.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Kontajner a assety obrazovky Nastavenia.
 */
class SettingsPage {

	/**
	 * Zaradí skript a štýl obrazovky a odovzdá skriptu adresu REST a nonce (hook load-{stránka}).
	 */
	public static function assets(): void {
		wp_enqueue_style( 'rzv-settings', REZERVACIE_URL . 'admin-ui/settings.css', array(), REZERVACIE_VERSION );
		wp_enqueue_script( 'rzv-settings', REZERVACIE_URL . 'admin-ui/settings.js', array( 'wp-i18n' ), REZERVACIE_VERSION, true );
		wp_set_script_translations( 'rzv-settings', 'rezervacie', REZERVACIE_DIR . 'languages' );
		$host = array(
			'api'   => esc_url_raw( rest_url( 'rzv/v1' ) ),
			'nonce' => wp_create_nonce( 'wp_rest' ),
			// Ako wp.apiFetch: texty a chyby z REST v jazyku používateľa.
			'query' => '?_locale=user',
		);
		wp_add_inline_script( 'rzv-settings', 'window.rzvSettingsHost = ' . wp_json_encode( $host ) . ';', 'before' );
	}

	/**
	 * Vypíše kontajner stránky nastavení; záložky a formulár doplní skript.
	 */
	public static function render(): void {
		echo '<div class="wrap rzv-admin" id="rzv-settings"><h1>' . esc_html__( 'Booking settings', 'rezervacie' ) . '</h1><p>' . esc_html__( 'Loading…', 'rezervacie' ) . '</p></div>';
	}
}
