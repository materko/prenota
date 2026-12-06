<?php
/**
 * Interné hodnoty jadra cez voľby WordPressu.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

defined( 'ABSPATH' ) || exit;

/**
 * Voľby get_option a update_option bez automatického načítania.
 */
final class Options implements \Prenota\Core\Port\Options {

	/**
	 * Uložená hodnota.
	 *
	 * @param string $name     Meno voľby.
	 * @param mixed  $fallback Hodnota, ak voľba neexistuje.
	 * @return mixed
	 */
	public function get( string $name, mixed $fallback = null ): mixed {
		return get_option( $name, $fallback );
	}

	/**
	 * Uloží hodnotu.
	 *
	 * @param string $name  Meno voľby.
	 * @param mixed  $value Hodnota.
	 */
	public function set( string $name, mixed $value ): void {
		update_option( $name, $value, false );
	}
}
