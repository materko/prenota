<?php
/**
 * Šifrovanie prístupových údajov ku kalendárom uložených v databáze.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Symetrické šifrovanie (libsodium) kľúčom odvodeným zo soli WordPressu.
 *
 * Záloha databázy bez wp-config.php tak neobsahuje čitateľné heslá ani tokeny.
 */
class Secrets {

	const PREFIX = 'v1:';

	/**
	 * Zašifruje hodnotu na uloženie.
	 *
	 * @param string $plain Čitateľná hodnota.
	 * @return string Zašifrovaná hodnota s prefixom verzie, prázdny reťazec pre prázdny vstup.
	 */
	public static function encrypt( string $plain ): string {
		if ( '' === $plain ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binárny šifrovaný text do textového stĺpca.
		return self::PREFIX . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
	}

	/**
	 * Dešifruje uloženú hodnotu.
	 *
	 * @param string $stored Hodnota z databázy.
	 * @return string Čitateľná hodnota, prázdny reťazec ak sa nedá dešifrovať (napr. po zmene solí).
	 */
	public static function decrypt( string $stored ): string {
		if ( 0 !== strpos( $stored, self::PREFIX ) ) {
			return '';
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- opak encrypt().
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$plain = sodium_crypto_secretbox_open(
			substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			self::key()
		);
		return false === $plain ? '' : $plain;
	}

	/**
	 * Kľúč odvodený zo soli WordPressu.
	 *
	 * @return string 32 bajtov.
	 */
	private static function key(): string {
		return hash( 'sha256', 'rezervacie-sync|' . wp_salt( 'auth' ), true );
	}
}
