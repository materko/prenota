<?php
/**
 * Doplnkové služby – ktoré doplnky patria ku ktorej službe alebo prenájmu.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Doplnok sa ponúka pri službe, ak je k nej priradený, alebo ak má rozsah „všetky služby / prenájmy / všetko“.
 */
class Addons {

	/**
	 * Popisy hodnôt (APPLIES) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function applies(): array {
		return array(
			'selected' => __( 'Only for selected services and rentals', 'rezervacie' ),
			'service'  => __( 'For all services', 'rezervacie' ),
			'rental'   => __( 'For all rentals', 'rezervacie' ),
			'all'      => __( 'For everything (services and rentals)', 'rezervacie' ),
		);
	}

	/**
	 * Mapa služba => ID doplnkov (priradené + podľa rozsahu). Len aktívne doplnky.
	 *
	 * @return array<int,int[]> Mapa ID služby => zoznam ID doplnkov.
	 */
	public static function map(): array {
		$map    = Db::pivot_map( 'service_addon', 'service_id', 'addon_id' );
		$global = array(
			'service' => array(),
			'rental'  => array(),
		);
		$active = array();
		foreach ( Db::all( 'addons', 'active = 1' ) as $a ) {
			$active[ (int) $a['id'] ] = true;
			foreach ( array( 'service', 'rental' ) as $kind ) {
				if ( 'all' === $a['applies'] || $kind === $a['applies'] ) {
					$global[ $kind ][] = (int) $a['id'];
				}
			}
		}
		$out = array();
		foreach ( Db::all( 'services', '1=1', 'id ASC' ) as $s ) {
			$kind = 'rental' === $s['kind'] ? 'rental' : 'service';
			$ids  = array_merge( $map[ (int) $s['id'] ] ?? array(), $global[ $kind ] );
			$ids  = array_values( array_unique( array_filter( $ids, fn( $i ) => isset( $active[ $i ] ) ) ) );
			if ( $ids ) {
				$out[ (int) $s['id'] ] = $ids;
			}
		}
		return $out;
	}

	/**
	 * ID doplnkov povolených pri jednej službe.
	 *
	 * @param int $service_id ID služby.
	 * @return int[] Zoznam ID doplnkov.
	 */
	public static function for_service( int $service_id ): array {
		$svc = Db::row( 'services', $service_id );
		if ( ! $svc ) {
			return array();
		}
		$kind = 'rental' === $svc['kind'] ? 'rental' : 'service';
		$ids  = Db::pivot( 'service_addon', 'service_id', $service_id, 'addon_id' );
		foreach ( Db::all( 'addons', 'active = 1' ) as $a ) {
			if ( 'all' === $a['applies'] || $kind === $a['applies'] ) {
				$ids[] = (int) $a['id'];
			}
		}
		return array_values( array_unique( $ids ) );
	}
}
