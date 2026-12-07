<?php
/**
 * Výpočet ceny rezervácie – fasáda nad Prenota\Core\Domain\Pricing.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Výpočet ceny rezervácie: služba + doplnky − zľavový kód − poukážka, a koľko treba zaplatiť online.
 */
class Pricing {

	/**
	 * Vypočíta cenovú ponuku rezervácie vrátane zliav, poukážky a sumy na online úhradu.
	 *
	 * @param int               $service_id ID služby.
	 * @param int[]             $addon_ids  ID vybraných doplnkov.
	 * @param array<int,string> $codes      Zadané kódy (zľavový kód a/alebo poukážka).
	 * @param string            $email      E-mail zákazníka (pre limity kupónu a vernostnú zľavu).
	 * @param bool              $admin      Admin režim bez online platby.
	 * @return array<string,mixed>|\WP_Error Ponuka (base, discount, total, pay_online, applied, …) alebo chyba.
	 */
	public static function quote( int $service_id, array $addon_ids, array $codes, string $email = '', bool $admin = false ) {
		return Bridge\Errors::call( fn() => self::core()->quote( $service_id, $addon_ids, $codes, $email, $admin ) );
	}

	/**
	 * Po uložení rezervácie: započítať kód a čerpanie poukážky.
	 *
	 * @param array<string,mixed> $b Uložená rezervácia (potrebné `id`).
	 * @param array<string,mixed> $q Ponuka z quote().
	 * @return void
	 */
	public static function commit( array $b, array $q ): void {
		self::core()->commit( $b, $q );
	}

	/**
	 * Pri zrušení rezervácie: vrátiť kód a poukážku.
	 *
	 * @param array<string,mixed> $b Rezervácia, ktorá sa ruší.
	 * @return void
	 */
	public static function release( array $b ): void {
		self::core()->release( $b );
	}

	/**
	 * Koľko ešte zostáva zaplatiť.
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 * @return float Nedoplatok (nikdy záporný).
	 */
	public static function due( array $b ): float {
		return self::core()->due( $b );
	}

	/**
	 * Celková cena rezervácie po zľavách a poukážke.
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 * @return float Celková suma na úhradu.
	 */
	public static function total( array $b ): float {
		return self::core()->total( $b );
	}

	/**
	 * Doména výpočtu ceny v jadre.
	 */
	private static function core(): \Prenota\Core\Domain\Pricing {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Domain\Pricing::class );
	}
}
