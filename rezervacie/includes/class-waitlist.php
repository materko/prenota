<?php
/**
 * Čakacia listina (náhradníci) – fasáda nad Prenota\Core\Domain\Waitlist.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Čakacia listina (náhradníci) – zákazník sa prihlási na deň, pri uvoľnení termínu dostane e-mail.
 */
class Waitlist {

	/**
	 * Pridá zákazníka na čakaciu listinu a upozorní administrátora.
	 *
	 * @param array<string,mixed> $d Údaje: service_id, date, time_from, time_to, worker_id a údaje zákazníka.
	 * @return int|\WP_Error ID záznamu alebo chyba.
	 */
	public static function add( array $d ) {
		return Bridge\Errors::call( fn() => self::core()->add( $d ) );
	}

	/**
	 * Volá sa po zrušení / presune rezervácie: upozorní čakateľov, ak sa im uvoľnil vyhovujúci čas.
	 *
	 * @param array<string,mixed> $old_booking Pôvodná rezervácia, ktorej termín sa uvoľnil.
	 * @return void
	 */
	public static function on_slot_freed( array $old_booking ): void {
		self::core()->onSlotFreed( $old_booking );
	}

	/**
	 * Označí čakajúce záznamy s minulým dátumom ako vypršané.
	 *
	 * @return void
	 */
	public static function cleanup(): void {
		self::core()->cleanup();
	}

	/**
	 * Doména čakacej listiny v jadre.
	 */
	private static function core(): \Prenota\Core\Domain\Waitlist {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Domain\Waitlist::class );
	}
}
