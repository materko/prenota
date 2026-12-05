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
		return array(
			'all'    => __( 'Does all services (including new ones)', 'rezervacie' ),
			'allow'  => __( 'Does only selected categories and services', 'rezervacie' ),
			'deny'   => __( 'Does everything except the selected ones', 'rezervacie' ),
			'manual' => __( 'Manually – tick individual services', 'rezervacie' ),
		);
	}

	/**
	 * Pravidlá pracovníka.
	 *
	 * @param int $worker_id ID pracovníka.
	 * @return array{cat:int[],svc:int[]} ID kategórií a služieb.
	 */
	public static function rules( int $worker_id ): array {
		global $wpdb;
		$out = array(
			'cat' => array(),
			'svc' => array(),
		);
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT kind, ref_id FROM %i WHERE worker_id = %d', Db::t( 'worker_rules' ), $worker_id ), ARRAY_A ) ?: array() as $r ) {
			if ( isset( $out[ $r['kind'] ] ) ) {
				$out[ $r['kind'] ][] = (int) $r['ref_id'];
			}
		}
		return $out;
	}

	/**
	 * Uloží pravidlá pracovníka.
	 *
	 * @param int   $worker_id ID pracovníka.
	 * @param int[] $cats      ID kategórií.
	 * @param int[] $svcs      ID služieb.
	 */
	public static function set_rules( int $worker_id, array $cats, array $svcs ): void {
		global $wpdb;
		$t = Db::t( 'worker_rules' );
		$wpdb->delete( $t, array( 'worker_id' => $worker_id ) );
		foreach ( array(
			'cat' => $cats,
			'svc' => $svcs,
		) as $kind => $ids ) {
			foreach ( array_unique( array_filter( array_map( 'intval', $ids ) ) ) as $id ) {
				$wpdb->insert(
					$t,
					array(
						'worker_id' => $worker_id,
						'kind'      => $kind,
						'ref_id'    => $id,
					)
				);
			}
		}
	}

	/**
	 * Prepočíta väzby služba–pracovník pre pracovníkov s pravidlami (nie ručný režim).
	 *
	 * Volá sa po uložení pracovníka, služby, kategórie, stromu aj po synchronizácii s cenníkom.
	 */
	public static function rebuild(): void {
		$services = Db::all( 'services', "kind = 'service'", 'id ASC' );
		$parent   = array();
		foreach ( Db::all( 'categories', '1=1', 'id ASC' ) as $c ) {
			$parent[ (int) $c['id'] ] = (int) $c['parent_id'];
		}
		foreach ( Db::all( 'workers', "skill_mode <> 'manual'", 'id ASC' ) as $w ) {
			$rules = self::rules( (int) $w['id'] );
			$ids   = array();
			foreach ( $services as $s ) {
				$cat    = (int) $s['category_id'];
				$listed = in_array( (int) $s['id'], $rules['svc'], true )
					|| ( $cat && in_array( $cat, $rules['cat'], true ) )
					|| ( $cat && ! empty( $parent[ $cat ] ) && in_array( $parent[ $cat ], $rules['cat'], true ) );
				$does   = 'all' === $w['skill_mode'] || ( 'allow' === $w['skill_mode'] ? $listed : ! $listed );
				if ( $does ) {
					$ids[] = (int) $s['id'];
				}
			}
			Db::set_pivot( 'service_worker', 'worker_id', (int) $w['id'], 'service_id', $ids );
		}
	}

	/**
	 * Krátky popis toho, čo pracovník robí (do zoznamu pracovníkov).
	 *
	 * @param array<string,mixed> $w Riadok pracovníka.
	 * @return string Popis (neescapovaný text).
	 */
	public static function describe( array $w ): string {
		$n = count( Db::pivot( 'service_worker', 'worker_id', (int) $w['id'], 'service_id' ) );
		switch ( $w['skill_mode'] ?? 'manual' ) {
			case 'all':
				/* translators: %d: number of services. */
				return sprintf( __( 'everything (%d)', 'rezervacie' ), $n );
			case 'allow':
				/* translators: %d: number of services. */
				return sprintf( __( 'only selected (%d)', 'rezervacie' ), $n );
			case 'deny':
				/* translators: %d: number of services. */
				return sprintf( __( 'everything except selected (%d)', 'rezervacie' ), $n );
			default:
				/* translators: %d: number of services. */
				return sprintf( __( 'manual (%d)', 'rezervacie' ), $n );
		}
	}
}
