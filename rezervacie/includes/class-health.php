<?php
/**
 * Kontrola úplnosti – fasáda nad jadrom.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

use Prenota\Core\Admin\Health\Health as CoreHealth;

defined( 'ABSPATH' ) || exit;

/**
 * Logika kontroly je v jadre: Prenota\Core\Admin\Health\Health.
 * Napojenie na cenník a stav stránky rezervácie dodá Bridge\HealthExtras.
 */
class Health {

	/**
	 * Popisy úrovní v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function levels(): array {
		return self::core()->levels();
	}

	/**
	 * Zoznam nálezov.
	 *
	 * Nález: level, code, type (service|addon|worker|field|category|cennik|settings), id, title, msg, url, quick (duration|price|''), value.
	 *
	 * @param bool $fresh Ignorovať medzipamäť.
	 * @return array<int,array<string,mixed>> Nálezy zoradené podľa závažnosti.
	 */
	public static function issues( bool $fresh = false ): array {
		return self::core()->issues( $fresh );
	}

	/**
	 * Počty nálezov podľa úrovne.
	 *
	 * @return array{error:int,warn:int,info:int} Počty.
	 */
	public static function counts(): array {
		return self::core()->counts();
	}

	/**
	 * Nálezy pre služby podľa ID (do editora Služby a kategórie).
	 *
	 * @return array<int,array<int,array{level:string,msg:string}>> Mapa ID služby => nálezy.
	 */
	public static function by_service(): array {
		return self::core()->byService();
	}

	/**
	 * Kontrola jadra (jedna inštancia na požiadavku, s medzipamäťou nálezov).
	 */
	private static function core(): CoreHealth {
		return Bridge\Wp::kernel()->get( CoreHealth::class );
	}
}
