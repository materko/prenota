<?php
/**
 * Vernostný program – fasáda nad Prenota\Core\Domain\Loyalty.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Vernostný program – úrovne podľa počtu návštev alebo útraty, každá úroveň má % zľavu.
 * Návšteva = zrealizovaná rezervácia (alebo potvrdená, ktorej termín už prebehol).
 */
class Loyalty {

	/**
	 * Či je vernostný program zapnutý a má nastavenú aspoň jednu úroveň.
	 *
	 * @return bool True, ak je program aktívny.
	 */
	public static function enabled(): bool {
		return self::core()->enabled();
	}

	/**
	 * Úrovne zoradené od najnižšej.
	 *
	 * @return array<int,array<string,mixed>> Zoznam úrovní (name, min, discount).
	 */
	public static function levels(): array {
		return self::core()->levels();
	}

	/**
	 * Počet návštev a útrata zákazníka.
	 *
	 * @param int $customer_id ID zákazníka.
	 * @return array{visits:int,spend:float} Počet návštev a súčet útraty.
	 */
	public static function progress( int $customer_id ): array {
		return self::core()->progress( $customer_id );
	}

	/**
	 * Aktuálna vernostná úroveň zákazníka a čo mu chýba do ďalšej.
	 *
	 * @param int $customer_id ID zákazníka.
	 * @return array<string,mixed>|null ['name','discount','value','visits','spend','next' => ['name','min','missing']|null] alebo null, ak program nie je aktívny.
	 */
	public static function for_customer( int $customer_id ): ?array {
		return self::core()->forCustomer( $customer_id );
	}

	/**
	 * Vernostná úroveň zákazníka podľa e-mailu.
	 *
	 * @param string $email E-mail zákazníka.
	 * @return array<string,mixed>|null Údaje ako vo for_customer() alebo null.
	 */
	public static function for_email( string $email ): ?array {
		return self::core()->forEmail( $email );
	}

	/**
	 * Slovný popis úrovne a toho, čo chýba do ďalšej.
	 *
	 * @param array<string,mixed>|null $l Výstup for_customer() / for_email().
	 * @return string Popis alebo prázdny reťazec.
	 */
	public static function describe( ?array $l ): string {
		return self::core()->describe( $l );
	}

	/**
	 * Formátuje číslo s desatinnou čiarkou bez zbytočných núl.
	 *
	 * @param float $n Číslo.
	 * @return string Formátované číslo.
	 */
	public static function num( float $n ): string {
		return self::core()->num( $n );
	}

	/**
	 * Doména vernostného programu v jadre.
	 */
	private static function core(): \Prenota\Core\Domain\Loyalty {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Domain\Loyalty::class );
	}
}
