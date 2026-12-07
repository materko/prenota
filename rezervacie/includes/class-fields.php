<?php
/**
 * Doplňujúce otázky vo formulári rezervácie.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Otázky vo formulári: otvorené (text), výberové (select/radio/checkbox/áno-nie) a overovacie
 * (potvrdenie zaškrtnutím alebo výberová otázka s požadovanou odpoveďou).
 */
class Fields {

	/**
	 * Popisy hodnôt (TYPES) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function types(): array {
		return self::core()->types();
	}

	/**
	 * Popisy hodnôt (APPLIES) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function applies(): array {
		return self::core()->applies();
	}

	/**
	 * Aktívne otázky, ktoré sa zobrazia pri danej službe (podľa rozsahu + priradené).
	 *
	 * @param int $service_id ID služby.
	 * @return array<int,array<string,mixed>> Zoznam otázok vo verejnom tvare.
	 */
	public static function for_service( int $service_id ): array {
		return self::core()->forService( $service_id );
	}

	/**
	 * Prevedie riadok otázky na tvar pre formulár.
	 *
	 * @param array<string,mixed> $f Riadok otázky z databázy.
	 * @return array<string,mixed> Verejný tvar otázky.
	 */
	public static function public( array $f ): array {
		return self::core()->public( $f );
	}

	/**
	 * Overí a vyčistí odpovede zákazníka na otázky služby.
	 *
	 * @param int                 $service_id ID služby.
	 * @param array<string,mixed> $answers    Odpovede podľa ID otázky.
	 * @param bool                $admin      Admin môže vynechať povinné aj overovacie otázky.
	 * @return array<int,array<string,mixed>>|\WP_Error Zoznam [{id,label,value}] alebo chyba.
	 */
	public static function validate( int $service_id, array $answers, bool $admin ) {
		return Bridge\Errors::call( fn() => self::core()->validate( $service_id, $answers, $admin ) );
	}

	/**
	 * Doména otázok formulára v jadre.
	 */
	private static function core(): \Prenota\Core\Domain\Fields {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Domain\Fields::class );
	}
}
