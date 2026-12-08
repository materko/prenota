<?php
/**
 * Doplnky obrazoviek zľavových kódov a poukážok pre WordPress: adresa predajnej stránky poukážok.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

use Rezervacie\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Dodá jadru trvalý odkaz stránky z nastavenia voucher_page.
 */
class CommerceExtras extends \Prenota\Core\Admin\Commerce\CommerceExtras {

	/**
	 * Trvalý odkaz predajnej stránky poukážok, alebo prázdny reťazec, ak nie je nastavená.
	 */
	public function voucherPageUrl(): string {
		$id = (int) Settings::get( 'voucher_page' );
		return $id ? (string) get_permalink( $id ) : '';
	}
}
