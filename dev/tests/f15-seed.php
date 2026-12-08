<?php
/**
 * - F8d: pevné dáta obrazoviek zľavových kódov, poukážok a platieb na porovnanie v prehliadači (wp eval-file).
 * - Režim seed vloží 3 zľavové kódy, 2 druhy poukážok, 4 poukážky, 2 čerpania a 3 platby a vypíše ich ID.
 * - Režim seed uloží ID do voľby rzv_f15_seed, aby ich režim unseed vedel zmazať.
 * - Režim render vypíše JSON so starým HTML zoznamov, hľadania, formulárov a stránky platieb.
 * - Režim render nahradí nonce textom NONCE.
 * - Režim unseed zmaže presne vložené riadky a voľbu rzv_f15_seed.
 * - Spustenie: wp eval-file /dev-scripts/tests/f15-seed.php seed|render|unseed.
 *
 * @package Rezervacie
 */

// phpcs:ignoreFile -- testovací skript pre wp eval-file.

wp_set_current_user( 1 );
global $wpdb;
$mode = $args[0] ?? '';
$tbl  = fn( string $t ): string => $wpdb->prefix . 'rzv_' . $t;
$seed = get_option( 'rzv_f15_seed', array() );

if ( 'seed' === $mode ) {
	if ( $seed ) {
		echo "Dáta už sú vložené (najprv unseed):\n" . wp_json_encode( $seed, JSON_PRETTY_PRINT ) . "\n";
		return;
	}
	$services = array_map( 'intval', $wpdb->get_col( 'SELECT id FROM ' . $tbl( 'services' ) . " WHERE kind = 'service' ORDER BY id LIMIT 2" ) );
	$ins      = function ( string $t, array $row ) use ( $wpdb, $tbl ): int {
		$wpdb->insert( $tbl( $t ), $row );
		return (int) $wpdb->insert_id;
	};
	$now      = current_time( 'mysql' );
	$ids      = array();
	$ids['coupons'][] = $ins(
		'coupons',
		array(
			'code'         => 'F15-LETO',
			'note'         => 'Letná akcia',
			'type'         => 'percent',
			'value'        => 15,
			'scope'        => 'all',
			'valid_from'   => '2026-06-01',
			'valid_to'     => '2026-08-31',
			'max_uses'     => 100,
			'uses'         => 3,
			'per_customer' => 1,
			'min_amount'   => 20,
			'active'       => 1,
			'created_at'   => $now,
		)
	);
	$ids['coupons'][] = $ins(
		'coupons',
		array(
			'code'       => 'F15-PEVNA',
			'type'       => 'fixed',
			'value'      => 5,
			'scope'      => 'vouchers',
			'active'     => 0,
			'created_at' => $now,
		)
	);
	$ids['coupons'][] = $ins(
		'coupons',
		array(
			'code'       => 'F15-SLUZBY',
			'note'       => 'Len vybrané služby',
			'type'       => 'percent',
			'value'      => 10,
			'scope'      => 'bookings',
			'active'     => 1,
			'created_at' => $now,
		)
	);
	foreach ( $services as $sid ) {
		$wpdb->insert(
			$tbl( 'coupon_service' ),
			array(
				'coupon_id'  => $ids['coupons'][2],
				'service_id' => $sid,
			)
		);
	}
	$ids['voucher_types'][] = $ins(
		'voucher_types',
		array(
			'name'          => 'F15 Poukážka 30 €',
			'description'   => 'Hodnotová poukážka',
			'kind'          => 'value',
			'value'         => 30,
			'price'         => 30,
			'validity_days' => 180,
			'color'         => '#2271b1',
			'priority'      => 2,
		)
	);
	$ids['voucher_types'][] = $ins(
		'voucher_types',
		array(
			'name'          => 'F15 Permanentka 5×',
			'kind'          => 'pass',
			'service_id'    => $services[0] ?? null,
			'entries'       => 5,
			'price'         => 100,
			'validity_days' => 365,
			'sell_online'   => 0,
		)
	);
	$voucher = function ( array $row ) use ( $ins, $now ): int {
		return $ins(
			'vouchers',
			$row + array(
				'token'      => wp_generate_password( 32, false ),
				'source'     => 'admin',
				'created_at' => $now,
			)
		);
	};
	$ids['vouchers'][] = $voucher(
		array(
			'code'          => 'F15-AKTIVNA',
			'type_id'       => $ids['voucher_types'][0],
			'kind'          => 'value',
			'name'          => 'F15 Poukážka 30 €',
			'initial_value' => 30,
			'balance'       => 17.5,
			'price'         => 30,
			'buyer_name'    => 'Peter Testovací',
			'buyer_email'   => 'peter.f15@example.com',
			'recipient'     => 'Mama',
			'message'       => 'Všetko najlepšie',
			'status'        => 'active',
			'valid_to'      => '2027-06-30',
			'activated_at'  => $now,
		)
	);
	$ids['vouchers'][] = $voucher(
		array(
			'code'          => 'F15-NEZAPLATENA',
			'type_id'       => $ids['voucher_types'][1],
			'kind'          => 'pass',
			'name'          => 'F15 Permanentka 5×',
			'service_id'    => $services[0] ?? null,
			'initial_value' => 100,
			'entries_total' => 5,
			'entries_left'  => 5,
			'price'         => 100,
			'buyer_name'    => 'Anna Testovacia',
			'buyer_email'   => 'anna.f15@example.com',
			'status'        => 'unpaid',
		)
	);
	$ids['vouchers'][] = $voucher(
		array(
			'code'          => 'F15-VYCERPANA',
			'kind'          => 'service',
			'name'          => 'F15 Na službu',
			'service_id'    => $services[1] ?? ( $services[0] ?? null ),
			'initial_value' => 40,
			'entries_total' => 1,
			'entries_left'  => 0,
			'price'         => 40,
			'discount'      => 4,
			'coupon_code'   => 'F15-PEVNA',
			'status'        => 'used',
			'valid_to'      => '2026-12-31',
		)
	);
	$ids['vouchers'][] = $voucher(
		array(
			'code'          => 'F15-EXPIROVANA',
			'kind'          => 'value',
			'name'          => 'F15 Stará',
			'initial_value' => 20,
			'balance'       => 20,
			'price'         => 20,
			'status'        => 'expired',
			'valid_to'      => '2025-12-31',
		)
	);
	$ids['voucher_uses'][] = $ins(
		'voucher_uses',
		array(
			'voucher_id' => $ids['vouchers'][0],
			'amount'     => 12.5,
			'note'       => 'F15 čerpanie',
			'created_at' => $now,
		)
	);
	$ids['voucher_uses'][] = $ins(
		'voucher_uses',
		array(
			'voucher_id' => $ids['vouchers'][2],
			'entries'    => 1,
			'note'       => 'F15 vstup',
			'created_at' => $now,
		)
	);
	$ids['payments'][] = $ins(
		'payments',
		array(
			'voucher_id' => $ids['vouchers'][0],
			'method'     => 'cash',
			'amount'     => 30,
			'status'     => 'paid',
			'reference'  => 'F15-1',
			'created_at' => $now,
			'paid_at'    => $now,
		)
	);
	$ids['payments'][] = $ins(
		'payments',
		array(
			'voucher_id' => $ids['vouchers'][0],
			'method'     => 'transfer',
			'amount'     => 5,
			'status'     => 'cancelled',
			'reference'  => 'F15-2',
			'created_at' => $now,
		)
	);
	$ids['payments'][] = $ins(
		'payments',
		array(
			'voucher_id' => $ids['vouchers'][1],
			'method'     => 'transfer',
			'amount'     => 100,
			'status'     => 'pending',
			'reference'  => 'F15-3',
			'created_at' => $now,
		)
	);
	update_option( 'rzv_f15_seed', $ids, false );
	echo wp_json_encode( $ids, JSON_PRETTY_PRINT ) . "\n";
	return;
}

if ( 'unseed' === $mode ) {
	foreach ( array( 'payments', 'voucher_uses', 'vouchers', 'voucher_types', 'coupons' ) as $t ) {
		foreach ( $seed[ $t ] ?? array() as $id ) {
			$wpdb->delete( $tbl( $t ), array( 'id' => (int) $id ) );
			if ( 'coupons' === $t ) {
				$wpdb->delete( $tbl( 'coupon_service' ), array( 'coupon_id' => (int) $id ) );
			}
		}
	}
	delete_option( 'rzv_f15_seed' );
	echo "Zmazané:\n" . wp_json_encode( $seed, JSON_PRETTY_PRINT ) . "\n";
	return;
}

if ( 'render' === $mode ) {
	$render = function ( callable $cb, array $get ): string {
		$_GET     = $get;
		$_REQUEST = $get;
		ob_start();
		$cb();
		$h        = (string) ob_get_clean();
		$_GET     = array();
		$_REQUEST = array();
		$h        = (string) preg_replace( '/(_wpnonce(?:=|&#038;|"\s+value="))[a-f0-9]{10}/', '$1NONCE', $h );
		return (string) preg_replace( '/name="_wpnonce" value="[a-f0-9]{10}"/', 'name="_wpnonce" value="NONCE"', $h );
	};
	$cruds  = Rezervacie\Admin\Admin::cruds();
	$out    = array();
	$table  = array(
		'rzv-coupons'       => 'coupons',
		'rzv-voucher-types' => 'voucher_types',
		'rzv-vouchers'      => 'vouchers',
	);
	$search = array(
		'rzv-coupons'       => 'F15',
		'rzv-voucher-types' => 'F15',
		'rzv-vouchers'      => 'testovac',
	);
	foreach ( $table as $slug => $t ) {
		if ( ! isset( $cruds[ $slug ] ) ) {
			$out[ $slug ] = 'Obrazovka nie je v starom PHP Crud.';
			continue;
		}
		$c                              = array( $cruds[ $slug ], 'render' );
		$out[ $slug . ' list' ]         = $render( $c, array( 'page' => $slug ) );
		$out[ $slug . ' list s=' . $search[ $slug ] ] = $render( $c, array( 'page' => $slug, 's' => $search[ $slug ] ) );
		$out[ $slug . ' new' ]          = $render( $c, array( 'page' => $slug, 'new' => '1' ) );
		foreach ( $seed[ $t ] ?? array() as $id ) {
			$out[ $slug . ' edit ' . $id ] = $render( $c, array( 'page' => $slug, 'edit' => (string) $id ) );
		}
	}
	foreach ( array( '', 'pending', 'paid', 'cancelled' ) as $st ) {
		$out[ 'rzv-payments status=' . $st ] = $render(
			array( Rezervacie\Admin\Commerce::class, 'render_payments' ),
			array( 'page' => 'rzv-payments' ) + ( '' === $st ? array() : array( 'status' => $st ) )
		);
	}
	echo wp_json_encode( array( 'seed' => $seed, 'html' => $out ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
	return;
}

echo "Použitie: wp eval-file f15-seed.php seed|render|unseed\n";
