<?php
/**
 * Administrácia: zľavové kódy, poukážky a platby.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Admin;

use Rezervacie\Coupons;
use Rezervacie\Db;
use Rezervacie\Mailer;
use Rezervacie\Payments;
use Rezervacie\Settings;
use Rezervacie\Vouchers;

defined( 'ABSPATH' ) || exit;

/**
 * Admin F2: zľavové kódy, poukážky, platby.
 */
class Commerce {

	/**
	 * Zaregistruje admin-post akcie pre poukážky a platby.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_post_rzv_voucher_action', array( self::class, 'voucher_action' ) );
		add_action( 'admin_post_rzv_payment_paid', array( self::class, 'payment_paid' ) );
	}

	/**
	 * Vráti zoznam záznamov tabuľky ako voľby pre select (ID => hodnota stĺpca).
	 *
	 * @param string $table Názov tabuľky bez prefixu.
	 * @param string $label Stĺpec použitý ako text voľby.
	 * @return array<int|string,mixed> Voľby zoradené podľa stĺpca vzostupne.
	 */
	private static function opts( string $table, string $label = 'name' ): array {
		$out = array();
		foreach ( Db::all( $table, '1=1', $label . ' ASC' ) as $r ) {
			$out[ $r['id'] ] = $r[ $label ];
		}
		return $out;
	}

	/**
	 * Definície CRUD obrazoviek: zľavové kódy, ponuka poukážok a predané poukážky.
	 *
	 * @param callable $yes   Generátor bunky áno/nie pre stĺpec.
	 * @param callable $money Generátor bunky so sumou pre stĺpec.
	 * @return array<string,array<string,mixed>> Definície podľa slugu stránky.
	 */
	public static function cruds( callable $yes, callable $money ): array {
		$defs = array();

		$defs['rzv-coupons'] = array(
			'table'       => 'coupons',
			'title'       => 'Zľavové kódy',
			'singular'    => 'zľavový kód',
			'order'       => 'id DESC',
			'search'      => array( 'code', 'note' ),
			'intro'       => 'Kódy, ktoré zákazníci zadajú pri rezervácii alebo nákupe poukážky.',
			'columns'     => array(
				'code'   => array( 'Kód', fn( $r ) => '<code>' . esc_html( $r['code'] ) . '</code>' . ( $r['note'] ? '<br><small>' . esc_html( $r['note'] ) . '</small>' : '' ) ),
				'value'  => array( 'Zľava', fn( $r ) => esc_html( Coupons::label( $r ) ) ),
				'scope'  => array( 'Platí pre', fn( $r ) => esc_html( Coupons::SCOPES[ $r['scope'] ] ?? $r['scope'] ) ),
				'valid'  => array( 'Platnosť', fn( $r ) => esc_html( ( $r['valid_from'] ? Vouchers::date( $r['valid_from'] ) : '…' ) . ' – ' . ( $r['valid_to'] ? Vouchers::date( $r['valid_to'] ) : '…' ) ) ),
				'uses'   => array( 'Použitie', fn( $r ) => (int) $r['uses'] . ( $r['max_uses'] ? ' / ' . (int) $r['max_uses'] : '' ) ),
				'limits' => array(
					'Obmedzenia',
					fn( $r ) => esc_html(
						implode(
							', ',
							array_filter(
								array(
									$r['per_customer'] ? $r['per_customer'] . '× na zákazníka' : '',
									(float) $r['min_amount'] > 0 ? 'od ' . Settings::money( $r['min_amount'] ) : '',
									Db::pivot( 'coupon_service', 'coupon_id', (int) $r['id'], 'service_id' ) ? 'vybrané služby' : '',
								)
							)
						) ?: '—'
					),
				),
				'active' => array( 'Aktívny', $yes( 'active' ) ),
			),
			'fields'      => array(
				array(
					'key'      => 'code',
					'label'    => 'Kód',
					'required' => true,
					'help'     => 'Napr. LETO20. Veľké/malé písmená sa nerozlišujú.',
				),
				array(
					'key'   => 'note',
					'label' => 'Interná poznámka',
				),
				array(
					'key'     => 'type',
					'label'   => 'Typ zľavy',
					'type'    => 'select',
					'options' => Coupons::TYPES,
				),
				array(
					'key'   => 'value',
					'label' => 'Hodnota',
					'type'  => 'decimal',
					'help'  => 'Percentá alebo suma v €.',
				),
				array(
					'key'     => 'scope',
					'label'   => 'Platí pre',
					'type'    => 'select',
					'options' => Coupons::SCOPES,
				),
				array(
					'key'     => 'services',
					'label'   => 'Len pre služby',
					'type'    => 'multi',
					'options' => fn() => self::opts( 'services' ),
					'pivot'   => array( 'coupon_service', 'coupon_id', 'service_id' ),
					'help'    => 'Nič nevybrané = všetky služby.',
				),
				array(
					'key'   => 'valid_from',
					'label' => 'Platí od',
					'type'  => 'date',
				),
				array(
					'key'   => 'valid_to',
					'label' => 'Platí do',
					'type'  => 'date',
				),
				array(
					'key'      => 'max_uses',
					'label'    => 'Max. počet použití',
					'type'     => 'number',
					'nullable' => true,
					'min'      => '1',
					'help'     => 'Prázdne = neobmedzene.',
				),
				array(
					'key'      => 'per_customer',
					'label'    => 'Max. na zákazníka',
					'type'     => 'number',
					'nullable' => true,
					'min'      => '1',
					'help'     => 'Podľa e-mailu. Prázdne = neobmedzene.',
				),
				array(
					'key'     => 'min_amount',
					'label'   => 'Minimálna suma',
					'type'    => 'money',
					'default' => 0,
				),
				array(
					'key'     => 'active',
					'label'   => 'Aktívny',
					'type'    => 'checkbox',
					'default' => 1,
				),
			),
			'before_save' => function ( $data, $id ) {
				global $wpdb;
				$data['code'] = Coupons::normalize( $data['code'] );
				if ( '' === $data['code'] ) {
					return new \WP_Error( 'rzv', 'Zadajte kód.' );
				}
				$dup = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE code = %s AND id <> %d', Db::t( 'coupons' ), $data['code'], $id ) );
				$dup = $dup ?: $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE code = %s', Db::t( 'vouchers' ), $data['code'] ) );
				if ( $dup ) {
					return new \WP_Error( 'rzv', 'Kód už existuje.' );
				}
				$data['value'] = round( (float) $data['value'], 2 );
				if ( 'percent' === $data['type'] && $data['value'] > 100 ) {
					return new \WP_Error( 'rzv', 'Percentuálna zľava môže byť najviac 100 %.' );
				}
				foreach ( array( 'max_uses', 'per_customer' ) as $k ) {
					$data[ $k ] = $data[ $k ] ? (int) $data[ $k ] : null;
				}
				if ( ! $id ) {
					$data['created_at'] = Db::now();
				}
				return $data;
			},
		);

		$defs['rzv-voucher-types'] = array(
			'table'       => 'voucher_types',
			'title'       => 'Poukážky a permanentky – ponuka',
			'singular'    => 'poukážka',
			'order'       => 'priority DESC, name ASC',
			'intro'       => 'Čo predávate. Predajná stránka: shortcode <code>[rezervacie_poukazky]</code>.',
			'header_html' => function () {
					$u = self::voucher_page_url();
					return $u ? ' <a class="page-title-action" target="_blank" href="' . esc_url( $u ) . '">Predajná stránka</a>' : '';
			},
			'columns'     => array(
				'name'          => 'Názov',
				'kind'          => array( 'Druh', fn( $r ) => esc_html( Vouchers::KINDS[ $r['kind'] ] ?? $r['kind'] ) ),
				'value'         => array( 'Obsah', fn( $r ) => esc_html( 'value' === $r['kind'] ? Settings::money( $r['value'] ) : ( ( 'pass' === $r['kind'] ? $r['entries'] . '× ' : '' ) . ( self::opts( 'services' )[ $r['service_id'] ] ?? '?' ) ) ) ),
				'price'         => array( 'Cena', $money( 'price' ) ),
				'validity_days' => array( 'Platnosť', fn( $r ) => (int) $r['validity_days'] . ' dní' ),
				'sell_online'   => array( 'Online predaj', $yes( 'sell_online' ) ),
				'active'        => array( 'Aktívna', $yes( 'active' ) ),
			),
			'fields'      => array(
				array(
					'key'      => 'name',
					'label'    => 'Názov',
					'required' => true,
				),
				array(
					'key'   => 'description',
					'label' => 'Popis',
					'type'  => 'textarea',
					'rows'  => 2,
				),
				array(
					'key'     => 'kind',
					'label'   => 'Druh',
					'type'    => 'select',
					'options' => Vouchers::KINDS,
				),
				array(
					'key'     => 'value',
					'label'   => 'Hodnota poukážky',
					'type'    => 'money',
					'default' => 0,
					'help'    => 'Pri hodnotovej poukážke – suma, ktorú zákazník čerpá.',
				),
				array(
					'key'      => 'service_id',
					'label'    => 'Služba',
					'type'     => 'select',
					'nullable' => true,
					'options'  => fn() => self::opts( 'services' ),
					'help'     => 'Pri poukážke na službu a permanentke.',
				),
				array(
					'key'     => 'entries',
					'label'   => 'Počet vstupov',
					'type'    => 'number',
					'default' => 10,
					'min'     => 1,
					'help'    => 'Len permanentka.',
				),
				array(
					'key'     => 'price',
					'label'   => 'Predajná cena',
					'type'    => 'money',
					'default' => 0,
					'help'    => 'Napr. permanentka 10 vstupov za cenu 9.',
				),
				array(
					'key'     => 'validity_days',
					'label'   => 'Platnosť',
					'type'    => 'number',
					'default' => 365,
					'min'     => 1,
					'suffix'  => 'dní od zaplatenia',
				),
				array(
					'key'   => 'image',
					'label' => 'Obrázok',
					'type'  => 'media',
				),
				array(
					'key'   => 'color',
					'label' => 'Farba',
					'type'  => 'color',
				),
				array(
					'key'     => 'priority',
					'label'   => 'Priorita',
					'type'    => 'number',
					'default' => 0,
				),
				array(
					'key'     => 'sell_online',
					'label'   => 'Predávať online',
					'type'    => 'checkbox',
					'default' => 1,
				),
				array(
					'key'     => 'active',
					'label'   => 'Aktívna',
					'type'    => 'checkbox',
					'default' => 1,
				),
			),
			'before_save' => function ( $data ) {
				if ( 'value' !== $data['kind'] && empty( $data['service_id'] ) ) {
					return new \WP_Error( 'rzv', 'Vyberte službu.' );
				}
				if ( 'value' === $data['kind'] && (float) $data['value'] <= 0 ) {
					return new \WP_Error( 'rzv', 'Zadajte hodnotu poukážky.' );
				}
				if ( 'value' === $data['kind'] ) {
					$data['service_id'] = null;
				}
				if ( (float) $data['price'] <= 0 ) {
					$data['price'] = 'value' === $data['kind'] ? $data['value'] : $data['price'];
				}
				return $data;
			},
		);

		$defs['rzv-vouchers'] = array(
			'table'       => 'vouchers',
			'title'       => 'Predané poukážky',
			'singular'    => 'poukážka',
			'order'       => 'id DESC',
			'search'      => array( 'code', 'buyer_name', 'buyer_email', 'recipient' ),
			'intro'       => 'Pridaním vystavíte poukážku ručne (napr. predaj na prevádzke). Nezaplatené online objednávky sa zrušia po ' . (int) Settings::get( 'voucher_pay_days' ) . ' dňoch.',
			'columns'     => array(
				'code'     => array( 'Kód', fn( $r ) => '<code>' . esc_html( $r['code'] ) . '</code><br><small>' . esc_html( $r['name'] ) . '</small>' ),
				'value'    => array( 'Hodnota', fn( $r ) => esc_html( Vouchers::value_label( $r ) ) ),
				'left'     => array( 'Zostáva', fn( $r ) => esc_html( Vouchers::remaining_label( $r ) ) ),
				'buyer'    => array( 'Kupujúci', fn( $r ) => esc_html( (string) $r['buyer_name'] ) . '<br><small>' . esc_html( (string) $r['buyer_email'] ) . '</small>' . ( $r['recipient'] ? '<br><small>pre: ' . esc_html( $r['recipient'] ) . '</small>' : '' ) ),
				'price'    => array( 'Cena', fn( $r ) => esc_html( Settings::money( (float) $r['price'] - (float) $r['discount'] ) ) . ( $r['coupon_code'] ? '<br><small>' . esc_html( $r['coupon_code'] ) . '</small>' : '' ) ),
				'valid_to' => array( 'Platí do', fn( $r ) => esc_html( Vouchers::date( $r['valid_to'] ) ) ),
				'status'   => array( 'Stav', fn( $r ) => '<span class="rzv-badge rzv-badge--v-' . esc_attr( $r['status'] ) . '">' . esc_html( Vouchers::STATUSES[ $r['status'] ] ?? $r['status'] ) . '</span>' ),
			),
			'row_actions' => function ( $r ) {
				$a   = '';
				$act = fn( $op, $label, $confirm = '' ) => '<a class="button button-small"' . ( $confirm ? ' onclick="return confirm(\'' . esc_js( $confirm ) . '\')"' : '' ) . ' href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rzv_voucher_action&do=' . $op . '&id=' . $r['id'] ), 'rzv_voucher_' . $r['id'] ) ) . '">' . esc_html( $label ) . '</a> ';
				if ( 'unpaid' === $r['status'] ) {
					$a .= $act( 'paid', 'Zaplatené', 'Označiť ako zaplatenú a poslať zákazníkovi?' );
				}
				if ( 'active' === $r['status'] && $r['buyer_email'] ) {
					$a .= $act( 'send', 'Poslať e-mail' );
				}
				$a .= '<a class="button button-small" target="_blank" href="' . esc_url( Vouchers::url( $r ) ) . '">Zobraziť</a> ';
				return $a;
			},
			'fields'      => array(
				array(
					'key'      => 'type_id',
					'label'    => 'Z ponuky',
					'type'     => 'select',
					'nullable' => true,
					'options'  => fn() => self::opts( 'voucher_types' ),
					'help'     => 'Pri novej poukážke doplní druh, hodnotu, službu a platnosť.',
				),
				array(
					'key'   => 'code',
					'label' => 'Kód',
					'help'  => 'Prázdne = vygeneruje sa.',
				),
				array(
					'key'   => 'name',
					'label' => 'Názov',
				),
				array(
					'key'     => 'kind',
					'label'   => 'Druh',
					'type'    => 'select',
					'options' => Vouchers::KINDS,
				),
				array(
					'key'      => 'service_id',
					'label'    => 'Služba',
					'type'     => 'select',
					'nullable' => true,
					'options'  => fn() => self::opts( 'services' ),
				),
				array(
					'key'     => 'initial_value',
					'label'   => 'Hodnota',
					'type'    => 'money',
					'default' => 0,
				),
				array(
					'key'     => 'balance',
					'label'   => 'Zostatok',
					'type'    => 'money',
					'default' => 0,
					'help'    => 'Hodnotová poukážka.',
				),
				array(
					'key'     => 'entries_total',
					'label'   => 'Vstupov spolu',
					'type'    => 'number',
					'default' => 0,
					'min'     => 0,
				),
				array(
					'key'     => 'entries_left',
					'label'   => 'Zostáva vstupov',
					'type'    => 'number',
					'default' => 0,
					'min'     => 0,
				),
				array(
					'key'     => 'price',
					'label'   => 'Predajná cena',
					'type'    => 'money',
					'default' => 0,
				),
				array(
					'key'   => 'valid_to',
					'label' => 'Platí do',
					'type'  => 'date',
				),
				array(
					'key'     => 'status',
					'label'   => 'Stav',
					'type'    => 'select',
					'options' => Vouchers::STATUSES,
					'default' => 'active',
				),
				array(
					'key'   => 'buyer_name',
					'label' => 'Kupujúci',
				),
				array(
					'key'   => 'buyer_email',
					'label' => 'E-mail kupujúceho',
					'type'  => 'email',
				),
				array(
					'key'   => 'buyer_phone',
					'label' => 'Telefón',
					'type'  => 'tel',
				),
				array(
					'key'   => 'recipient',
					'label' => 'Pre koho',
				),
				array(
					'key'   => 'message',
					'label' => 'Venovanie',
					'type'  => 'textarea',
					'rows'  => 2,
				),
				array(
					'key'  => 'history',
					'type' => 'html',
					'html' => fn( $row ) => self::voucher_history( $row ),
				),
			),
			'before_save' => function ( $data, $id ) {
				global $wpdb;
				$data['code'] = Coupons::normalize( (string) $data['code'] );
				if ( ! $id ) {
					$type = $data['type_id'] ? Db::row( 'voucher_types', (int) $data['type_id'] ) : null;
					if ( $type ) {
						$data['kind']       = $type['kind'];
						$data['name']       = $data['name'] ?: $type['name'];
						$data['service_id'] = 'value' === $type['kind'] ? null : (int) $type['service_id'];
						if ( (float) $data['initial_value'] <= 0 ) {
							$data['initial_value'] = 'value' === $type['kind'] ? (float) $type['value'] : (float) $type['price'];
						}
						if ( (int) $data['entries_total'] <= 0 && 'value' !== $type['kind'] ) {
							$data['entries_total'] = 'pass' === $type['kind'] ? (int) $type['entries'] : 1;
						}
						if ( (float) $data['price'] <= 0 ) {
							$data['price'] = (float) $type['price'];
						}
						if ( ! $data['valid_to'] ) {
							$data['valid_to'] = wp_date( 'Y-m-d', time() + (int) $type['validity_days'] * DAY_IN_SECONDS );
						}
					}
					if ( 'value' === $data['kind'] && (float) $data['balance'] <= 0 ) {
						$data['balance'] = $data['initial_value'];
					}
					if ( 'value' !== $data['kind'] && (int) $data['entries_left'] <= 0 ) {
						$data['entries_left']  = max( 1, (int) $data['entries_total'] );
						$data['entries_total'] = max( 1, (int) $data['entries_total'] );
					}
					$data['code']       = $data['code'] ?: Vouchers::generate_code();
					$data['token']      = \Rezervacie\Booking::token();
					$data['created_at'] = Db::now();
					$data['source']     = 'admin';
					if ( 'active' === $data['status'] ) {
						$data['activated_at'] = Db::now();
					}
					$data['name'] = $data['name'] ?: 'Darčeková poukážka';
				}
				if ( '' === $data['code'] ) {
					return new \WP_Error( 'rzv', 'Zadajte kód.' );
				}
				$dup = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE code = %s AND id <> %d', Db::t( 'vouchers' ), $data['code'], $id ) )
						?: $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE code = %s', Db::t( 'coupons' ), $data['code'] ) );
				if ( $dup ) {
					return new \WP_Error( 'rzv', 'Kód už existuje.' );
				}
				if ( 'value' !== $data['kind'] && empty( $data['service_id'] ) ) {
					return new \WP_Error( 'rzv', 'Vyberte službu.' );
				}
				return $data;
			},
		);

		return $defs;
	}

	/**
	 * Zostaví HTML históriy čerpania poukážky a jej platieb pre formulár v administrácii.
	 *
	 * @param array<string,mixed> $row Riadok poukážky (pri novej poukážke bez ID).
	 * @return string HTML s už escapovanými hodnotami.
	 */
	private static function voucher_history( array $row ): string {
		global $wpdb;
		if ( empty( $row['id'] ) ) {
			return '';
		}
		$uses = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE voucher_id = %d ORDER BY id', Db::t( 'voucher_uses' ), (int) $row['id'] ), ARRAY_A ) ?: array();
		$pays = Payments::for_voucher( (int) $row['id'] );
		$h    = '<h3>Čerpanie</h3>';
		if ( ! $uses ) {
			$h .= '<p>Zatiaľ nečerpaná.</p>';
		} else {
			$h .= '<table class="widefat striped" style="max-width:640px"><tbody>';
			foreach ( $uses as $u ) {
				$link = $u['booking_id'] ? ' <a href="' . esc_url( admin_url( 'admin.php?page=rzv-bookings&edit=' . $u['booking_id'] ) ) . '">#' . (int) $u['booking_id'] . '</a>' : '';
				$h   .= '<tr><td>' . esc_html( Mailer::date( $u['created_at'] ) ) . '</td><td>' . esc_html( $u['note'] ) . $link . '</td><td>'
					. esc_html( (float) $u['amount'] > 0 ? Settings::money( $u['amount'] ) : '' ) . ( (int) $u['entries'] ? ' ' . (int) $u['entries'] . ' vstup' : '' ) . '</td></tr>';
			}
			$h .= '</tbody></table>';
		}
		if ( $pays ) {
			$h .= '<h3>Platby</h3><ul>';
			foreach ( $pays as $p ) {
				$h .= '<li>' . esc_html( Mailer::date( $p['created_at'] ) . ' – ' . Settings::money( $p['amount'] ) . ' – ' . ( Payments::METHODS[ $p['method'] ] ?? $p['method'] ) . ' – ' . ( Payments::STATUSES[ $p['status'] ] ?? $p['status'] ) . ' (VS ' . $p['reference'] . ')' ) . '</li>';
			}
			$h .= '</ul>';
		}
		return $h;
	}

	/**
	 * URL stránky s predajom poukážok.
	 *
	 * @return string Trvalý odkaz stránky, alebo prázdny reťazec ak nie je nastavená.
	 */
	public static function voucher_page_url(): string {
		$id = (int) Settings::get( 'voucher_page' );
		return $id ? (string) get_permalink( $id ) : '';
	}

	/**
	 * Spracuje akciu nad poukážkou (označiť ako zaplatenú, poslať e-mail) a presmeruje späť.
	 *
	 * @return void
	 */
	public static function voucher_action(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- ID slúži na zostavenie nonce, ten sa overuje check_admin_referer() hneď nižšie.
		$id = absint( wp_unslash( $_GET['id'] ?? 0 ) );
		check_admin_referer( 'rzv_voucher_' . $id );
		if ( ! current_user_can( 'rzv_manage' ) ) {
			wp_die( 'Nedostatočné oprávnenia.' );
		}
		$v  = Vouchers::get( $id );
		$op = sanitize_key( wp_unslash( $_GET['do'] ?? '' ) );
		if ( $v && 'paid' === $op ) {
			$pending = array_values( array_filter( Payments::for_voucher( $id ), fn( $p ) => 'pending' === $p['status'] ) );
			if ( $pending ) {
				Payments::mark_paid( (int) $pending[0]['id'], 'transfer' );
			} else {
				Vouchers::activate( $id );
			}
		} elseif ( $v && 'send' === $op ) {
			Mailer::voucher( $v );
		}
		wp_safe_redirect( add_query_arg( 'msg', 'saved', wp_get_referer() ?: admin_url( 'admin.php?page=rzv-vouchers' ) ) );
		exit;
	}

	/**
	 * Označí platbu ako prijatú (prevodom) a presmeruje späť.
	 *
	 * @return void
	 */
	public static function payment_paid(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- ID slúži na zostavenie nonce, ten sa overuje check_admin_referer() hneď nižšie.
		$id = absint( wp_unslash( $_GET['id'] ?? 0 ) );
		check_admin_referer( 'rzv_payment_' . $id );
		if ( ! current_user_can( 'rzv_manage' ) ) {
			wp_die( 'Nedostatočné oprávnenia.' );
		}
		Payments::mark_paid( $id, 'transfer' );
		wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=rzv-payments' ) );
		exit;
	}

	/**
	 * Vykreslí zoznam platieb s filtrom podľa stavu (posledných 200).
	 *
	 * @return void
	 */
	public static function render_payments(): void {
		global $wpdb;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- čisto čítajúci filter stavu.
		$status = sanitize_key( wp_unslash( $_GET['status'] ?? '' ) );
		// Konkrétny stav, inak všetky okrem zrušených.
		$status_filter = isset( Payments::STATUSES[ $status ] ) ? $status : '';
		$rows          = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.*, b.start_at, s.name AS service_name, CONCAT(c.first_name, ' ', c.last_name) AS customer, v.code AS voucher_code, v.buyer_name
				FROM %i p
				LEFT JOIN %i b ON b.id = p.booking_id
				LEFT JOIN %i s ON s.id = b.service_id
				LEFT JOIN %i c ON c.id = b.customer_id
				LEFT JOIN %i v ON v.id = p.voucher_id
				WHERE ( ( %s <> '' AND p.status = %s ) OR ( %s = '' AND p.status <> 'cancelled' ) ) ORDER BY p.id DESC LIMIT 200",
				Db::t( 'payments' ),
				Db::t( 'bookings' ),
				Db::t( 'services' ),
				Db::t( 'customers' ),
				Db::t( 'vouchers' ),
				$status_filter,
				$status_filter,
				$status_filter
			),
			ARRAY_A
		) ?: array();
		$sum           = (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(amount),0) FROM %i WHERE status = 'paid' AND paid_at >= %s",
				Db::t( 'payments' ),
				wp_date( 'Y-m-01' )
			)
		);
		echo '<div class="wrap rzv-admin"><h1>Platby</h1>';
		echo '<p>Prijaté tento mesiac: <strong>' . esc_html( Settings::money( $sum ) ) . '</strong></p>';
		echo '<ul class="subsubsub">';
		$links       = array(
			''          => 'Všetky',
			'pending'   => 'Čakajúce',
			'paid'      => 'Zaplatené',
			'cancelled' => 'Zrušené',
		);
		$i           = 0;
		$links_count = count( $links );
		foreach ( $links as $k => $l ) {
			echo '<li><a href="' . esc_url( admin_url( 'admin.php?page=rzv-payments' . ( $k ? '&status=' . $k : '' ) ) ) . '"' . ( $status === $k ? ' class="current"' : '' ) . '>' . esc_html( $l ) . '</a>' . ( ++$i < $links_count ? ' | ' : '' ) . '</li>';
		}
		echo '</ul><table class="widefat striped rzv-table"><thead><tr><th>Vytvorená</th><th>Za čo</th><th>Suma</th><th>VS</th><th>Spôsob</th><th>Stav</th><th>Zaplatená</th><th></th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="8">Žiadne platby.</td></tr>';
		}
		foreach ( $rows as $p ) {
			if ( $p['booking_id'] ) {
				$what = '<a href="' . esc_url( admin_url( 'admin.php?page=rzv-bookings&edit=' . $p['booking_id'] ) ) . '">Rezervácia #' . (int) $p['booking_id'] . '</a><br><small>'
					. esc_html( trim( (string) $p['customer'] ) . ' · ' . $p['service_name'] . ' · ' . ( $p['start_at'] ? Mailer::date( $p['start_at'] ) : '' ) ) . '</small>';
			} else {
				$what = '<a href="' . esc_url( admin_url( 'admin.php?page=rzv-vouchers&edit=' . $p['voucher_id'] ) ) . '">Poukážka ' . esc_html( (string) $p['voucher_code'] ) . '</a><br><small>' . esc_html( (string) $p['buyer_name'] ) . '</small>';
			}
			$action = 'pending' === $p['status']
				? '<a class="button button-small" onclick="return confirm(\'Označiť platbu ako prijatú?\')" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rzv_payment_paid&id=' . $p['id'] ), 'rzv_payment_' . $p['id'] ) ) . '">Prijatá</a>'
				: '';
			printf(
				'<tr><td>%s</td><td>%s</td><td><strong>%s</strong></td><td>%s</td><td>%s</td><td><span class="rzv-badge rzv-badge--p-%s">%s</span></td><td>%s</td><td>%s</td></tr>',
				esc_html( Mailer::date( $p['created_at'] ) ),
				$what, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- zostavené len z esc_url/esc_html/(int).
				esc_html( Settings::money( $p['amount'] ) ),
				esc_html( (string) $p['reference'] ),
				esc_html( Payments::METHODS[ $p['method'] ] ?? $p['method'] ),
				esc_attr( $p['status'] ),
				esc_html( Payments::STATUSES[ $p['status'] ] ?? $p['status'] ),
				esc_html( $p['paid_at'] ? Mailer::date( $p['paid_at'] ) : '—' ),
				$action // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- zostavené len z esc_url/wp_nonce_url.
			);
		}
		echo '</tbody></table></div>';
	}
}
