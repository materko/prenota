<?php
/**
 * Zľavové kódy – fasáda nad Prenota\Core\Domain\Coupons.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Zľavové kódy – pre rezervácie, poukážky alebo oboje.
 */
class Coupons {

	/**
	 * Popisy hodnôt (TYPES) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function types(): array {
		return self::core()->types();
	}
	/**
	 * Popisy hodnôt (SCOPES) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function scopes(): array {
		return self::core()->scopes();
	}

	/**
	 * Nájde zľavový kód podľa (normalizovaného) kódu.
	 *
	 * @param string $code Zadaný kód.
	 * @return array<string,mixed>|null Riadok kupónu alebo null.
	 */
	public static function find( string $code ): ?array {
		return self::core()->find( $code );
	}

	/**
	 * Normalizuje kód: odstráni medzery a prevedie na veľké písmená.
	 *
	 * @param string $code Zadaný kód.
	 * @return string Normalizovaný kód.
	 */
	public static function normalize( string $code ): string {
		return self::core()->normalize( $code );
	}

	/**
	 * Overí kód a vráti výšku zľavy.
	 *
	 * @param array<string,mixed> $c          Riadok kupónu.
	 * @param string              $scope      Kde sa kód uplatňuje: bookings|vouchers.
	 * @param float               $amount     Suma, z ktorej sa zľava počíta.
	 * @param int                 $service_id ID služby (pri rezerváciách, 0 = bez kontroly).
	 * @param string              $email      E-mail zákazníka pre limit použití na zákazníka.
	 * @return float|\WP_Error Výška zľavy alebo chyba s dôvodom.
	 */
	public static function discount( array $c, string $scope, float $amount, int $service_id = 0, string $email = '' ) {
		return Bridge\Errors::call( fn() => self::core()->discount( $c, $scope, $amount, $service_id, $email ) );
	}

	/**
	 * Zvýši (alebo zníži) počítadlo použití kódu, nikdy pod nulu.
	 *
	 * @param string $code  Kód kupónu.
	 * @param int    $delta Zmena počtu použití (záporná pri vrátení).
	 * @return void
	 */
	public static function count_use( string $code, int $delta = 1 ): void {
		self::core()->countUse( $code, $delta );
	}

	/**
	 * Textový popis zľavy kupónu (percentá alebo suma).
	 *
	 * @param array<string,mixed> $c Riadok kupónu.
	 * @return string Popis, napr. "10 %" alebo "5,00 €".
	 */
	public static function label( array $c ): string {
		return self::core()->label( $c );
	}

	/**
	 * Doména zľavových kódov v jadre.
	 */
	private static function core(): \Prenota\Core\Domain\Coupons {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Domain\Coupons::class );
	}
}
