<?php
/**
 * Štítky zákazníkov (VIP, zábudlivý, alergia…).
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Štítky zákazníkov: číselník so farbou a priradenie k zákazníkom.
 */
class Tags {

	/**
	 * Všetky štítky podľa ID.
	 *
	 * @return array<int,array<string,mixed>> Štítky (id, name, color, alert, note).
	 */
	public static function all(): array {
		return self::core()->all();
	}

	/**
	 * Zneplatní medzipamäť (po zmene číselníka).
	 */
	public static function flush(): void {
		self::core()->flush();
	}

	/**
	 * Štítky jedného zákazníka.
	 *
	 * @param int $customer_id ID zákazníka.
	 * @return array<int,array<string,mixed>> Zoznam štítkov.
	 */
	public static function for_customer( int $customer_id ): array {
		return self::core()->forCustomer( $customer_id );
	}

	/**
	 * Mapa zákazník => štítky (pre kalendár a zoznamy).
	 *
	 * @return array<int,array<int,array<string,mixed>>> Mapa ID zákazníka => zoznam štítkov.
	 */
	public static function map(): array {
		return self::core()->map();
	}

	/**
	 * Priradí zákazníkovi štítky podľa názvov; chýbajúce štítky založí.
	 *
	 * @param int      $customer_id ID zákazníka.
	 * @param string[] $names       Názvy štítkov.
	 */
	public static function set_names( int $customer_id, array $names ): void {
		self::core()->setNames( $customer_id, $names );
	}

	/**
	 * HTML farebných štítkov.
	 *
	 * @param array<int,array<string,mixed>> $tags Zoznam štítkov.
	 * @return string HTML (escapované).
	 */
	public static function badges( array $tags ): string {
		return self::core()->badges( $tags );
	}

	/**
	 * Doména štítkov zákazníkov v jadre.
	 */
	private static function core(): \Prenota\Core\Domain\Tags {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Domain\Tags::class );
	}
}
