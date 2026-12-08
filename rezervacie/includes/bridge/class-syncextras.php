<?php
/**
 * Doplnky synchronizácie kalendárov pre WordPress: návratová adresa prihlásenia Google.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

use Rezervacie\Sync\Google;

defined( 'ABSPATH' ) || exit;

/**
 * Dodá jadru koncový bod admin-post rezervacie_google_oauth.
 */
class SyncExtras extends \Prenota\Core\Admin\Sync\SyncExtras {

	/**
	 * Adresa, na ktorú Google vráti správcu po udelení súhlasu.
	 */
	public function redirectUri(): string {
		return Google::redirect_uri();
	}
}
