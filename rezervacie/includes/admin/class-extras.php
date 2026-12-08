<?php
/**
 * Administrácia: hodnotenia – kontajner obrazovky admin-ui.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Stránka Hodnotenia; obsah a akcie obsluhuje admin-ui/lists.js nad REST jadra (prenájmy sú obrazovka CRUD jadra).
 */
class Extras {

	/**
	 * Vypíše kontajner hodnotení (GET /admin/ratings).
	 *
	 * @return void
	 */
	public static function render_ratings(): void {
		echo '<div class="wrap rzv-admin" id="rzv-ratings"></div>';
	}
}
