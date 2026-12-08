<?php
/**
 * Čistenie hodnôt nastavení funkciami WordPressu.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

defined( 'ABSPATH' ) || exit;

/**
 * Rovnaké čistenie ako pôvodná obrazovka Nastavenia: sanitize_text_field, sanitize_email, esc_url_raw a ďalšie.
 */
class Sanitizer extends \Prenota\Core\Settings\Sanitizer {

	/**
	 * Jeden riadok textu (sanitize_text_field).
	 *
	 * @param string $value Vstup.
	 */
	public function text( string $value ): string {
		return sanitize_text_field( $value );
	}

	/**
	 * Viacriadkový text (sanitize_textarea_field).
	 *
	 * @param string $value Vstup.
	 */
	public function textarea( string $value ): string {
		return sanitize_textarea_field( $value );
	}

	/**
	 * E-mailová adresa (sanitize_email).
	 *
	 * @param string $value Vstup.
	 */
	public function email( string $value ): string {
		return sanitize_email( $value );
	}

	/**
	 * Adresa na uloženie (esc_url_raw).
	 *
	 * @param string             $value     Vstup.
	 * @param array<string>|null $protocols Povolené protokoly; null znamená wp_allowed_protocols().
	 */
	public function url( string $value, ?array $protocols = null ): string {
		return esc_url_raw( $value, $protocols );
	}

	/**
	 * Farba #rgb alebo #rrggbb (sanitize_hex_color), inak prázdny reťazec.
	 *
	 * @param string $value Vstup.
	 */
	public function hexColor( string $value ): string {
		return (string) sanitize_hex_color( $value );
	}
}
