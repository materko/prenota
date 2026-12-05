<?php
/**
 * Prístup pracovníka do vlastného kalendára.
 *
 * - Správca (oprávnenie rzv_manage) vidí a mení všetko.
 * - Používateľ s rolou „Pracovník (rezervácie)“ (oprávnenie rzv_worker), ktorý je pri pracovníkovi
 *   nastavený ako „WP používateľ“, vidí len svoj kalendár.
 * - Pracovník smie meniť len svoje rezervácie a svoje blokované časy. Platby, nastavenia a ostatné
 *   stránky administrácie ostávajú len správcovi.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

use Prenota\Core\Storage\Repository\WorkerRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Zistí, či aktuálny používateľ je správca alebo pracovník, a stráži hranice pracovníka.
 */
class Access {

	/**
	 * Vyrovnávacia pamäť pre jednu požiadavku: ID používateľa => ID pracovníka.
	 *
	 * @var array<int,int>
	 */
	private static array $cache = array();

	/**
	 * Či aktuálny používateľ spravuje celé rezervácie.
	 */
	public static function manager(): bool {
		return current_user_can( 'rzv_manage' );
	}

	/**
	 * ID pracovníka aktuálneho používateľa.
	 *
	 * @return int 0 = správca (bez obmedzenia), kladné číslo = pracovník, -1 = bez prístupu.
	 */
	public static function worker_id(): int {
		if ( self::manager() ) {
			return 0;
		}
		$uid = get_current_user_id();
		if ( ! $uid || ! current_user_can( 'rzv_worker' ) ) {
			return -1;
		}
		if ( ! isset( self::$cache[ $uid ] ) ) {
			$id                  = self::repo()->activeIdByUserId( $uid );
			self::$cache[ $uid ] = $id > 0 ? $id : -1;
		}
		return self::$cache[ $uid ];
	}

	/**
	 * Či aktuálny používateľ smie otvoriť kalendár (správca alebo prepojený pracovník).
	 */
	public static function calendar(): bool {
		return self::worker_id() >= 0;
	}

	/**
	 * Či je aktuálny používateľ pracovník s obmedzeným prístupom.
	 */
	public static function is_worker(): bool {
		return self::worker_id() > 0;
	}

	/**
	 * Chyba pre zakázaný prístup.
	 */
	public static function denied(): \WP_Error {
		return new \WP_Error( 'rzv_forbidden', __( 'You do not have permission for this action.', 'rezervacie' ), array( 'status' => 403 ) );
	}

	/**
	 * Vymaže vyrovnávaciu pamäť (testy, zmena prepojenia počas požiadavky).
	 */
	public static function flush(): void {
		self::$cache = array();
	}

	/**
	 * Repozitár pracovníkov.
	 */
	private static function repo(): WorkerRepository {
		return Bridge\Wp::repo( WorkerRepository::class );
	}
}
