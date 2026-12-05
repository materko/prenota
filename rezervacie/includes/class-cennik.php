<?php
/**
 * Prepojenie s pluginom BS Cenník – preberanie kategórií, služieb, cien a trvania a spätný zápis zmien.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Most medzi cenníkom (plugin BS Cenník) a rezervačným systémom.
 *
 * Každá kategória / podkategória cenníka má režim: service (služby), rental (prenájmy),
 * addon (doplnkové služby) alebo skip (nepreberať). Riadok cenníka sa so službou páruje cez cennik_id.
 * Hybrid: služby bez cennik_id sú vlastné a synchronizácia sa ich nedotkne.
 */
class Cennik {

	const OPTION = 'rzv_cennik';

	/**
	 * Popisy hodnôt (MODES) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function modes(): array {
		return array(
			'service' => __( 'Services', 'rezervacie' ),
			'addon'   => __( 'Add-on services', 'rezervacie' ),
			'rental'  => __( 'Rentals', 'rezervacie' ),
			'skip'    => __( 'Do not import', 'rezervacie' ),
		);
	}

	/**
	 * Poistka proti slučke: práve zapisujeme do cenníka alebo z neho čítame.
	 *
	 * @var bool
	 */
	private static bool $busy = false;

	/**
	 * Pripojí sa na uloženie cenníka.
	 */
	public static function init(): void {
		add_action( 'bs_cennik_saved', array( self::class, 'on_cennik_saved' ) );
	}

	/**
	 * Či je plugin BS Cenník aktívny.
	 *
	 * @return bool Áno, ak je k dispozícii jeho API.
	 */
	public static function available(): bool {
		return function_exists( 'bs_cennik_get_tree' );
	}

	/**
	 * Či cenník podporuje trvanie a spätný zápis (verzia 2.3+).
	 *
	 * @return bool Áno, ak sa dá zapisovať.
	 */
	public static function writable(): bool {
		return function_exists( 'bs_cennik_update_items' );
	}

	/**
	 * Nastavenie prepojenia.
	 *
	 * @return array{enabled:int,direction:string,auto_new:int,map:array<string,string>,skip:int[]} Nastavenie.
	 */
	public static function config(): array {
		$c = get_option( self::OPTION, array() );
		$c = array_replace(
			array(
				'enabled'   => 0,
				'direction' => 'both',
				'auto_new'  => 1,
				'map'       => array(),
				'skip'      => array(),
			),
			is_array( $c ) ? $c : array()
		);
		if ( ! is_array( $c['map'] ) ) {
			$c['map'] = array();
		}
		$c['skip'] = array_values( array_unique( array_filter( array_map( 'intval', (array) $c['skip'] ) ) ) );
		return $c;
	}

	/**
	 * Či je prepojenie zapnuté a cenník dostupný.
	 *
	 * @return bool Áno, ak sa má synchronizovať.
	 */
	public static function enabled(): bool {
		return self::available() && ! empty( self::config()['enabled'] );
	}

	/**
	 * Či sa zmeny z rezervácií zapisujú späť do cenníka.
	 *
	 * @return bool Áno pri obojsmernej synchronizácii.
	 */
	public static function two_way(): bool {
		return self::enabled() && self::writable() && 'both' === self::config()['direction'];
	}

	/**
	 * Odhad režimu podľa názvu skupiny v cenníku.
	 *
	 * @param string $name Názov kategórie / podkategórie.
	 * @return string Kľúč z MODES.
	 */
	public static function guess_mode( string $name ): string {
		$n = strtolower( remove_accents( $name ) );
		if ( preg_match( '/doplnk|priplat/', $n ) ) {
			return 'addon';
		}
		if ( preg_match( '/prenaj|prenajom/', $n ) ) {
			return 'rental';
		}
		if ( preg_match( '/poplat|poukaz|predaj|kozmetik[ay] na|produkt/', $n ) ) {
			return 'skip';
		}
		return 'service';
	}

	/**
	 * Skupiny cenníka (kategórie a podkategórie) s účinným režimom.
	 *
	 * @return array<int,array<string,mixed>> Zoznam: ref, parent, name, count, mode, explicit.
	 */
	public static function groups(): array {
		if ( ! self::available() ) {
			return array();
		}
		$map = self::config()['map'];
		$out = array();
		foreach ( bs_cennik_get_tree()['kategorie'] as $k ) {
			$kref  = 'k:' . $k['id'];
			$kmode = isset( self::modes()[ $map[ $kref ] ?? '' ] ) ? $map[ $kref ] : self::guess_mode( $k['nazov'] );
			$out[] = array(
				'ref'      => $kref,
				'parent'   => '',
				'name'     => $k['nazov'],
				'count'    => count( $k['polozky'] ),
				'mode'     => $kmode,
				'explicit' => true,
				'items'    => $k['polozky'],
			);
			foreach ( $k['podkategorie'] as $pk ) {
				$pref     = 'p:' . $pk['id'];
				$explicit = isset( self::modes()[ $map[ $pref ] ?? '' ] );
				$guess    = self::guess_mode( $pk['nazov'] );
				$out[]    = array(
					'ref'      => $pref,
					'parent'   => $kref,
					'name'     => $pk['nazov'],
					'count'    => count( $pk['polozky'] ),
					// Podkategória dedí režim kategórie; vlastný odhad sa použije len pre doplnky / nepreberať.
					'mode'     => $explicit ? $map[ $pref ] : ( 'service' !== $guess && 'service' === $kmode ? $guess : $kmode ),
					'explicit' => $explicit,
					'items'    => $pk['polozky'],
				);
			}
		}
		return $out;
	}

	/**
	 * Všetky riadky cenníka podľa ID s odkazom na skupinu.
	 *
	 * @return array<int,array<string,mixed>> Riadky: id, nazov, popis, cena, trvanie, ref, mode (vynechaný riadok má režim skip).
	 */
	public static function items(): array {
		$out  = array();
		$skip = self::config()['skip'];
		foreach ( self::groups() as $g ) {
			foreach ( $g['items'] as $it ) {
				$out[ (int) $it['id'] ] = $it + array(
					'ref'    => $g['ref'],
					'parent' => $g['parent'],
					'group'  => $g['name'],
					'mode'   => in_array( (int) $it['id'], $skip, true ) ? 'skip' : $g['mode'],
				);
			}
		}
		return $out;
	}

	/**
	 * Vyčíta číslo z textu ceny („od 50 €“, „1 200 €“, „50 – 80 €“, „dohodou“).
	 *
	 * @param string $text Text ceny z cenníka.
	 * @return array{0:float|null,1:bool} Suma (null = nedá sa určiť) a príznak „cena od“.
	 */
	public static function parse_price( string $text ): array {
		$t = trim( str_replace( "\xc2\xa0", ' ', strtolower( $text ) ) );
		if ( '' === $t ) {
			return array( null, false );
		}
		if ( preg_match( '/zdarma|zadarmo|bezplat|gratis/', $t ) ) {
			return array( 0.0, false );
		}
		$t    = preg_replace( '/(?<=\d) (?=\d{3}(\D|$))/', '', $t );
		$from = (bool) preg_match( '/^od\b|\d\s*[-–—]\s*\d|\d\s*\+/u', $t );
		if ( preg_match( '/(\d+(?:[.,]\d{1,2})?)/', (string) $t, $m ) ) {
			return array( (float) str_replace( ',', '.', $m[1] ), $from );
		}
		return array( null, false );
	}

	/**
	 * Zapíše sumu ako text ceny pre cenník.
	 *
	 * @param float $price Suma.
	 * @param bool  $from  Príznak „cena od“.
	 * @return string Text, napr. „od 50 €“.
	 */
	public static function format_price( float $price, bool $from ): string {
		$num = abs( $price - round( $price ) ) < 0.005 ? number_format( $price, 0, ',', ' ' ) : number_format( $price, 2, ',', ' ' );
		return ( $from ? 'od ' : '' ) . $num . ' ' . Settings::get( 'currency', '€' );
	}

	/**
	 * Názov služby z riadku cenníka (tučná časť + doplnok).
	 *
	 * @param array<string,mixed> $it Riadok cenníka.
	 * @return string Názov (max. 190 znakov).
	 */
	public static function item_name( array $it ): string {
		return mb_substr( trim( $it['nazov'] . ' ' . $it['popis'] ), 0, 190 );
	}

	/**
	 * Po uložení cenníka: prebrať zmeny (ak ich práve sami nezapisujeme).
	 */
	public static function on_cennik_saved(): void {
		if ( self::$busy || ! self::enabled() ) {
			return;
		}
		self::sync();
	}

	/**
	 * Preberie kategórie, služby a doplnky z cenníka.
	 *
	 * @param bool $import_new Založiť aj nové riadky, hoci je automatické preberanie vypnuté.
	 * @return array<string,int>|\WP_Error Štatistika (created, updated, addons, categories, pushed) alebo chyba.
	 */
	public static function sync( bool $import_new = false ) {
		global $wpdb;
		if ( ! self::available() ) {
			return new \WP_Error( 'rzv_cennik', __( 'The Listino plugin is not active.', 'rezervacie' ) );
		}
		if ( self::$busy ) {
			return new \WP_Error( 'rzv_cennik', __( 'A sync is already in progress.', 'rezervacie' ) );
		}
		self::$busy = true;
		$cfg        = self::config();
		$new        = $import_new || ! empty( $cfg['auto_new'] );
		$stats      = array(
			'created'    => 0,
			'updated'    => 0,
			'addons'     => 0,
			'categories' => 0,
			'pushed'     => 0,
			'removed'    => 0,
		);

		$cats = array();
		foreach ( Db::all( 'categories', 'cennik_ref IS NOT NULL', 'id ASC' ) as $c ) {
			$cats[ $c['cennik_ref'] ] = $c;
		}
		$svcs = array();
		foreach ( Db::all( 'services', 'cennik_id IS NOT NULL', 'id ASC' ) as $s ) {
			$svcs[ (int) $s['cennik_id'] ] = $s;
		}
		$adds = array();
		foreach ( Db::all( 'addons', 'cennik_id IS NOT NULL', 'id ASC' ) as $a ) {
			$adds[ (int) $a['cennik_id'] ] = $a;
		}

		// Zaistí kategóriu rezervácií pre skupinu cenníka, vráti jej ID.
		$ensure_cat = function ( string $ref, string $name, int $parent_id, int $pos ) use ( &$cats, &$stats, $wpdb ): int {
			if ( isset( $cats[ $ref ] ) ) {
				$c   = $cats[ $ref ];
				$upd = array();
				if ( $c['name'] !== $name ) {
					$upd['name'] = $name;
				}
				if ( (int) $c['parent_id'] !== $parent_id ) {
					$upd['parent_id'] = $parent_id ?: null;
				}
				if ( $upd ) {
					$wpdb->update( Db::t( 'categories' ), $upd, array( 'id' => (int) $c['id'] ) );
				}
				return (int) $c['id'];
			}
			$wpdb->insert(
				Db::t( 'categories' ),
				array(
					'name'       => mb_substr( $name, 0, 190 ),
					'parent_id'  => $parent_id ?: null,
					'priority'   => 1000 - $pos,
					'visible'    => 1,
					'cennik_ref' => $ref,
				)
			);
			++$stats['categories'];
			$cats[ $ref ] = array(
				'id'        => (int) $wpdb->insert_id,
				'name'      => $name,
				'parent_id' => $parent_id,
			);
			return (int) $wpdb->insert_id;
		};

		$push = array(); // Trvanie vyplnené v rezerváciách, ktoré v cenníku chýba.
		$pos  = 0;
		$kcat = array(); // Ref kategórie cenníka => ID kategórie rezervácií.
		$kpos = array();
		foreach ( self::groups() as $g ) {
			++$pos;
			if ( '' === $g['parent'] ) {
				$kpos[ $g['ref'] ] = array( $g['name'], $pos );
			}
			// Jednotlivo vynechané riadky sa nepreberajú.
			$g['items'] = array_filter( $g['items'], fn( $it ) => ! in_array( (int) $it['id'], $cfg['skip'], true ) );
			if ( 'skip' === $g['mode'] || ! $g['items'] ) {
				continue;
			}
			if ( 'addon' === $g['mode'] ) {
				foreach ( $g['items'] as $it ) {
					[$price]  = self::parse_price( (string) $it['cena'] );
					$data     = array(
						'name'       => self::item_name( $it ),
						'price_text' => (string) $it['cena'],
					);
					$existing = $adds[ (int) $it['id'] ] ?? null;
					if ( null !== $price ) {
						$data['price'] = $price;
					}
					if ( ! empty( $it['trvanie'] ) ) {
						$data['duration'] = (int) $it['trvanie'];
					}
					if ( $existing ) {
						$diff = array_filter( $data, fn( $v, $k ) => (string) $existing[ $k ] !== (string) $v && ! ( 'price' === $k && abs( (float) $existing[ $k ] - (float) $v ) < 0.005 ), ARRAY_FILTER_USE_BOTH );
						if ( $diff ) {
							$wpdb->update( Db::t( 'addons' ), $diff, array( 'id' => (int) $existing['id'] ) );
							++$stats['updated'];
						}
					} elseif ( $new ) {
						$wpdb->insert(
							Db::t( 'addons' ),
							$data + array(
								'price'     => 0,
								'duration'  => 0,
								'active'    => 1,
								'applies'   => 'service',
								'cennik_id' => (int) $it['id'],
							)
						);
						++$stats['addons'];
					}
				}
				continue;
			}

			// Služby / prenájmy: kategória cenníka = kategória, podkategória = podkategória.
			$kref = $g['parent'] ?: $g['ref'];
			if ( ! isset( $kcat[ $kref ] ) ) {
				$kcat[ $kref ] = $ensure_cat( $kref, $kpos[ $kref ][0] ?? $g['name'], 0, $kpos[ $kref ][1] ?? $pos );
			}
			$cat_id = $g['parent'] ? $ensure_cat( $g['ref'], $g['name'], $kcat[ $kref ], $pos ) : $kcat[ $kref ];

			foreach ( array_values( $g['items'] ) as $i => $it ) {
				[$price, $from] = self::parse_price( (string) $it['cena'] );
				$data           = array(
					'name'       => self::item_name( $it ),
					'price_text' => (string) $it['cena'],
					'price_from' => $from ? 1 : 0,
				);
				if ( null !== $price ) {
					$data['price'] = $price;
				}
				if ( ! empty( $it['trvanie'] ) ) {
					$data['duration'] = (int) $it['trvanie'];
				}
				$existing = $svcs[ (int) $it['id'] ] ?? null;
				if ( $existing ) {
					$diff = array_filter( $data, fn( $v, $k ) => (string) $existing[ $k ] !== (string) $v && ! ( 'price' === $k && abs( (float) $existing[ $k ] - (float) $v ) < 0.005 ), ARRAY_FILTER_USE_BOTH );
					if ( $diff ) {
						$wpdb->update( Db::t( 'services' ), $diff, array( 'id' => (int) $existing['id'] ) );
						++$stats['updated'];
					}
					if ( empty( $it['trvanie'] ) && (int) $existing['duration'] > 0 ) {
						$push[ (int) $it['id'] ] = array( 'trvanie' => (int) $existing['duration'] );
					}
				} elseif ( $new ) {
					$wpdb->insert(
						Db::t( 'services' ),
						$data + array(
							'category_id'  => $cat_id,
							'kind'         => 'rental' === $g['mode'] ? 'rental' : 'service',
							'price'        => 0,
							'duration'     => 0,
							'capacity'     => 1,
							'auto_confirm' => 1,
							'visible'      => 1,
							'active'       => 1,
							'priority'     => 1000 - $i,
							'cennik_id'    => (int) $it['id'],
						)
					);
					++$stats['created'];
				}
			}
		}

		if ( $push && 'both' === $cfg['direction'] && self::writable() ) {
			$stats['pushed'] = (int) bs_cennik_update_items( $push, __( 'Duration added from the booking system', 'rezervacie' ) );
		}
		$stats['removed'] = self::prune();
		self::$busy       = false;

		Skills::rebuild();
		Tree::bump();
		update_option(
			'rzv_cennik_last',
			array(
				'time'  => time(),
				'stats' => $stats,
			),
			false
		);
		do_action( 'rezervacie_cennik_synced', $stats );
		return $stats;
	}

	/**
	 * Odstráni prepojené služby a doplnky, ktorých riadok v cenníku už nie je alebo je vynechaný.
	 * Služba s rezerváciami sa len deaktivuje a odpojí (história ostane).
	 *
	 * @return int Počet odstránených / deaktivovaných záznamov.
	 */
	private static function prune(): int {
		global $wpdb;
		$items = self::items();
		if ( ! $items ) {
			return 0; // Prázdny cenník (napr. počas importu) – nič nemazať.
		}
		$skip = self::config()['skip'];
		$gone = fn( int $cid ): bool => ! isset( $items[ $cid ] ) || in_array( $cid, $skip, true );
		$n    = 0;
		foreach ( Db::all( 'services', 'cennik_id IS NOT NULL', 'id ASC' ) as $s ) {
			if ( ! $gone( (int) $s['cennik_id'] ) ) {
				continue;
			}
			$sid = (int) $s['id'];
			if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE service_id = %d', Db::t( 'bookings' ), $sid ) ) ) {
				$wpdb->update(
					Db::t( 'services' ),
					array(
						'active'    => 0,
						'cennik_id' => null,
					),
					array( 'id' => $sid )
				);
			} else {
				$wpdb->delete( Db::t( 'services' ), array( 'id' => $sid ) );
				foreach ( array( 'service_worker', 'service_addon', 'service_resource', 'service_field' ) as $pt ) {
					$wpdb->delete( Db::t( $pt ), array( 'service_id' => $sid ) );
				}
			}
			++$n;
		}
		foreach ( Db::all( 'addons', 'cennik_id IS NOT NULL', 'id ASC' ) as $a ) {
			if ( $gone( (int) $a['cennik_id'] ) ) {
				$wpdb->delete( Db::t( 'addons' ), array( 'id' => (int) $a['id'] ) );
				$wpdb->delete( Db::t( 'service_addon' ), array( 'addon_id' => (int) $a['id'] ) );
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Nastaví zoznam riadkov cenníka, ktoré sa do rezervácií nepreberajú.
	 *
	 * @param int[] $ids ID riadkov cenníka.
	 */
	public static function set_skip( array $ids ): void {
		$cfg         = self::config();
		$cfg['skip'] = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		update_option( self::OPTION, $cfg, false );
	}

	/**
	 * Zapíše zmenu jednej služby alebo doplnku späť do cenníka.
	 *
	 * @param string $table Tabuľka: services alebo addons.
	 * @param int    $id    ID záznamu.
	 * @return int Počet zmenených riadkov cenníka.
	 */
	public static function push( string $table, int $id ): int {
		return self::push_many( array( array( $table, $id ) ) );
	}

	/**
	 * Zapíše zmeny viacerých služieb / doplnkov späť do cenníka jedným uložením.
	 *
	 * @param array<int,array{0:string,1:int}> $refs Dvojice [tabuľka, ID].
	 * @return int Počet zmenených riadkov cenníka.
	 */
	public static function push_many( array $refs ): int {
		global $wpdb;
		if ( self::$busy || ! self::two_way() || ! $refs ) {
			return 0;
		}
		$items   = self::items();
		$changes = array();
		foreach ( $refs as [$table, $id] ) {
			$table = 'addons' === $table ? 'addons' : 'services';
			$row   = Db::row( $table, (int) $id );
			$it    = $row && $row['cennik_id'] ? ( $items[ (int) $row['cennik_id'] ] ?? null ) : null;
			if ( ! $it ) {
				continue;
			}
			$c = array();
			if ( (int) $row['duration'] > 0 && (int) $row['duration'] !== (int) $it['trvanie'] ) {
				$c['trvanie'] = (int) $row['duration'];
			}
			[$price, $from] = self::parse_price( (string) $it['cena'] );
			$row_from       = isset( $row['price_from'] ) ? (bool) $row['price_from'] : $from;
			if ( null === $price ? (float) $row['price'] > 0 : ( abs( $price - (float) $row['price'] ) > 0.004 || $from !== $row_from ) ) {
				$c['cena'] = self::format_price( (float) $row['price'], $row_from );
				$wpdb->update( Db::t( $table ), array( 'price_text' => $c['cena'] ), array( 'id' => (int) $row['id'] ) );
			}
			if ( self::item_name( $it ) !== $row['name'] ) {
				if ( '' !== $it['nazov'] && str_starts_with( $row['name'], $it['nazov'] ) ) {
					$c['popis'] = trim( substr( $row['name'], strlen( $it['nazov'] ) ) );
				} else {
					$c['nazov'] = $row['name'];
					$c['popis'] = '';
				}
			}
			if ( $c ) {
				$changes[ (int) $row['cennik_id'] ] = $c;
			}
		}
		if ( ! $changes ) {
			return 0;
		}
		self::$busy = true;
		$n          = (int) bs_cennik_update_items( $changes, __( 'Change from the booking system', 'rezervacie' ) );
		self::$busy = false;
		return $n;
	}

	/**
	 * Pridá vlastnú službu do cenníka (do skupiny, s ktorou je prepojená jej kategória) a prepojí ju.
	 *
	 * @param int $service_id ID služby.
	 * @return true|\WP_Error Úspech alebo chyba.
	 */
	public static function add_to_cennik( int $service_id ) {
		global $wpdb;
		$svc = Db::row( 'services', $service_id );
		$cat = $svc && $svc['category_id'] ? Db::row( 'categories', (int) $svc['category_id'] ) : null;
		if ( ! $svc || $svc['cennik_id'] || ! $cat || ! $cat['cennik_ref'] || ! function_exists( 'bs_cennik_add_item' ) ) {
			return new \WP_Error( 'rzv_cennik', __( 'This service cannot be added to the price list - its category is not linked to the price list.', 'rezervacie' ) );
		}
		[$typ, $gid] = explode( ':', $cat['cennik_ref'] ) + array( '', 0 );
		self::$busy  = true;
		$new_id      = (int) bs_cennik_add_item(
			$typ,
			(int) $gid,
			array(
				'nazov'   => $svc['name'],
				'popis'   => '',
				'cena'    => self::format_price( (float) $svc['price'], (bool) $svc['price_from'] ),
				'trvanie' => (int) $svc['duration'],
			)
		);
		self::$busy  = false;
		if ( ! $new_id ) {
			return new \WP_Error( 'rzv_cennik', __( 'The price list did not accept the row.', 'rezervacie' ) );
		}
		$wpdb->update(
			Db::t( 'services' ),
			array(
				'cennik_id'  => $new_id,
				'price_text' => self::format_price( (float) $svc['price'], (bool) $svc['price_from'] ),
			),
			array( 'id' => $service_id )
		);
		return true;
	}

	/**
	 * Zruší prepojenie služby / doplnku s cenníkom (stane sa vlastným záznamom).
	 *
	 * @param string $table Tabuľka: services alebo addons.
	 * @param int    $id    ID záznamu.
	 */
	public static function unlink( string $table, int $id ): void {
		global $wpdb;
		$wpdb->update( Db::t( 'addons' === $table ? 'addons' : 'services' ), array( 'cennik_id' => null ), array( 'id' => $id ) );
	}
}
