<?php
/**
 * Zákazníci – fasáda nad Prenota\Core\Domain\Customers.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Správa zákazníkov rezervačného systému.
 */
class Customers {

	/**
	 * Overí údaje zákazníka. Admin môže zadať existujúce customer_id.
	 *
	 * @param array<string,mixed> $d     Vstupné údaje (first_name, last_name, email, phone, marketing, customer_id).
	 * @param bool                $admin Či ide o administrátora (mäkšie požiadavky).
	 * @return array<string,mixed>|\WP_Error Vyčistené údaje zákazníka (s `id` ak už existuje) alebo chyba.
	 */
	public static function validate( array $d, bool $admin ) {
		return Bridge\Errors::call( fn() => self::core()->validate( $d, $admin ) );
	}

	/**
	 * Nájde zákazníka podľa e-mailu, a ak e-mail chýba, podľa telefónu.
	 *
	 * @param string $email E-mail zákazníka.
	 * @param string $phone Telefónne číslo zákazníka.
	 * @return array<string,mixed>|null Riadok zákazníka alebo null.
	 */
	public static function find( string $email, string $phone ): ?array {
		return self::core()->find( $email, $phone );
	}

	/**
	 * Vloží alebo aktualizuje zákazníka, vráti ID.
	 *
	 * @param array<string,mixed> $c Údaje zákazníka (výstup validate()).
	 * @return int ID zákazníka.
	 */
	public static function upsert( array $c ): int {
		return self::core()->upsert( $c );
	}

	/**
	 * Normalizuje telefónne číslo na medzinárodný formát (slovenské 0xxx → +421xxx).
	 *
	 * @param string $p Zadané telefónne číslo.
	 * @return string Normalizované číslo.
	 */
	public static function phone( string $p ): string {
		return self::core()->phone( $p );
	}

	/**
	 * Štatistiky zákazníka: počet rezervácií podľa stavu, tržby a posledná návšteva.
	 *
	 * @param int $id ID zákazníka.
	 * @return array<string,mixed> Riadok so súčtami (total, completed, no_show, cancelled, revenue, last_visit).
	 */
	public static function stats( int $id ): array {
		return self::core()->stats( $id );
	}

	/**
	 * Doména zákazníkov v jadre.
	 */
	private static function core(): \Prenota\Core\Domain\Customers {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Domain\Customers::class );
	}
}
