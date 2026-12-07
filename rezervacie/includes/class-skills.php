<?php
/**
 * Čo ktorý pracovník robí – pravidlá (všetko / len vybrané / všetko okrem) nad kategóriami a službami.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Pravidlá sa prepočítavajú do tabuľky service_worker, z ktorej číta zvyšok systému.
 *
 * Režimy pracovníka (workers.skill_mode):
 *  - manual: služby sa zaškrtávajú ručne (pôvodné správanie),
 *  - all:    robí všetky služby, aj tie, ktoré pribudnú,
 *  - allow:  robí len vybrané kategórie a služby (whitelist),
 *  - deny:   robí všetko okrem vybraných kategórií a služieb (blacklist).
 */
class Skills {

	/**
	 * Popisy hodnôt (MODES) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function modes(): array {
		return self::core()->modes();
	}

	/**
	 * Pravidlá pracovníka.
	 *
	 * @param int $worker_id ID pracovníka.
	 * @return array{cat:int[],svc:int[]} ID kategórií a služieb.
	 */
	public static function rules( int $worker_id ): array {
		return self::core()->rules( $worker_id );
	}

	/**
	 * Uloží pravidlá pracovníka.
	 *
	 * @param int   $worker_id ID pracovníka.
	 * @param int[] $cats      ID kategórií.
	 * @param int[] $svcs      ID služieb.
	 */
	public static function set_rules( int $worker_id, array $cats, array $svcs ): void {
		self::core()->setRules( $worker_id, $cats, $svcs );
	}

	/**
	 * Prepočíta väzby služba–pracovník pre pracovníkov s pravidlami (nie ručný režim).
	 *
	 * Volá sa po uložení pracovníka, služby, kategórie, stromu aj po synchronizácii s cenníkom.
	 */
	public static function rebuild(): void {
		self::core()->rebuild();
	}

	/**
	 * Krátky popis toho, čo pracovník robí (do zoznamu pracovníkov).
	 *
	 * @param array<string,mixed> $w Riadok pracovníka.
	 * @return string Popis (neescapovaný text).
	 */
	public static function describe( array $w ): string {
		return self::core()->describe( $w );
	}

	/**
	 * Doména pravidiel pracovníkov v jadre.
	 */
	private static function core(): \Prenota\Core\Domain\Skills {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Domain\Skills::class );
	}
}
