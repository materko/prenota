<?php
/**
 * Zostavenie jadra Prenota pre WordPress.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

use Prenota\Core\Kernel;

defined( 'ABSPATH' ) || exit;

/**
 * Zostaví jadro s implementáciami portov pre WordPress pri prvom použití.
 */
final class Wp {

	/**
	 * Jadro pluginu.
	 */
	public static function kernel(): Kernel {
		if ( ! Kernel::booted() ) {
			Kernel::boot(
				new Kernel(
					new Clock(),
					new Config(),
					new Translator(),
					new Mail(),
					new Http(),
					new Events(),
					new Urls(),
					new Actors(),
					new Cache(),
					new Db(),
					new Lock(),
					wp_salt( 'auth' )
				)
			);
		}
		return Kernel::instance();
	}
}
