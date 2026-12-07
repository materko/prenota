<?php
/**
 * Jednorazové úlohy jadra cez WP-Cron.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

defined( 'ABSPATH' ) || exit;

/**
 * Naplánuje udalosť cez wp_schedule_single_event, ak ešte nie je naplánovaná.
 */
final class Scheduler implements \Prenota\Core\Port\Scheduler {

	/**
	 * Naplánuje udalosť.
	 *
	 * @param string $event Meno udalosti (akcie WordPressu).
	 * @param int    $at    Čas (timestamp), 0 = hneď.
	 */
	public function once( string $event, int $at = 0 ): void {
		if ( ! wp_next_scheduled( $event ) ) {
			wp_schedule_single_event( $at > 0 ? $at : time(), $event );
		}
	}
}
