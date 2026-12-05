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
			'title'       => __( 'Discount codes', 'rezervacie' ),
			'singular'    => __( 'discount code', 'rezervacie' ),
			'order'       => 'id DESC',
			'search'      => array( 'code', 'note' ),
			'intro'       => __( 'Codes that customers enter when booking or buying a voucher.', 'rezervacie' ),
			'columns'     => array(
				'code'   => array( __( 'Code', 'rezervacie' ), fn( $r ) => '<code>' . esc_html( $r['code'] ) . '</code>' . ( $r['note'] ? '<br><small>' . esc_html( $r['note'] ) . '</small>' : '' ) ),
				'value'  => array( __( 'Discount', 'rezervacie' ), fn( $r ) => esc_html( Coupons::label( $r ) ) ),
				'scope'  => array( __( 'Applies to', 'rezervacie' ), fn( $r ) => esc_html( Coupons::scopes()[ $r['scope'] ] ?? $r['scope'] ) ),
				'valid'  => array( __( 'Validity', 'rezervacie' ), fn( $r ) => esc_html( ( $r['valid_from'] ? Vouchers::date( $r['valid_from'] ) : '…' ) . ' – ' . ( $r['valid_to'] ? Vouchers::date( $r['valid_to'] ) : '…' ) ) ),
				'uses'   => array( __( 'Uses', 'rezervacie' ), fn( $r ) => (int) $r['uses'] . ( $r['max_uses'] ? ' / ' . (int) $r['max_uses'] : '' ) ),
				'limits' => array(
					__( 'Limits', 'rezervacie' ),
					fn( $r ) => esc_html(
						implode(
							', ',
							array_filter(
								array(
									/* translators: %d: number of uses allowed per customer */
									$r['per_customer'] ? sprintf( __( '%d× per customer', 'rezervacie' ), (int) $r['per_customer'] ) : '',
									/* translators: %s: minimum amount, formatted as money */
									(float) $r['min_amount'] > 0 ? sprintf( __( 'from %s', 'rezervacie' ), Settings::money( $r['min_amount'] ) ) : '',
									Db::pivot( 'coupon_service', 'coupon_id', (int) $r['id'], 'service_id' ) ? __( 'selected services', 'rezervacie' ) : '',
								)
							)
						) ?: '—'
					),
				),
				'active' => array( __( 'Active', 'rezervacie' ), $yes( 'active' ) ),
			),
			'fields'      => array(
				array(
					'key'      => 'code',
					'label'    => __( 'Code', 'rezervacie' ),
					'required' => true,
					'help'     => __( 'E.g. SUMMER20. Not case-sensitive.', 'rezervacie' ),
				),
				array(
					'key'   => 'note',
					'label' => __( 'Internal note', 'rezervacie' ),
				),
				array(
					'key'     => 'type',
					'label'   => __( 'Discount type', 'rezervacie' ),
					'type'    => 'select',
					'options' => Coupons::types(),
				),
				array(
					'key'   => 'value',
					'label' => __( 'Value', 'rezervacie' ),
					'type'  => 'decimal',
					'help'  => __( 'Percentage or amount in EUR.', 'rezervacie' ),
				),
				array(
					'key'     => 'scope',
					'label'   => __( 'Applies to', 'rezervacie' ),
					'type'    => 'select',
					'options' => Coupons::scopes(),
				),
				array(
					'key'     => 'services',
					'label'   => __( 'Only for services', 'rezervacie' ),
					'type'    => 'multi',
					'options' => fn() => self::opts( 'services' ),
					'pivot'   => array( 'coupon_service', 'coupon_id', 'service_id' ),
					'help'    => __( 'Nothing selected = all services.', 'rezervacie' ),
				),
				array(
					'key'   => 'valid_from',
					'label' => __( 'Valid from', 'rezervacie' ),
					'type'  => 'date',
				),
				array(
					'key'   => 'valid_to',
					'label' => __( 'Valid to', 'rezervacie' ),
					'type'  => 'date',
				),
				array(
					'key'      => 'max_uses',
					'label'    => __( 'Max. number of uses', 'rezervacie' ),
					'type'     => 'number',
					'nullable' => true,
					'min'      => '1',
					'help'     => __( 'Empty = unlimited.', 'rezervacie' ),
				),
				array(
					'key'      => 'per_customer',
					'label'    => __( 'Max. per customer', 'rezervacie' ),
					'type'     => 'number',
					'nullable' => true,
					'min'      => '1',
					'help'     => __( 'By email address. Empty = unlimited.', 'rezervacie' ),
				),
				array(
					'key'     => 'min_amount',
					'label'   => __( 'Minimum amount', 'rezervacie' ),
					'type'    => 'money',
					'default' => 0,
				),
				array(
					'key'     => 'active',
					'label'   => __( 'Active', 'rezervacie' ),
					'type'    => 'checkbox',
					'default' => 1,
				),
			),
			'before_save' => function ( $data, $id ) {
				global $wpdb;
				$data['code'] = Coupons::normalize( $data['code'] );
				if ( '' === $data['code'] ) {
					return new \WP_Error( 'rzv', __( 'Enter a code.', 'rezervacie' ) );
				}
				$dup = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE code = %s AND id <> %d', Db::t( 'coupons' ), $data['code'], $id ) );
				$dup = $dup ?: $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE code = %s', Db::t( 'vouchers' ), $data['code'] ) );
				if ( $dup ) {
					return new \WP_Error( 'rzv', __( 'Code already exists.', 'rezervacie' ) );
				}
				$data['value'] = round( (float) $data['value'], 2 );
				if ( 'percent' === $data['type'] && $data['value'] > 100 ) {
					return new \WP_Error( 'rzv', __( 'Percentage discount can be at most 100%.', 'rezervacie' ) );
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
			'title'       => __( 'Vouchers and passes – offer', 'rezervacie' ),
			'singular'    => __( 'voucher', 'rezervacie' ),
			'order'       => 'priority DESC, name ASC',
			'intro'       => sprintf(
				/* translators: %s: shortcode markup, e.g. [rezervacie_poukazky] */
				__( 'What you are selling. Sales page: shortcode %s.', 'rezervacie' ),
				'<code>[rezervacie_poukazky]</code>'
			),
			'header_html' => function () {
					$u = self::voucher_page_url();
					return $u ? ' <a class="page-title-action" target="_blank" href="' . esc_url( $u ) . '">' . esc_html__( 'Sales page', 'rezervacie' ) . '</a>' : '';
			},
			'columns'     => array(
				'name'          => __( 'Name', 'rezervacie' ),
				'kind'          => array( __( 'Kind', 'rezervacie' ), fn( $r ) => esc_html( Vouchers::kinds()[ $r['kind'] ] ?? $r['kind'] ) ),
				'value'         => array( __( 'Content', 'rezervacie' ), fn( $r ) => esc_html( 'value' === $r['kind'] ? Settings::money( $r['value'] ) : ( ( 'pass' === $r['kind'] ? $r['entries'] . '× ' : '' ) . ( self::opts( 'services' )[ $r['service_id'] ] ?? '?' ) ) ) ),
				'price'         => array( __( 'Price', 'rezervacie' ), $money( 'price' ) ),
				'validity_days' => array(
					__( 'Validity', 'rezervacie' ),
					/* translators: %d: number of days */
					fn( $r ) => sprintf( _n( '%d day', '%d days', (int) $r['validity_days'], 'rezervacie' ), (int) $r['validity_days'] ),
				),
				'sell_online'   => array( __( 'Online sales', 'rezervacie' ), $yes( 'sell_online' ) ),
				'active'        => array( __( 'Active', 'rezervacie' ), $yes( 'active' ) ),
			),
			'fields'      => array(
				array(
					'key'      => 'name',
					'label'    => __( 'Name', 'rezervacie' ),
					'required' => true,
				),
				array(
					'key'   => 'description',
					'label' => __( 'Description', 'rezervacie' ),
					'type'  => 'textarea',
					'rows'  => 2,
				),
				array(
					'key'     => 'kind',
					'label'   => __( 'Kind', 'rezervacie' ),
					'type'    => 'select',
					'options' => Vouchers::kinds(),
				),
				array(
					'key'     => 'value',
					'label'   => __( 'Voucher value', 'rezervacie' ),
					'type'    => 'money',
					'default' => 0,
					'help'    => __( 'For a value voucher – the amount the customer redeems.', 'rezervacie' ),
				),
				array(
					'key'      => 'service_id',
					'label'    => __( 'Service', 'rezervacie' ),
					'type'     => 'select',
					'nullable' => true,
					'options'  => fn() => self::opts( 'services' ),
					'help'     => __( 'For a service voucher and a pass.', 'rezervacie' ),
				),
				array(
					'key'     => 'entries',
					'label'   => __( 'Number of entries', 'rezervacie' ),
					'type'    => 'number',
					'default' => 10,
					'min'     => 1,
					'help'    => __( 'Pass only.', 'rezervacie' ),
				),
				array(
					'key'     => 'price',
					'label'   => __( 'Sale price', 'rezervacie' ),
					'type'    => 'money',
					'default' => 0,
					'help'    => __( 'E.g. a pass with 10 entries for a price of 9.', 'rezervacie' ),
				),
				array(
					'key'     => 'validity_days',
					'label'   => __( 'Validity', 'rezervacie' ),
					'type'    => 'number',
					'default' => 365,
					'min'     => 1,
					'suffix'  => __( 'days from payment', 'rezervacie' ),
				),
				array(
					'key'   => 'image',
					'label' => __( 'Image', 'rezervacie' ),
					'type'  => 'media',
				),
				array(
					'key'   => 'color',
					'label' => __( 'Color', 'rezervacie' ),
					'type'  => 'color',
				),
				array(
					'key'     => 'priority',
					'label'   => __( 'Priority', 'rezervacie' ),
					'type'    => 'number',
					'default' => 0,
				),
				array(
					'key'     => 'sell_online',
					'label'   => __( 'Sell online', 'rezervacie' ),
					'type'    => 'checkbox',
					'default' => 1,
				),
				array(
					'key'     => 'active',
					'label'   => __( 'Active', 'rezervacie' ),
					'type'    => 'checkbox',
					'default' => 1,
				),
			),
			'before_save' => function ( $data ) {
				if ( 'value' !== $data['kind'] && empty( $data['service_id'] ) ) {
					return new \WP_Error( 'rzv', __( 'Select a service.', 'rezervacie' ) );
				}
				if ( 'value' === $data['kind'] && (float) $data['value'] <= 0 ) {
					return new \WP_Error( 'rzv', __( 'Enter the voucher value.', 'rezervacie' ) );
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
			'title'       => __( 'Sold vouchers', 'rezervacie' ),
			'singular'    => __( 'voucher', 'rezervacie' ),
			'order'       => 'id DESC',
			'search'      => array( 'code', 'buyer_name', 'buyer_email', 'recipient' ),
			'intro'       => sprintf(
				/* translators: %d: number of days before an unpaid order is cancelled */
				_n(
					'Add one to issue a voucher manually (e.g. a sale at the business). Unpaid online orders are cancelled after %d day.',
					'Add one to issue a voucher manually (e.g. a sale at the business). Unpaid online orders are cancelled after %d days.',
					(int) Settings::get( 'voucher_pay_days' ),
					'rezervacie'
				),
				(int) Settings::get( 'voucher_pay_days' )
			),
			'columns'     => array(
				'code'     => array( __( 'Code', 'rezervacie' ), fn( $r ) => '<code>' . esc_html( $r['code'] ) . '</code><br><small>' . esc_html( $r['name'] ) . '</small>' ),
				'value'    => array( __( 'Value', 'rezervacie' ), fn( $r ) => esc_html( Vouchers::value_label( $r ) ) ),
				'left'     => array( __( 'Remaining', 'rezervacie' ), fn( $r ) => esc_html( Vouchers::remaining_label( $r ) ) ),
				'buyer'    => array(
					__( 'Buyer', 'rezervacie' ),
					/* translators: %s: recipient name */
					fn( $r ) => esc_html( (string) $r['buyer_name'] ) . '<br><small>' . esc_html( (string) $r['buyer_email'] ) . '</small>' . ( $r['recipient'] ? '<br><small>' . sprintf( esc_html__( 'for: %s', 'rezervacie' ), esc_html( $r['recipient'] ) ) . '</small>' : '' ),
				),
				'price'    => array( __( 'Price', 'rezervacie' ), fn( $r ) => esc_html( Settings::money( (float) $r['price'] - (float) $r['discount'] ) ) . ( $r['coupon_code'] ? '<br><small>' . esc_html( $r['coupon_code'] ) . '</small>' : '' ) ),
				'valid_to' => array( __( 'Valid to', 'rezervacie' ), fn( $r ) => esc_html( Vouchers::date( $r['valid_to'] ) ) ),
				'status'   => array( __( 'Status', 'rezervacie' ), fn( $r ) => '<span class="rzv-badge rzv-badge--v-' . esc_attr( $r['status'] ) . '">' . esc_html( Vouchers::statuses()[ $r['status'] ] ?? $r['status'] ) . '</span>' ),
			),
			'row_actions' => function ( $r ) {
				$a   = '';
				$act = fn( $op, $label, $confirm = '' ) => '<a class="button button-small"' . ( $confirm ? ' onclick="return confirm(\'' . esc_js( $confirm ) . '\')"' : '' ) . ' href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rzv_voucher_action&do=' . $op . '&id=' . $r['id'] ), 'rzv_voucher_' . $r['id'] ) ) . '">' . esc_html( $label ) . '</a> ';
				if ( 'unpaid' === $r['status'] ) {
					$a .= $act( 'paid', __( 'Paid', 'rezervacie' ), __( 'Mark as paid and send to the customer?', 'rezervacie' ) );
				}
				if ( 'active' === $r['status'] && $r['buyer_email'] ) {
					$a .= $act( 'send', __( 'Send email', 'rezervacie' ) );
				}
				$a .= '<a class="button button-small" target="_blank" href="' . esc_url( Vouchers::url( $r ) ) . '">' . esc_html__( 'View', 'rezervacie' ) . '</a> ';
				return $a;
			},
			'fields'      => array(
				array(
					'key'      => 'type_id',
					'label'    => __( 'From the offer', 'rezervacie' ),
					'type'     => 'select',
					'nullable' => true,
					'options'  => fn() => self::opts( 'voucher_types' ),
					'help'     => __( 'For a new voucher, fills in the kind, value, service and validity.', 'rezervacie' ),
				),
				array(
					'key'   => 'code',
					'label' => __( 'Code', 'rezervacie' ),
					'help'  => __( 'Empty = generated automatically.', 'rezervacie' ),
				),
				array(
					'key'   => 'name',
					'label' => __( 'Name', 'rezervacie' ),
				),
				array(
					'key'     => 'kind',
					'label'   => __( 'Kind', 'rezervacie' ),
					'type'    => 'select',
					'options' => Vouchers::kinds(),
				),
				array(
					'key'      => 'service_id',
					'label'    => __( 'Service', 'rezervacie' ),
					'type'     => 'select',
					'nullable' => true,
					'options'  => fn() => self::opts( 'services' ),
				),
				array(
					'key'     => 'initial_value',
					'label'   => __( 'Value', 'rezervacie' ),
					'type'    => 'money',
					'default' => 0,
				),
				array(
					'key'     => 'balance',
					'label'   => __( 'Balance', 'rezervacie' ),
					'type'    => 'money',
					'default' => 0,
					'help'    => __( 'Value voucher.', 'rezervacie' ),
				),
				array(
					'key'     => 'entries_total',
					'label'   => __( 'Total entries', 'rezervacie' ),
					'type'    => 'number',
					'default' => 0,
					'min'     => 0,
				),
				array(
					'key'     => 'entries_left',
					'label'   => __( 'Entries remaining', 'rezervacie' ),
					'type'    => 'number',
					'default' => 0,
					'min'     => 0,
				),
				array(
					'key'     => 'price',
					'label'   => __( 'Sale price', 'rezervacie' ),
					'type'    => 'money',
					'default' => 0,
				),
				array(
					'key'   => 'valid_to',
					'label' => __( 'Valid to', 'rezervacie' ),
					'type'  => 'date',
				),
				array(
					'key'     => 'status',
					'label'   => __( 'Status', 'rezervacie' ),
					'type'    => 'select',
					'options' => Vouchers::statuses(),
					'default' => 'active',
				),
				array(
					'key'   => 'buyer_name',
					'label' => __( 'Buyer', 'rezervacie' ),
				),
				array(
					'key'   => 'buyer_email',
					'label' => __( 'Buyer email', 'rezervacie' ),
					'type'  => 'email',
				),
				array(
					'key'   => 'buyer_phone',
					'label' => __( 'Phone', 'rezervacie' ),
					'type'  => 'tel',
				),
				array(
					'key'   => 'recipient',
					'label' => __( 'For whom', 'rezervacie' ),
				),
				array(
					'key'   => 'message',
					'label' => __( 'Dedication', 'rezervacie' ),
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
					$data['name'] = $data['name'] ?: __( 'Gift voucher', 'rezervacie' );
				}
				if ( '' === $data['code'] ) {
					return new \WP_Error( 'rzv', __( 'Enter a code.', 'rezervacie' ) );
				}
				$dup = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE code = %s AND id <> %d', Db::t( 'vouchers' ), $data['code'], $id ) )
						?: $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE code = %s', Db::t( 'coupons' ), $data['code'] ) );
				if ( $dup ) {
					return new \WP_Error( 'rzv', __( 'Code already exists.', 'rezervacie' ) );
				}
				if ( 'value' !== $data['kind'] && empty( $data['service_id'] ) ) {
					return new \WP_Error( 'rzv', __( 'Select a service.', 'rezervacie' ) );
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
		$h    = '<h3>' . esc_html__( 'Usage', 'rezervacie' ) . '</h3>';
		if ( ! $uses ) {
			$h .= '<p>' . esc_html__( 'Not used yet.', 'rezervacie' ) . '</p>';
		} else {
			$h .= '<table class="widefat striped" style="max-width:640px"><tbody>';
			foreach ( $uses as $u ) {
				$link = $u['booking_id'] ? ' <a href="' . esc_url( admin_url( 'admin.php?page=rzv-bookings&edit=' . $u['booking_id'] ) ) . '">#' . (int) $u['booking_id'] . '</a>' : '';
				$h   .= '<tr><td>' . esc_html( Mailer::date( $u['created_at'] ) ) . '</td><td>' . esc_html( $u['note'] ) . $link . '</td><td>'
					/* translators: %d: number of entries used */
					. esc_html( (float) $u['amount'] > 0 ? Settings::money( $u['amount'] ) : '' ) . ( (int) $u['entries'] ? ' ' . sprintf( _n( '%d entry', '%d entries', (int) $u['entries'], 'rezervacie' ), (int) $u['entries'] ) : '' ) . '</td></tr>';
			}
			$h .= '</tbody></table>';
		}
		if ( $pays ) {
			$h .= '<h3>' . esc_html__( 'Payments', 'rezervacie' ) . '</h3><ul>';
			foreach ( $pays as $p ) {
				$h .= '<li>' . esc_html(
					Mailer::date( $p['created_at'] ) . ' – ' . Settings::money( $p['amount'] ) . ' – ' . ( Payments::methods()[ $p['method'] ] ?? $p['method'] ) . ' – ' . ( Payments::statuses()[ $p['status'] ] ?? $p['status'] ) .
					/* translators: %s: payment reference number */
					' ' . sprintf( __( '(ref. %s)', 'rezervacie' ), $p['reference'] )
				) . '</li>';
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
			wp_die( esc_html__( 'Insufficient permissions.', 'rezervacie' ) );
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
			wp_die( esc_html__( 'Insufficient permissions.', 'rezervacie' ) );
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
		$status_filter = isset( Payments::statuses()[ $status ] ) ? $status : '';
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
		echo '<div class="wrap rzv-admin"><h1>' . esc_html__( 'Payments', 'rezervacie' ) . '</h1>';
		echo '<p>' . sprintf(
			/* translators: %s: total amount received this month, formatted as money */
			esc_html__( 'Received this month: %s', 'rezervacie' ),
			'<strong>' . esc_html( Settings::money( $sum ) ) . '</strong>'
		) . '</p>';
		echo '<ul class="subsubsub">';
		$links       = array(
			''          => __( 'All', 'rezervacie' ),
			'pending'   => __( 'Pending', 'rezervacie' ),
			'paid'      => __( 'Paid', 'rezervacie' ),
			'cancelled' => _x( 'Cancelled', 'payment status', 'rezervacie' ),
		);
		$i           = 0;
		$links_count = count( $links );
		foreach ( $links as $k => $l ) {
			echo '<li><a href="' . esc_url( admin_url( 'admin.php?page=rzv-payments' . ( $k ? '&status=' . $k : '' ) ) ) . '"' . ( $status === $k ? ' class="current"' : '' ) . '>' . esc_html( $l ) . '</a>' . ( ++$i < $links_count ? ' | ' : '' ) . '</li>';
		}
		echo '</ul><table class="widefat striped rzv-table"><thead><tr><th>' . esc_html__( 'Created', 'rezervacie' ) . '</th><th>' . esc_html__( 'For', 'rezervacie' ) . '</th><th>' . esc_html__( 'Amount', 'rezervacie' ) . '</th><th>' . esc_html__( 'Ref.', 'rezervacie' ) . '</th><th>' . esc_html__( 'Method', 'rezervacie' ) . '</th><th>' . esc_html__( 'Status', 'rezervacie' ) . '</th><th>' . esc_html__( 'Paid on', 'rezervacie' ) . '</th><th></th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="8">' . esc_html__( 'No payments.', 'rezervacie' ) . '</td></tr>';
		}
		foreach ( $rows as $p ) {
			if ( $p['booking_id'] ) {
				$what = '<a href="' . esc_url( admin_url( 'admin.php?page=rzv-bookings&edit=' . $p['booking_id'] ) ) . '">' . sprintf(
					/* translators: %d: booking ID */
					esc_html__( 'Booking #%d', 'rezervacie' ),
					(int) $p['booking_id']
				) . '</a><br><small>'
					. esc_html( trim( (string) $p['customer'] ) . ' · ' . $p['service_name'] . ' · ' . ( $p['start_at'] ? Mailer::date( $p['start_at'] ) : '' ) ) . '</small>';
			} else {
				$what = '<a href="' . esc_url( admin_url( 'admin.php?page=rzv-vouchers&edit=' . $p['voucher_id'] ) ) . '">' . sprintf(
					/* translators: %s: voucher code */
					esc_html__( 'Voucher %s', 'rezervacie' ),
					esc_html( (string) $p['voucher_code'] )
				) . '</a><br><small>' . esc_html( (string) $p['buyer_name'] ) . '</small>';
			}
			$action = 'pending' === $p['status']
				? '<a class="button button-small" onclick="return confirm(\'' . esc_js( __( 'Mark payment as received?', 'rezervacie' ) ) . '\')" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rzv_payment_paid&id=' . $p['id'] ), 'rzv_payment_' . $p['id'] ) ) . '">' . esc_html__( 'Received', 'rezervacie' ) . '</a>'
				: '';
			printf(
				'<tr><td>%s</td><td>%s</td><td><strong>%s</strong></td><td>%s</td><td>%s</td><td><span class="rzv-badge rzv-badge--p-%s">%s</span></td><td>%s</td><td>%s</td></tr>',
				esc_html( Mailer::date( $p['created_at'] ) ),
				$what, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- zostavené len z esc_url/esc_html/(int).
				esc_html( Settings::money( $p['amount'] ) ),
				esc_html( (string) $p['reference'] ),
				esc_html( Payments::methods()[ $p['method'] ] ?? $p['method'] ),
				esc_attr( $p['status'] ),
				esc_html( Payments::statuses()[ $p['status'] ] ?? $p['status'] ),
				esc_html( $p['paid_at'] ? Mailer::date( $p['paid_at'] ) : '—' ),
				$action // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- zostavené len z esc_url/wp_nonce_url.
			);
		}
		echo '</tbody></table></div>';
	}
}
