<?php
/**
 * Strom kategórií a služieb pre editor „Služby a kategórie“ (všetko na jednej obrazovke).
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Načítanie a hromadné uloženie stromu: kategória → (služby) + podkategórie → služby.
 */
class Tree {

	/**
	 * Verejný tvar služby pre editor.
	 *
	 * @param array<string,mixed> $s      Riadok služby.
	 * @param array<int,mixed>    $issues Nálezy kontroly podľa ID služby.
	 * @param array<int,int[]>    $sw     Mapa služba => pracovníci.
	 * @return array<string,mixed> Služba pre editor.
	 */
	private static function service_out( array $s, array $issues, array $sw ): array {
		return array(
			'id'         => (int) $s['id'],
			'name'       => $s['name'],
			'duration'   => (int) $s['duration'],
			'buffer'     => (int) $s['buffer_after'],
			'price'      => (float) $s['price'],
			'price_from' => (int) $s['price_from'],
			'price_text' => (string) $s['price_text'],
			'active'     => (int) $s['active'],
			'visible'    => (int) $s['visible'],
			'kind'       => $s['kind'],
			'cennik_id'  => (int) $s['cennik_id'],
			'workers'    => count( $sw[ (int) $s['id'] ] ?? array() ),
			'issues'     => $issues[ (int) $s['id'] ] ?? array(),
		);
	}

	/**
	 * Celý strom.
	 *
	 * @return array<string,mixed> Kľúče rev, categories, uncategorized, cennik.
	 */
	public static function get(): array {
		Health::issues( true );
		$issues = Health::by_service();
		$sw     = Db::pivot_map( 'service_worker', 'service_id', 'worker_id' );
		$by_cat = array();
		foreach ( Db::all( 'services', '1=1', 'priority DESC, name ASC, id ASC' ) as $s ) {
			$by_cat[ (int) $s['category_id'] ][] = self::service_out( $s, $issues, $sw );
		}
		$cats = Db::all( 'categories', '1=1', 'priority DESC, name ASC, id ASC' );
		$ids  = array_map( 'intval', array_column( $cats, 'id' ) );
		$node = fn( $c ) => array(
			'id'         => (int) $c['id'],
			'name'       => $c['name'],
			'visible'    => (int) $c['visible'],
			'cennik_ref' => (string) $c['cennik_ref'],
			'services'   => $by_cat[ (int) $c['id'] ] ?? array(),
		);
		$top  = array();
		foreach ( $cats as $c ) {
			if ( ! $c['parent_id'] || ! in_array( (int) $c['parent_id'], $ids, true ) ) {
				$n             = $node( $c );
				$n['children'] = array();
				foreach ( $cats as $k ) {
					if ( (int) $k['parent_id'] === (int) $c['id'] ) {
						$n['children'][] = $node( $k );
					}
				}
				$top[] = $n;
			}
		}
		$orphans = array();
		foreach ( $by_cat as $cid => $list ) {
			if ( ! $cid || ! in_array( $cid, $ids, true ) ) {
				$orphans = array_merge( $orphans, $list );
			}
		}
		return array(
			'rev'           => (int) get_option( 'rzv_tree_rev', 1 ),
			'categories'    => $top,
			'uncategorized' => $orphans,
			'cennik'        => array(
				'enabled'  => Cennik::enabled(),
				'two_way'  => Cennik::two_way(),
				'url'      => Cennik::available() ? admin_url( 'admin.php?page=bs-cennik' ) : '',
				'settings' => admin_url( 'admin.php?page=rzv-cennik' ),
			),
			'counts'        => Health::counts(),
			'currency'      => Settings::get( 'currency' ),
		);
	}

	/**
	 * Uloží celý strom naraz. Záznamy s id > 0 sa aktualizujú, ostatné sa vytvoria; čo v strome chýba, sa odstráni
	 * (služba s rezerváciami alebo z cenníka sa len deaktivuje).
	 *
	 * @param array<string,mixed> $tree Strom z editora.
	 * @return array<string,mixed>|\WP_Error Nový strom (+ kľúč notes) alebo chyba.
	 */
	public static function save( array $tree ) {
		global $wpdb;
		if ( ! isset( $tree['categories'] ) || ! is_array( $tree['categories'] ) ) {
			return new \WP_Error( 'rzv_input', __( 'Invalid data.', 'rezervacie' ) );
		}
		if ( (int) ( $tree['rev'] ?? 0 ) !== (int) get_option( 'rzv_tree_rev', 1 ) ) {
			return new \WP_Error( 'rzv_conflict', __( 'Services were changed in the meantime by someone else (or another window, or a price list sync). Reload the page - your changes were not saved.', 'rezervacie' ) );
		}
		$tc      = Db::t( 'categories' );
		$ts      = Db::t( 'services' );
		$exist_c = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i', $tc ) ) );
		$old     = array();
		foreach ( Db::all( 'services', '1=1', 'id ASC' ) as $s ) {
			$old[ (int) $s['id'] ] = $s;
		}
		$seen_c  = array();
		$seen_s  = array();
		$changed = array();
		$two_way = Cennik::two_way();
		$notes   = array();

		$save_services = function ( $rows, int $cat_id ) use ( $wpdb, $ts, $old, &$seen_s, &$changed, $two_way ) {
			foreach ( array_values( (array) $rows ) as $pos => $it ) {
				$id   = (int) ( $it['id'] ?? 0 );
				$name = mb_substr( sanitize_text_field( (string) ( $it['name'] ?? '' ) ), 0, 190 );
				if ( '' === $name && ! $id ) {
					continue; // Prázdny nový riadok.
				}
				$data = array(
					'category_id' => $cat_id ?: null,
					'priority'    => 1000 - $pos,
					'active'      => empty( $it['active'] ) ? 0 : 1,
				);
				if ( isset( $it['buffer'] ) ) {
					$data['buffer_after'] = max( 0, min( 720, (int) $it['buffer'] ) ); // Rezerva po službe – len v rezerváciách, do cenníka nejde.
				}
				$core = array(
					'name'     => '' !== $name ? $name : __( 'Service', 'rezervacie' ),
					'duration' => max( 0, min( 1440, (int) ( $it['duration'] ?? 0 ) ) ),
					'price'    => round( max( 0, (float) str_replace( ',', '.', (string) ( $it['price'] ?? 0 ) ) ), 2 ),
				);
				if ( $id && isset( $old[ $id ] ) && ! in_array( $id, $seen_s, true ) ) {
					// Prepojené s cenníkom: názov, cenu a trvanie možno meniť len pri obojsmernej synchronizácii.
					if ( ! $old[ $id ]['cennik_id'] || $two_way ) {
						$data += $core;
						if ( $old[ $id ]['cennik_id'] && ( $old[ $id ]['name'] !== $core['name'] || (int) $old[ $id ]['duration'] !== $core['duration'] || abs( (float) $old[ $id ]['price'] - $core['price'] ) > 0.004 ) ) {
							$changed[] = array( 'services', $id );
						}
					}
					$wpdb->update( $ts, $data, array( 'id' => $id ) );
				} else {
					$wpdb->insert(
						$ts,
						$data + $core + array(
							'kind'         => 'service',
							'capacity'     => 1,
							'auto_confirm' => 1,
							'visible'      => 1,
						)
					);
					$id = (int) $wpdb->insert_id;
				}
				$seen_s[] = $id;
			}
		};

		$save_cat = function ( array $c, int $parent_id, int $pos ) use ( $wpdb, $tc, $exist_c, &$seen_c ): int {
			$name = mb_substr( sanitize_text_field( (string) ( $c['name'] ?? '' ) ), 0, 190 );
			$data = array(
				'name'      => '' !== $name ? $name : ( $parent_id ? __( 'New subcategory', 'rezervacie' ) : __( 'New category', 'rezervacie' ) ),
				'parent_id' => $parent_id ?: null,
				'priority'  => 1000 - $pos,
				'visible'   => isset( $c['visible'] ) && ! $c['visible'] ? 0 : 1,
			);
			$id   = (int) ( $c['id'] ?? 0 );
			if ( $id && in_array( $id, $exist_c, true ) && ! in_array( $id, $seen_c, true ) ) {
				$wpdb->update( $tc, $data, array( 'id' => $id ) );
			} else {
				$wpdb->insert( $tc, $data );
				$id = (int) $wpdb->insert_id;
			}
			$seen_c[] = $id;
			return $id;
		};

		foreach ( array_values( $tree['categories'] ) as $kpos => $c ) {
			$cid = $save_cat( (array) $c, 0, $kpos );
			$save_services( $c['services'] ?? array(), $cid );
			foreach ( array_values( (array) ( $c['children'] ?? array() ) ) as $ppos => $k ) {
				$kid = $save_cat( (array) $k, $cid, $ppos );
				$save_services( $k['services'] ?? array(), $kid );
			}
		}
		$save_services( $tree['uncategorized'] ?? array(), 0 );

		// Odstránené služby: bez rezervácií zmazať (riadok cenníka sa prestane preberať), inak deaktivovať.
		$skip = array();
		foreach ( array_diff( array_keys( $old ), $seen_s ) as $sid ) {
			$has = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE service_id = %d', Db::t( 'bookings' ), $sid ) );
			if ( ! $has && $old[ $sid ]['cennik_id'] && Cennik::enabled() ) {
				$skip[] = (int) $old[ $sid ]['cennik_id'];
				/* translators: %s: service name. */
				$notes[] = sprintf( __( '"%s" is no longer synced from the price list (it stays in the price list). You can restore it in Price List Link.', 'rezervacie' ), $old[ $sid ]['name'] );
			}
			if ( $has || ( $old[ $sid ]['cennik_id'] && ! Cennik::enabled() ) ) {
				$wpdb->update(
					$ts,
					array(
						'active'      => 0,
						'category_id' => in_array( (int) $old[ $sid ]['category_id'], $seen_c, true ) ? (int) $old[ $sid ]['category_id'] : null,
					),
					array( 'id' => $sid )
				);
				/* translators: %1$s: service name, %2$s: reason it was deactivated instead of deleted. */
				$notes[] = sprintf( __( '"%1$s" was not deleted, only deactivated (%2$s).', 'rezervacie' ), $old[ $sid ]['name'], $has ? __( 'has bookings', 'rezervacie' ) : __( 'is from the price list', 'rezervacie' ) );
			} else {
				$wpdb->delete( $ts, array( 'id' => $sid ) );
				foreach ( array( 'service_worker', 'service_addon', 'service_resource', 'service_field' ) as $pt ) {
					$wpdb->delete( Db::t( $pt ), array( 'service_id' => $sid ) );
				}
			}
		}
		foreach ( array_diff( $exist_c, $seen_c ) as $cid ) {
			$wpdb->delete( $tc, array( 'id' => $cid ) );
		}

		if ( $skip ) {
			Cennik::set_skip( array_merge( Cennik::config()['skip'], $skip ) );
		}
		$pushed = Cennik::push_many( $changed );
		if ( $pushed ) {
			/* translators: %d: number of rows. */
			$notes[] = sprintf( __( 'Changes to %d rows were written to the price list.', 'rezervacie' ), $pushed );
		}
		Skills::rebuild();
		self::bump();
		return self::get() + array( 'notes' => $notes );
	}

	/**
	 * Zvýši revíziu stromu (po každej zmene služieb mimo editora, aby editor odmietol zastarané uloženie).
	 */
	public static function bump(): void {
		update_option( 'rzv_tree_rev', (int) get_option( 'rzv_tree_rev', 1 ) + 1, false );
	}
}
