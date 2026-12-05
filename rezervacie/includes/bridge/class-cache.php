<?php
/**
 * Krátkodobá pamäť jadra cez transienty.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

defined( 'ABSPATH' ) || exit;

/**
 * Transienty WordPressu. Uložené false sa číta ako null.
 */
final class Cache implements \Prenota\Core\Port\Cache {

	/**
	 * Uložená hodnota alebo null.
	 *
	 * @param string $key Kľúč.
	 * @return mixed
	 */
	public function get( string $key ): mixed {
		$value = get_transient( $key );
		return false === $value ? null : $value;
	}

	/**
	 * Uloží hodnotu.
	 *
	 * @param string $key   Kľúč.
	 * @param mixed  $value Hodnota.
	 * @param int    $ttl   Platnosť v sekundách.
	 */
	public function set( string $key, mixed $value, int $ttl ): void {
		set_transient( $key, $value, max( 1, $ttl ) );
	}

	/**
	 * Odstráni hodnotu.
	 *
	 * @param string $key Kľúč.
	 */
	public function delete( string $key ): void {
		delete_transient( $key );
	}
}
