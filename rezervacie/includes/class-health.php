<?php
/**
 * Kontrola úplnosti – čo v nastavení služieb chýba a čo treba doplniť.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Prejde služby, prenájmy, doplnky, otázky, pracovníkov a prepojenie s cenníkom a vráti zoznam nedostatkov.
 *
 * Úrovne: error = nedá sa rezervovať, warn = treba skontrolovať, info = odporúčanie.
 */
class Health {

	/**
	 * Popisy hodnôt (LEVELS) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function levels(): array {
		return array(
			'error' => __( 'Booking is not possible', 'rezervacie' ),
			'warn'  => __( 'Needs completing / checking', 'rezervacie' ),
			'info'  => __( 'Recommendation', 'rezervacie' ),
		);
	}

	/**
	 * Medzipamäť nálezov počas jednej požiadavky.
	 *
	 * @var array<int,array<string,mixed>>|null
	 */
	private static ?array $cache = null;

	/**
	 * Zoznam nálezov.
	 *
	 * Nález: level, code, type (service|addon|worker|field|category|cennik|settings), id, title, msg, url, quick (duration|price|''), value.
	 *
	 * @param bool $fresh Ignorovať medzipamäť.
	 * @return array<int,array<string,mixed>> Nálezy zoradené podľa závažnosti.
	 */
	public static function issues( bool $fresh = false ): array {
		if ( null !== self::$cache && ! $fresh ) {
			return self::$cache;
		}
		$out  = array();
		$add  = function ( string $level, string $code, string $type, int $id, string $title, string $msg, string $url = '', string $quick = '', $value = '' ) use ( &$out ) {
			$out[] = array(
				'level' => $level,
				'code'  => $code,
				'type'  => $type,
				'id'    => $id,
				'title' => $title,
				'msg'   => $msg,
				'url'   => $url,
				'quick' => $quick,
				'value' => $value,
			);
		};
		$edit = fn( string $page, int $id ) => admin_url( 'admin.php?page=' . $page . '&edit=' . $id );

		$services = Db::all( 'services', '1=1', 'priority DESC, name ASC' );
		$sw       = Db::pivot_map( 'service_worker', 'service_id', 'worker_id' );
		$sr       = Db::pivot_map( 'service_resource', 'service_id', 'resource_id' );
		$active_w = array_map( 'intval', array_column( Db::all( 'workers', 'active = 1' ), 'id' ) );
		$cats     = array();
		foreach ( Db::all( 'categories' ) as $c ) {
			$cats[ (int) $c['id'] ] = $c;
		}
		$linked    = Cennik::enabled();
		$items     = $linked ? Cennik::items() : array();
		$bookable  = array();
		$seen_item = array();

		foreach ( $services as $s ) {
			$id     = (int) $s['id'];
			$rental = 'rental' === $s['kind'];
			$page   = $rental ? 'rzv-rentals' : 'rzv-services';
			if ( $s['cennik_id'] ) {
				$seen_item[ (int) $s['cennik_id'] ] = true;
			}
			if ( ! $s['active'] ) {
				continue;
			}
			$ok = true;
			if ( (int) $s['duration'] <= 0 ) {
				$ok = false;
				$add( 'error', 'no_duration', 'service', $id, $s['name'], __( 'Duration is missing', 'rezervacie' ) . ( $s['cennik_id'] ? __( ' – it is not filled in the price list. Fill it in here', 'rezervacie' ) . ( Cennik::two_way() ? __( ' (it will also be written to the price list)', 'rezervacie' ) : '' ) . __( ' or in the price list.', 'rezervacie' ) : '.' ), $edit( $page, $id ), 'duration', '' );
			}
			if ( $rental && empty( $sr[ $id ] ) ) {
				$ok = false;
				$add( 'error', 'no_resource', 'service', $id, $s['name'], __( 'The rental has no item / room assigned.', 'rezervacie' ), $edit( $page, $id ) );
			}
			if ( ! $rental && ! array_intersect( $sw[ $id ] ?? array(), $active_w ) ) {
				$ok = false;
				// Bez jediného pracovníka stačí jedno spoločné upozornenie (nižšie), nie riadok pri každej službe.
				$active_w && $add( 'error', 'no_worker', 'service', $id, $s['name'], __( 'No active staff member performs this service. Assign it under the staff member (What they do).', 'rezervacie' ), admin_url( 'admin.php?page=rzv-workers' ) );
			}
			[$parsed] = Cennik::parse_price( (string) $s['price_text'] );
			if ( $s['cennik_id'] && null === $parsed && (float) $s['price'] <= 0 && '' !== trim( (string) $s['price_text'] ) ) {
				// translators: %s: price text from the price list.
				$add( 'warn', 'no_price', 'service', $id, $s['name'], sprintf( __( 'The price in the price list is not a number ("%s"). Fill in the amount the booking should use.', 'rezervacie' ), $s['price_text'] ), $edit( $page, $id ), 'price', '' );
			} elseif ( (float) $s['price'] <= 0 && ! $s['cennik_id'] ) {
				$add( 'info', 'zero_price', 'service', $id, $s['name'], __( 'The price is 0 – if the service is free, that is fine.', 'rezervacie' ), $edit( $page, $id ), 'price', '' );
			}
			if ( $s['price_from'] ) {
				// translators: %s: starting price.
				$add( 'info', 'price_from', 'service', $id, $s['name'], sprintf( __( 'The price is "from %s" – the booking uses this base amount.', 'rezervacie' ), Settings::money( $s['price'] ) ), $edit( $page, $id ) );
			}
			if ( ! $s['category_id'] || ! isset( $cats[ (int) $s['category_id'] ] ) ) {
				$add( 'info', 'no_category', 'service', $id, $s['name'], __( 'Has no category – it will show in the "Other" group on the form.', 'rezervacie' ), admin_url( 'admin.php?page=rzv-catalog' ) );
			}
			if ( $linked && $s['cennik_id'] && ! isset( $items[ (int) $s['cennik_id'] ] ) ) {
				$add( 'warn', 'orphan', 'service', $id, $s['name'], __( 'The row is no longer in the price list (deleted). The service will be removed at the next sync; disconnect it if you want to keep it as a custom service.', 'rezervacie' ), $edit( $page, $id ) );
			} elseif ( $linked && $s['cennik_id'] && 'skip' === $items[ (int) $s['cennik_id'] ]['mode'] ) {
				// translators: %s: price list group name.
				$add( 'info', 'skipped', 'service', $id, $s['name'], sprintf( __( 'The price list group "%s" is set to "Do not import" – the service is no longer updated from the price list.', 'rezervacie' ), $items[ (int) $s['cennik_id'] ]['group'] ), admin_url( 'admin.php?page=rzv-cennik' ) );
			}
			if ( $ok && $s['visible'] ) {
				$bookable[ (int) $s['category_id'] ] = true;
			}
		}

		// Cenník: nové riadky, ktoré ešte nie sú prebraté, a vlastné služby v prepojených kategóriách.
		if ( $linked ) {
			foreach ( Db::all( 'addons', 'cennik_id IS NOT NULL', 'id ASC' ) as $a ) {
				$seen_item[ (int) $a['cennik_id'] ] = true;
				if ( ! isset( $items[ (int) $a['cennik_id'] ] ) && $a['active'] ) {
					$add( 'warn', 'orphan', 'addon', (int) $a['id'], $a['name'], __( 'The row is no longer in the price list. Deactivate or edit the add-on.', 'rezervacie' ), $edit( 'rzv-addons', (int) $a['id'] ) );
				}
			}
			$missing = array();
			foreach ( $items as $it ) {
				if ( 'skip' !== $it['mode'] && empty( $seen_item[ (int) $it['id'] ] ) ) {
					$missing[] = Cennik::item_name( $it );
				}
			}
			if ( $missing ) {
				// translators: 1: number of rows, 2: list of names, 3: ellipsis if the list is truncated.
				$add( 'warn', 'not_imported', 'cennik', 0, __( 'Price list', 'rezervacie' ), sprintf( __( 'The price list has %1$d rows not yet in bookings: %2$s%3$s. Run the sync.', 'rezervacie' ), count( $missing ), implode( ', ', array_slice( $missing, 0, 5 ) ), count( $missing ) > 5 ? '…' : '' ), admin_url( 'admin.php?page=rzv-cennik' ) );
			}
			if ( ! Cennik::writable() ) {
				$add( 'warn', 'cennik_old', 'cennik', 0, __( 'Price list', 'rezervacie' ), __( 'The Listino (BS Cenník) plugin is an older version (no duration or write-back). Update it to 2.3 or newer.', 'rezervacie' ), admin_url( 'plugins.php' ) );
			}
			if ( Cennik::two_way() && function_exists( 'bs_cennik_add_item' ) ) {
				foreach ( $services as $s ) {
					$c = $cats[ (int) $s['category_id'] ] ?? null;
					if ( $s['active'] && ! $s['cennik_id'] && $c && $c['cennik_ref'] && 'service' === $s['kind'] ) {
						$add( 'info', 'not_in_cennik', 'service', (int) $s['id'], $s['name'], __( 'Custom service in a category linked to the price list – it is not in the price list on the site.', 'rezervacie' ), wp_nonce_url( admin_url( 'admin-post.php?action=rzv_cennik_add&id=' . (int) $s['id'] ), 'rzv_cennik_add' ) );
					}
				}
			}
		} elseif ( Cennik::available() ) {
			$add( 'info', 'cennik_off', 'cennik', 0, __( 'Price list', 'rezervacie' ), __( 'The Listino plugin is active on the site – categories, services, prices and duration can be imported from it.', 'rezervacie' ), admin_url( 'admin.php?page=rzv-cennik' ) );
		}

		foreach ( Db::all( 'addons', 'active = 1' ) as $a ) {
			if ( 'selected' === $a['applies'] && ! Db::pivot( 'service_addon', 'addon_id', (int) $a['id'], 'service_id' ) ) {
				$add( 'warn', 'addon_unused', 'addon', (int) $a['id'], $a['name'], __( 'The add-on is not assigned to any service – the customer will not see it.', 'rezervacie' ), $edit( 'rzv-addons', (int) $a['id'] ) );
			}
			[$parsed] = Cennik::parse_price( (string) $a['price_text'] );
			if ( $a['cennik_id'] && null === $parsed && (float) $a['price'] <= 0 && '' !== trim( (string) $a['price_text'] ) ) {
				// translators: %s: price text from the price list.
				$add( 'warn', 'no_price', 'addon', (int) $a['id'], $a['name'], sprintf( __( 'The price in the price list is not a number ("%s"). Fill in the amount.', 'rezervacie' ), $a['price_text'] ), $edit( 'rzv-addons', (int) $a['id'] ), 'price', '' );
			}
		}

		foreach ( Db::all( 'fields', 'active = 1' ) as $f ) {
			$opts = array_values( array_filter( array_map( 'trim', preg_split( '/\r?\n/', (string) $f['options'] ) ) ) );
			if ( in_array( $f['type'], array( 'select', 'radio', 'checkbox' ), true ) && count( $opts ) < 2 ) {
				$add( 'error', 'field_options', 'field', (int) $f['id'], $f['label'], __( 'A choice question needs at least two options.', 'rezervacie' ), $edit( 'rzv-fields', (int) $f['id'] ) );
			}
			$valid = 'yesno' === $f['type'] ? array( 'Áno', 'Nie' ) : $opts;
			if ( '' !== (string) $f['expect'] && in_array( $f['type'], array( 'select', 'radio', 'yesno' ), true ) && ! in_array( $f['expect'], $valid, true ) ) {
				// translators: %s: required answer value.
				$add( 'error', 'field_expect', 'field', (int) $f['id'], $f['label'], sprintf( __( 'The required answer ("%s") is not among the options – nobody could pass this question.', 'rezervacie' ), $f['expect'] ), $edit( 'rzv-fields', (int) $f['id'] ) );
			}
			if ( 'selected' === $f['applies'] && ! Db::pivot( 'service_field', 'field_id', (int) $f['id'], 'service_id' ) ) {
				$add( 'warn', 'field_unused', 'field', (int) $f['id'], $f['label'], __( 'The question is not assigned to any service.', 'rezervacie' ), $edit( 'rzv-fields', (int) $f['id'] ) );
			}
		}

		$ws = Db::pivot_map( 'service_worker', 'worker_id', 'service_id' );
		foreach ( Db::all( 'workers', 'active = 1' ) as $w ) {
			if ( empty( $ws[ (int) $w['id'] ] ) ) {
				$add( 'warn', 'worker_idle', 'worker', (int) $w['id'], $w['name'], __( 'The staff member does not perform any service – set what they do.', 'rezervacie' ), $edit( 'rzv-workers', (int) $w['id'] ) );
			}
		}
		if ( ! $active_w && array_filter( $services, fn( $s ) => 'service' === $s['kind'] && $s['active'] ) ) {
			$add( 'error', 'no_workers', 'worker', 0, __( 'Staff', 'rezervacie' ), __( 'No active staff member is set.', 'rezervacie' ), admin_url( 'admin.php?page=rzv-workers&new=1' ) );
		}

		foreach ( $cats as $c ) {
			$kids = array_filter( $cats, fn( $k ) => (int) $k['parent_id'] === (int) $c['id'] && ! empty( $bookable[ (int) $k['id'] ] ) );
			if ( $c['visible'] && empty( $bookable[ (int) $c['id'] ] ) && ! $kids ) {
				$add( 'info', 'cat_empty', 'category', (int) $c['id'], $c['name'], __( 'The category has no bookable service – it will not show on the form.', 'rezervacie' ), admin_url( 'admin.php?page=rzv-catalog' ) );
			}
		}

		$page = (int) Settings::get( 'booking_page' );
		if ( ! $page || 'publish' !== get_post_status( $page ) ) {
			$add( 'warn', 'no_page', 'settings', 0, __( 'Booking page', 'rezervacie' ), __( 'The page with the [rezervacie] form is not published – links from e-mails will not work.', 'rezervacie' ), $page ? (string) get_edit_post_link( $page, 'raw' ) : admin_url( 'admin.php?page=rzv-settings' ) );
		}

		$rank = array_flip( array_keys( self::levels() ) );
		usort( $out, fn( $a, $b ) => $rank[ $a['level'] ] <=> $rank[ $b['level'] ] ?: strcmp( $a['type'], $b['type'] ) ?: strcasecmp( $a['title'], $b['title'] ) );
		self::$cache = $out;
		return $out;
	}

	/**
	 * Počty nálezov podľa úrovne.
	 *
	 * @return array{error:int,warn:int,info:int} Počty.
	 */
	public static function counts(): array {
		$n = array(
			'error' => 0,
			'warn'  => 0,
			'info'  => 0,
		);
		foreach ( self::issues( true ) as $i ) {
			++$n[ $i['level'] ];
		}
		return $n;
	}

	/**
	 * Nálezy pre služby podľa ID (do editora Služby a kategórie).
	 *
	 * @return array<int,array<int,array{level:string,msg:string}>> Mapa ID služby => nálezy.
	 */
	public static function by_service(): array {
		$out = array();
		foreach ( self::issues() as $i ) {
			if ( 'service' === $i['type'] && 'info' !== $i['level'] ) {
				$out[ $i['id'] ][] = array(
					'level' => $i['level'],
					'msg'   => $i['msg'],
				);
			}
		}
		return $out;
	}
}
