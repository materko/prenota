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
 * Používateľ podľa oprávnení rzv_manage a rzv_worker (trieda Access).
 */
final class Actors implements \Prenota\Core\Port\ActorProvider {

	/**
	 * Aktuálny používateľ.
	 */
	public function current(): Actor {
		$id = Access::worker_id();
		if ( 0 === $id ) {
			return Actor::manager();
		}
		return $id > 0 ? Actor::worker( $id ) : Actor::guest();
	}
}
