<?php
/**
 * Formát dátumu a čísla jadra cez WordPress.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

defined( 'ABSPATH' ) || exit;

/**
 * Dátum cez wp_date (mená dní a mesiacov z WP_Locale), číslo cez number_format_i18n.
 */
final class Formatter implements \Prenota\Core\Port\Formatter {

	/**
	 * Dátum v pásme webu.
	 *
	 * @param string $format    Formát PHP date().
	 * @param int    $timestamp Čas.
	 */
	public function date( string $format, int $timestamp ): string {
		return (string) wp_date( $format, $timestamp, wp_timezone() );
	}

	/**
	 * Číslo podľa jazyka webu.
	 *
	 * @param float $value    Hodnota.
	 * @param int   $decimals Počet desatinných miest.
	 */
	public function number( float $value, int $decimals = 0 ): string {
		return number_format_i18n( $value, $decimals );
	}
}
