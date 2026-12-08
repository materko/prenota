<?php
/**
 * Aktuálny používateľ pre jadro.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

use Prenota\Core\Auth\Actor;
use Rezervacie\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Používateľ podľa oprávnení rzv_manage a rzv_worker (trieda Access), nastavenia podľa manage_options.
 */
final class Actors implements \Prenota\Core\Port\ActorProvider {

	/**
	 * Aktuálny používateľ.
	 */
	public function current(): Actor {
		$id  = Access::worker_id();
		$uid = get_current_user_id();
		if ( 0 === $id ) {
			$actor = Actor::manager( $uid );
		} else {
			$actor = $id > 0 ? Actor::worker( $id, $uid ) : Actor::guest( $uid );
		}
		return $actor->withSettings( current_user_can( 'manage_options' ) );
	}
}
