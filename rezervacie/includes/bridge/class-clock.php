<?php
/**
 * Hodiny jadra podľa WordPressu.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

defined( 'ABSPATH' ) || exit;

/**
 * Aktuálny čas a pásmo webu z nastavení WordPressu.
 */
final class Clock implements \Prenota\Core\Port\Clock {

	/**
	 * Aktuálny čas ako Unix timestamp.
	 */
	public function now(): int {
		return time();
	}

	/**
	 * Pásmo webu (Nastavenia → Všeobecné).
	 */
	public function timezone(): \DateTimeZone {
		return wp_timezone();
	}
}
