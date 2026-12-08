<?php
/**
 * Strom kategórií a služieb pre editor „Služby a kategórie“ (všetko na jednej obrazovke).
 *
 * @package Rezervacie
 */

namespace Rezervacie;

use Prenota\Core\Catalog\Tree as CoreTree;

defined( 'ABSPATH' ) || exit;

/**
 * Fasáda nad Prenota\Core\Catalog\Tree (cenník a kontrolu dodá Bridge\CatalogExtras).
 */
class Tree {

	/**
	 * Celý strom.
	 *
	 * @return array<string,mixed> Kľúče rev, categories, uncategorized, cennik, counts, currency.
	 */
	public static function get(): array {
		return self::core()->get();
	}

	/**
	 * Uloží celý strom naraz. Záznamy s id > 0 sa aktualizujú, ostatné sa vytvoria; čo v strome chýba, sa odstráni
	 * (služba s rezerváciami alebo z cenníka sa len deaktivuje).
	 *
	 * @param array<string,mixed> $tree Strom z editora.
	 * @return array<string,mixed>|\WP_Error Nový strom (+ kľúč notes) alebo chyba (stav 400 alebo 409).
	 */
	public static function save( array $tree ) {
		return Bridge\Errors::call( fn() => self::core()->save( $tree ) );
	}

	/**
	 * Zvýši revíziu stromu (po každej zmene služieb mimo editora, aby editor odmietol zastarané uloženie).
	 */
	public static function bump(): void {
		self::core()->bump();
	}

	/**
	 * Strom v jadre.
	 */
	private static function core(): CoreTree {
		return Bridge\Wp::kernel()->get( CoreTree::class );
	}
}
