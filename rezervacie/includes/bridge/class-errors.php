<?php
/**
 * Prevod chýb jadra na chyby WordPressu.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

use Prenota\Core\DomainError;

defined( 'ABSPATH' ) || exit;

/**
 * DomainError ↔ WP_Error s rovnakým kódom, správou a stavom HTTP.
 */
final class Errors {

	/**
	 * WP_Error z chyby jadra. Stav sa uloží do údajov ako 'status' (REST ho použije ako kód HTTP); bez stavu a údajov sú údaje prázdne.
	 *
	 * @param DomainError $e Chyba jadra.
	 */
	public static function wp( DomainError $e ): \WP_Error {
		$data = $e->data();
		if ( null !== $e->status() ) {
			$data = array( 'status' => $e->status() ) + $data;
		}
		return $data ? new \WP_Error( $e->errorCode(), $e->getMessage(), $data ) : new \WP_Error( $e->errorCode(), $e->getMessage() );
	}

	/**
	 * Spustí $callback a chybu jadra vráti ako WP_Error (fasády tried pluginu).
	 *
	 * @param callable $callback Volanie jadra.
	 * @return mixed|\WP_Error Výsledok alebo chyba.
	 */
	public static function call( callable $callback ) {
		try {
			return $callback();
		} catch ( DomainError $e ) {
			return self::wp( $e );
		}
	}
}
