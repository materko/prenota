<?php
/**
 * Šifrovanie hesiel a tokenov kalendárov – fasáda nad jadrom.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Symetrické šifrovanie (libsodium) kľúčom odvodeným zo soli WordPressu.
 * Kód je v jadre: Prenota\Core\Security\Secrets.
 */
class Secrets {

	const PREFIX = \Prenota\Core\Security\Secrets::PREFIX;

	/**
	 * Zašifruje hodnotu na uloženie.
	 *
	 * @param string $plain Čitateľná hodnota.
	 * @return string Zašifrovaná hodnota s prefixom verzie, prázdny reťazec pre prázdny vstup.
	 */
	public static function encrypt( string $plain ): string {
		return self::core()->encrypt( $plain );
	}

	/**
	 * Dešifruje uloženú hodnotu.
	 *
	 * @param string $stored Hodnota z databázy.
	 * @return string Čitateľná hodnota, prázdny reťazec ak sa nedá dešifrovať (napr. po zmene solí).
	 */
	public static function decrypt( string $stored ): string {
		return self::core()->decrypt( $stored );
	}

	/**
	 * Šifrovanie jadra s kľúčom zo soli WordPressu.
	 *
	 * @return \Prenota\Core\Security\Secrets
	 */
	private static function core(): \Prenota\Core\Security\Secrets {
		return new \Prenota\Core\Security\Secrets( wp_salt( 'auth' ) );
	}
}
