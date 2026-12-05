<?php
/**
 * Kódovač PAY by square (QR platba) – fasáda nad jadrom.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * PAY by square. Kód je v jadre: Prenota\Core\Payment\PayBySquare.
 */
class PayBySquare {

	/**
	 * Zakóduje platobné údaje do reťazca PAY by square.
	 *
	 * @param array<string,mixed> $p Polia: iban, amount, vs, ks, ss, note, due (Y-m-d), name (príjemca), bic, currency.
	 * @return string Reťazec base32hex na vloženie do QR kódu.
	 */
	public static function encode( array $p ): string {
		return \Prenota\Core\Payment\PayBySquare::encode( $p );
	}

	/**
	 * Formátuje sumu bez zbytočných núl (max. 2 desatinné miesta).
	 *
	 * @param float $a Suma.
	 * @return string Suma ako reťazec.
	 */
	public static function amount( float $a ): string {
		return \Prenota\Core\Payment\PayBySquare::amount( $a );
	}

	/**
	 * Odstráni diakritiku a tabulátory.
	 *
	 * @param string $s   Vstupný text.
	 * @param int    $max Maximálna dĺžka.
	 * @return string Očistený text.
	 */
	public static function clean( string $s, int $max ): string {
		return \Prenota\Core\Payment\PayBySquare::clean( $s, $max );
	}

	/**
	 * Overí IBAN kontrolným súčtom mod 97.
	 *
	 * @param string $iban IBAN (môže obsahovať medzery).
	 * @return bool True, ak je IBAN platný.
	 */
	public static function iban_valid( string $iban ): bool {
		return \Prenota\Core\Payment\PayBySquare::ibanValid( $iban );
	}
}
