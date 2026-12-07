<?php
/**
 * Doplnkové služby – fasáda nad Prenota\Core\Domain\Addons.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Doplnok sa ponúka pri službe, ak je k nej priradený, alebo ak má rozsah „všetky služby / prenájmy / všetko“.
 */
class Addons {

	/**
	 * Popisy hodnôt (APPLIES) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function applies(): array {
		return self::core()->applies();
	}

	/**
	 * Mapa služba => ID doplnkov (priradené + podľa rozsahu). Len aktívne doplnky.
	 *
	 * @return array<int,int[]> Mapa ID služby => zoznam ID doplnkov.
	 */
	public static function map(): array {
		return self::core()->map();
	}

	/**
	 * ID doplnkov povolených pri jednej službe.
	 *
	 * @param int $service_id ID služby.
	 * @return int[] Zoznam ID doplnkov.
	 */
	public static function for_service( int $service_id ): array {
		return self::core()->forService( $service_id );
	}

	/**
	 * Doména doplnkov v jadre.
	 */
	private static function core(): \Prenota\Core\Domain\Addons {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Domain\Addons::class );
	}
}
