<?php
/**
 * Zámok jadra cez GET_LOCK v databáze WordPressu.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

defined( 'ABSPATH' ) || exit;

/**
 * Pomenovaný zámok MySQL (platí pre všetky procesy webu).
 */
final class Lock implements \Prenota\Core\Port\Lock {

	/**
	 * Získa zámok.
	 *
	 * @param string $name    Meno zámku.
	 * @param int    $timeout Čakanie v sekundách.
	 */
	public function acquire( string $name, int $timeout = 10 ): bool {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Uvoľní zámok.
	 *
	 * @param string $name Meno zámku.
	 */
	public function release( string $name ): void {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
