<?php
/**
 * - F8f: pevné dáta ostatných obrazoviek CRUD na porovnanie v prehliadači (wp eval-file).
 * - Režim seed vloží kategórie, služby, prenájom, miestnosti, doplnky, otázky, pracovníkov, štítky, zákazníkov, rezervácie a blokované časy.
 * - Režim seed vkladá riadky priamo do tabuliek, takže Catalog::saved ani Skills::rebuild nezmenia cudzie väzby.
 * - Režim seed uloží ID do voľby rzv_f17_seed, aby ich režim unseed vedel zmazať.
 * - Režim render vypíše JSON so starým HTML zoznamov, hľadania, nových a upravovaných záznamov každej obrazovky.
 * - Režim render nahradí nonce textom NONCE.
 * - Režim unseed zmaže presne vložené riadky, ich väzby, pravidlá pracovníkov a voľbu rzv_f17_seed.
 * - Spustenie: wp eval-file /dev-scripts/tests/f17-seed.php seed|render|unseed.
 *
 * @package Rezervacie
 */

// phpcs:ignoreFile -- testovací skript pre wp eval-file.

wp_set_current_user( 1 );
global $wpdb;
$mode = $args[0] ?? '';
$tbl  = fn( string $t ): string => $wpdb->prefix . 'rzv_' . $t;
$seed = get_option( 'rzv_f17_seed', array() );

// Obrazovka => kľúč ID v seed a hľadaný text (prázdny = obrazovka bez hľadania).
$screens = array(
	'rzv-services'   => array( 'services', 'F17' ),
	'rzv-categories' => array( 'categories', '' ),
	'rzv-workers'    => array( 'workers', 'f17' ),
	'rzv-addons'     => array( 'addons', '' ),
	'rzv-resources'  => array( 'resources', '' ),
	'rzv-fields'     => array( 'fields', '' ),
	'rzv-blocked'    => array( 'blocked', '' ),
	'rzv-customers'  => array( 'customers', 'f17' ),
	'rzv-tags'       => array( 'tags', '' ),
	'rzv-rentals'    => array( 'rentals', 'F17' ),
);
// Väzby: tabuľka => [kľúč, skupina ID v seed, druhý kľúč, skupiny ID v seed].
$pivots = array(
	'service_worker'   => array( 'service_id', array( 'services', 'rentals' ), 'worker_id', array( 'workers' ) ),
	'service_addon'    => array( 'service_id', array( 'services', 'rentals' ), 'addon_id', array( 'addons' ) ),
	'service_resource' => array( 'service_id', array( 'services', 'rentals' ), 'resource_id', array( 'resources' ) ),
	'service_field'    => array( 'service_id', array( 'services', 'rentals' ), 'field_id', array( 'fields' ) ),
	'customer_tag'     => array( 'customer_id', array( 'customers' ), 'tag_id', array( 'tags' ) ),
);

if ( 'seed' === $mode ) {
	if ( $seed ) {
		echo "Dáta už sú vložené (najprv unseed):\n" . wp_json_encode( $seed, JSON_PRETTY_PRINT ) . "\n";
		return;
	}
	$ins  = function ( string $t, array $row ) use ( $wpdb, $tbl ): int {
		$wpdb->insert( $tbl( $t ), $row );
		return (int) $wpdb->insert_id;
	};
	$link = function ( string $p, int $a, int $b ) use ( $wpdb, $tbl, $pivots ) {
		$wpdb->insert(
			$tbl( $p ),
			array(
				$pivots[ $p ][0] => $a,
				$pivots[ $p ][2] => $b,
			)
		);
	};
	$now  = current_time( 'mysql' );
	$ids  = array();

	$ids['categories'][] = $ins( 'categories', array( 'name' => 'F17 Masáže', 'description' => 'Masáže tela', 'priority' => 3, 'visible' => 1 ) );
	$ids['categories'][] = $ins( 'categories', array( 'name' => 'F17 Športové', 'parent_id' => $ids['categories'][0], 'priority' => 1, 'visible' => 1 ) );
	$ids['categories'][] = $ins( 'categories', array( 'name' => 'F17 Skrytá', 'priority' => 0, 'visible' => 0 ) );
	[ $K1, $K2, $K3 ]    = $ids['categories'];

	$ids['resources'][] = $ins( 'resources', array( 'name' => 'F17 Laser', 'quantity' => 1, 'active' => 1 ) );
	$ids['resources'][] = $ins( 'resources', array( 'name' => 'F17 Salónik', 'quantity' => 2, 'active' => 0 ) );
	[ $R1, $R2 ]        = $ids['resources'];

	$ids['addons'][] = $ins( 'addons', array( 'name' => 'F17 Aróma', 'description' => 'Vonný olej', 'applies' => 'selected', 'duration' => 10, 'price' => 5, 'priority' => 2, 'active' => 1 ) );
	$ids['addons'][] = $ins( 'addons', array( 'name' => 'F17 Všade', 'applies' => 'all', 'duration' => 0, 'price' => 2.5, 'priority' => 1, 'active' => 0 ) );
	$ids['addons'][] = $ins( 'addons', array( 'name' => 'F17 Z cenníka', 'applies' => 'service', 'duration' => 15, 'price' => 8, 'priority' => 0, 'active' => 1, 'cennik_id' => 8, 'price_text' => '8 €' ) );
	[ $A1, $A2, $A3 ] = $ids['addons'];

	$ids['fields'][] = $ins( 'fields', array( 'label' => 'F17 Ste tehotná?', 'type' => 'yesno', 'required' => 1, 'applies' => 'selected', 'all_services' => 0, 'expect' => 'Nie', 'fail_message' => 'Zavolajte nám.', 'active' => 1, 'priority' => 2, 'help' => 'Kvôli bezpečnosti' ) );
	$ids['fields'][] = $ins( 'fields', array( 'label' => 'F17 Farba', 'type' => 'select', 'options' => "Červená\nModrá", 'applies' => 'all', 'all_services' => 1, 'active' => 1, 'priority' => 1 ) );
	$ids['fields'][] = $ins( 'fields', array( 'label' => 'F17 Súhlas', 'type' => 'confirm', 'applies' => 'rental', 'all_services' => 1, 'active' => 0, 'priority' => 0 ) );
	[ $F1, $F2, $F3 ] = $ids['fields'];

	$hours            = array(
		'custom' => true,
		'days'   => array(
			1 => array( 'open' => true, 'intervals' => array( array( '08:00', '12:00' ), array( '13:00', '16:00' ) ) ),
			3 => array( 'open' => true, 'intervals' => array( array( '10:00', '18:00' ) ) ),
			6 => array( 'open' => false, 'intervals' => array() ),
		),
	);
	$ids['workers'][] = $ins( 'workers', array( 'name' => 'F17 Eva Krásna', 'email' => 'eva.f17@example.com', 'phone' => '+421900111222', 'description' => 'Masérka', 'photo' => 'https://example.com/eva.jpg', 'skill_mode' => 'manual', 'hours' => wp_json_encode( $hours ), 'color' => '#336699', 'notify' => 1, 'visible' => 1, 'active' => 1, 'priority' => 2 ) );
	$ids['workers'][] = $ins( 'workers', array( 'name' => 'F17 Ján Nový', 'email' => 'jan.f17@example.com', 'skill_mode' => 'allow', 'hours' => '', 'notify' => 0, 'visible' => 0, 'active' => 1, 'priority' => 1 ) );
	[ $W1, $W2 ]      = $ids['workers'];
	$wpdb->insert( $tbl( 'worker_rules' ), array( 'worker_id' => $W2, 'kind' => 'cat', 'ref_id' => $K1 ) );

	$ids['services'][] = $ins( 'services', array( 'name' => 'F17 Masáž chrbta', 'kind' => 'service', 'category_id' => $K1, 'description' => 'Uvoľňujúca', 'duration' => 60, 'buffer_before' => 5, 'buffer_after' => 10, 'price' => 40, 'deposit' => 10, 'capacity' => 1, 'auto_confirm' => 1, 'visible' => 1, 'active' => 1, 'priority' => 3, 'color' => '#aa0000', 'cennik_id' => 7, 'price_text' => '40 €' ) );
	$ids['services'][] = $ins( 'services', array( 'name' => 'F17 Športová masáž', 'kind' => 'service', 'category_id' => $K2, 'duration' => 0, 'price' => 35, 'price_from' => 1, 'capacity' => 3, 'auto_confirm' => 0, 'visible' => 1, 'active' => 0, 'priority' => 1 ) );
	[ $S1, $S2 ]       = $ids['services'];
	$ids['rentals'][]  = $ins( 'services', array( 'name' => 'F17 Prenájom salónika', 'kind' => 'rental', 'category_id' => $K3, 'duration' => 120, 'buffer_before' => 15, 'buffer_after' => 30, 'price' => 50, 'deposit' => 10, 'capacity' => 1, 'auto_confirm' => 1, 'visible' => 1, 'active' => 1, 'priority' => 1 ) );
	$ids['rentals'][]  = $ins( 'services', array( 'name' => 'F17 Prenájom bez položky', 'kind' => 'rental', 'duration' => 60, 'price' => 0, 'capacity' => 1, 'auto_confirm' => 0, 'visible' => 0, 'active' => 1, 'priority' => 0 ) );
	[ $S3 ]            = $ids['rentals'];
	foreach ( array( array( $S1, $W1 ), array( $S1, $W2 ), array( $S2, $W1 ) ) as [ $a, $b ] ) {
		$link( 'service_worker', $a, $b );
	}
	$link( 'service_addon', $S1, $A1 );
	$link( 'service_addon', $S3, $A1 );
	$link( 'service_resource', $S1, $R1 );
	$link( 'service_resource', $S3, $R2 );
	$link( 'service_field', $S1, $F1 );

	$ids['tags'][] = $ins( 'tags', array( 'name' => 'F17 VIP', 'color' => '#ffcc00', 'alert' => 0, 'note' => 'Stály klient', 'priority' => 5 ) );
	$ids['tags'][] = $ins( 'tags', array( 'name' => 'F17 Alergia', 'color' => '', 'alert' => 1, 'note' => 'Pozor na oleje', 'priority' => 1 ) );
	[ $T1, $T2 ]   = $ids['tags'];

	$ids['customers'][] = $ins( 'customers', array( 'first_name' => 'F17 Jana', 'last_name' => 'Nováková', 'email' => 'jana.f17@example.com', 'phone' => '+421905000111', 'note' => 'Stála zákazníčka', 'marketing' => 1, 'created_at' => $now ) );
	$ids['customers'][] = $ins( 'customers', array( 'first_name' => 'F17 Peter', 'last_name' => 'Blokovaný', 'email' => 'peter.f17@example.com', 'blocked' => 1, 'created_at' => $now ) );
	[ $C1, $C2 ]        = $ids['customers'];
	$link( 'customer_tag', $C1, $T1 );
	$link( 'customer_tag', $C1, $T2 );
	$link( 'customer_tag', $C2, $T2 );
	foreach ( array( array( 'completed', '2026-01-10 10:00:00' ), array( 'no_show', '2026-02-10 10:00:00' ) ) as $i => [ $st, $at ] ) {
		$ids['bookings'][] = $ins(
			'bookings',
			array(
				'token'       => 'f17seed' . $i . wp_generate_password( 12, false ),
				'customer_id' => $C1,
				'service_id'  => $S1,
				'worker_id'   => $W1,
				'start_at'    => $at,
				'end_at'      => substr( $at, 0, 11 ) . '11:00:00',
				'status'      => $st,
				'price'       => 40,
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
	}

	$ids['blocked'][] = $ins( 'blocked', array( 'start_at' => '2099-01-01 08:00:00', 'end_at' => '2099-01-10 18:00:00', 'note' => 'F17 Dovolenka' ) );
	$ids['blocked'][] = $ins( 'blocked', array( 'worker_id' => $W1, 'resource_id' => $R1, 'start_at' => '2099-02-01 12:00:00', 'end_at' => '2099-02-01 13:00:00', 'repeat_weekly' => 1, 'repeat_until' => '2099-06-30', 'note' => 'F17 Obed' ) );

	update_option( 'rzv_f17_seed', $ids, false );
	echo wp_json_encode( $ids, JSON_PRETTY_PRINT ) . "\n";
	return;
}

if ( 'unseed' === $mode ) {
	foreach ( $pivots as $p => [ $ka, $ga, $kb, $gb ] ) {
		foreach ( array( array( $ka, $ga ), array( $kb, $gb ) ) as [ $key, $groups ] ) {
			foreach ( $groups as $g ) {
				foreach ( $seed[ $g ] ?? array() as $id ) {
					$wpdb->delete( $tbl( $p ), array( $key => (int) $id ) );
				}
			}
		}
	}
	foreach ( $seed['workers'] ?? array() as $id ) {
		$wpdb->delete( $tbl( 'worker_rules' ), array( 'worker_id' => (int) $id ) );
	}
	$table = array(
		'rentals' => 'services',
	);
	foreach ( array( 'bookings', 'blocked', 'customers', 'tags', 'services', 'rentals', 'workers', 'fields', 'addons', 'resources', 'categories' ) as $g ) {
		foreach ( $seed[ $g ] ?? array() as $id ) {
			$wpdb->delete( $tbl( $table[ $g ] ?? $g ), array( 'id' => (int) $id ) );
		}
	}
	delete_option( 'rzv_f17_seed' );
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
	foreach ( $screens as $slug => [ $g, $q ] ) {
		if ( ! isset( $cruds[ $slug ] ) ) {
			$out[ $slug ] = 'Obrazovka nie je v starom PHP Crud.';
			continue;
		}
		$c                      = array( $cruds[ $slug ], 'render' );
		$out[ $slug . ' list' ] = $render( $c, array( 'page' => $slug ) );
		if ( '' !== $q ) {
			$out[ $slug . ' list s=' . $q ] = $render( $c, array( 'page' => $slug, 's' => $q ) );
		}
		$out[ $slug . ' new' ] = $render( $c, array( 'page' => $slug, 'new' => '1' ) );
		foreach ( $seed[ $g ] ?? array() as $id ) {
			$out[ $slug . ' edit ' . $id ] = $render( $c, array( 'page' => $slug, 'edit' => (string) $id ) );
		}
	}
	echo wp_json_encode( array( 'seed' => $seed, 'html' => $out ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
	return;
}

echo "Použitie: wp eval-file f17-seed.php seed|render|unseed\n";
