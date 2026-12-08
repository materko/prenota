<?php
/**
 * - F8g: pevné dáta zoznamov administrácie na porovnanie v prehliadači (wp eval-file).
 * - Režim seed vloží pracovníkov, služby, zákazníkov, rezervácie v rôznych stavoch a stavoch platby, čakateľov, hodnotenia a pripojenia kalendárov.
 * - Katalóg zo seed má viac nedostatkov, takže stránka Kontrola a bublina v menu majú obsah.
 * - Pripojenia kalendárov sú vypnuté, aby cron ani zmena rezervácie nevolali sieť.
 * - Heslá a tokeny pripojení sú skúšobné hodnoty zašifrované cez Secrets.
 * - Režim seed zapne čakaciu listinu a hodnotenia, uloží údaje aplikácie Google a pôvodné voľby si zapamätá.
 * - Režim seed uloží ID a pôvodné voľby do voľby rzv_f18_seed.
 * - Režim render vypíše JSON so starým HTML stránok rzv-bookings, rzv-waitlist, rzv-ratings, rzv-health a rzv-sync v rôznych stavoch.
 * - Režim render beží v transakcii s ROLLBACK, prepnutie nastavení a správy po akcii sa neuložia.
 * - Režim render nahradí nonce textom NONCE a dnešný dátum textom TODAY.
 * - Režim render odpovie na požiadavky HTTP pevným zoznamom kalendárov Google alebo chybou, sieť nevolá.
 * - Režim rest vypíše pre rovnaké stavy odpovede REST jadra, z ktorých stránky vykreslí admin-ui/lists.js a admin-ui/sync.js.
 * - Režim rest nahradí nonce a dnešný dátum v odpovediach rovnako ako režim render.
 * - Režim unseed zmaže presne vložené riadky a ich väzby a vráti pôvodné voľby.
 * - Spustenie: wp eval-file /dev-scripts/tests/f18-seed.php seed|render|rest|unseed.
 *
 * @package Rezervacie
 */

// phpcs:ignoreFile -- testovací skript pre wp eval-file.

wp_set_current_user( 1 );
global $wpdb;
require_once ABSPATH . 'wp-admin/includes/admin.php';
$mode = $args[0] ?? '';
$tbl  = fn( string $t ): string => $wpdb->prefix . 'rzv_' . $t;
$seed = get_option( 'rzv_f18_seed', array() );
$sync = Prenota\Core\Calendar\Sync\Manager::OPTION;

if ( 'seed' === $mode ) {
	if ( $seed ) {
		echo "Dáta už sú vložené (najprv unseed):\n" . wp_json_encode( $seed, JSON_PRETTY_PRINT ) . "\n";
		return;
	}
	$ins  = function ( string $t, array $row ) use ( $wpdb, $tbl ): int {
		$wpdb->insert( $tbl( $t ), $row );
		return (int) $wpdb->insert_id;
	};
	$link = function ( string $p, string $ka, int $a, string $kb, int $b ) use ( $wpdb, $tbl ) {
		$wpdb->insert(
			$tbl( $p ),
			array(
				$ka => $a,
				$kb => $b,
			)
		);
	};
	$ids  = array(
		'options' => array(
			'rzv_settings' => get_option( 'rzv_settings', null ),
			$sync          => get_option( $sync, null ),
		),
	);

	/* Voľby: čakacia listina, hodnotenia a aplikácia Google. */
	$settings                    = (array) get_option( 'rzv_settings', array() );
	$settings['waitlist']        = 1;
	$settings['ratings_enabled'] = 1;
	update_option( 'rzv_settings', $settings );
	$opt                         = (array) get_option( $sync, array() );
	$opt['google_client_id']     = 'f18-client.apps.googleusercontent.com';
	$opt['google_client_secret'] = Rezervacie\Sync\Secrets::encrypt( 'f18-dummy-secret' );
	update_option( $sync, $opt );

	/* Katalóg s nedostatkami pre stránku Kontrola. */
	$hours               = wp_json_encode( array( 'custom' => false ) );
	$ids['categories'][] = $ins( 'categories', array( 'name' => 'F18 Masáže', 'priority' => 0, 'visible' => 1 ) );
	$ids['categories'][] = $ins( 'categories', array( 'name' => 'F18 Prázdna', 'priority' => 0, 'visible' => 1 ) );
	[ $K1 ]              = $ids['categories'];
	$ids['workers'][]    = $ins( 'workers', array( 'name' => 'F18 Eva Krásna', 'email' => 'eva.f18@example.com', 'skill_mode' => 'manual', 'hours' => $hours, 'active' => 1, 'visible' => 1, 'priority' => 0 ) );
	$ids['workers'][]    = $ins( 'workers', array( 'name' => 'F18 Ján Nový', 'email' => 'jan.f18@example.com', 'skill_mode' => 'manual', 'hours' => $hours, 'active' => 1, 'visible' => 1, 'priority' => 0 ) );
	$ids['workers'][]    = $ins( 'workers', array( 'name' => 'F18 Nečinná', 'skill_mode' => 'manual', 'hours' => $hours, 'active' => 1, 'visible' => 1, 'priority' => 0 ) );
	$ids['workers'][]    = $ins( 'workers', array( 'name' => 'F18 Oto Neaktívny', 'skill_mode' => 'manual', 'hours' => $hours, 'active' => 0, 'priority' => 0 ) );
	[ $W1, $W2, , $W4 ]  = $ids['workers'];
	$svc                 = fn( array $r ) => $ins( 'services', $r + array( 'kind' => 'service', 'category_id' => $K1, 'duration' => 60, 'price' => 40, 'active' => 1, 'visible' => 1, 'priority' => 0, 'capacity' => 1 ) );
	$ids['services'][]   = $svc( array( 'name' => 'F18 Masáž chrbta' ) );
	$ids['services'][]   = $svc( array( 'name' => 'F18 Pleťové ošetrenie', 'duration' => 45, 'price' => 30 ) );
	$ids['services'][]   = $svc( array( 'name' => 'F18 Bez trvania', 'duration' => 0 ) );
	$ids['services'][]   = $svc( array( 'name' => 'F18 Nula eur', 'price' => 0 ) );
	$ids['services'][]   = $svc( array( 'name' => 'F18 Prenájom bez miestnosti', 'kind' => 'rental', 'duration' => 120, 'price' => 50 ) );
	[ $S1, $S2, $S3, $S4 ] = $ids['services'];
	foreach ( array( array( $S1, $W1 ), array( $S1, $W2 ), array( $S2, $W2 ), array( $S3, $W1 ), array( $S4, $W4 ) ) as [ $a, $b ] ) {
		$link( 'service_worker', 'service_id', $a, 'worker_id', $b );
	}
	$ids['addons'][] = $ins( 'addons', array( 'name' => 'F18 Nepriradený doplnok', 'applies' => 'selected', 'duration' => 5, 'price' => 2, 'active' => 1, 'priority' => 0 ) );
	$ids['fields'][] = $ins( 'fields', array( 'label' => 'F18 Výber s jednou možnosťou', 'type' => 'select', 'options' => 'Jedna', 'applies' => 'all', 'all_services' => 1, 'active' => 1, 'priority' => 0 ) );
	$ids['fields'][] = $ins( 'fields', array( 'label' => 'F18 Nepriradená otázka', 'type' => 'text', 'applies' => 'selected', 'all_services' => 0, 'active' => 1, 'priority' => 0 ) );

	/* Zákazníci a rezervácie. */
	$ids['customers'][] = $ins( 'customers', array( 'first_name' => 'F18 Jana', 'last_name' => 'Nováková', 'email' => 'jana.f18@example.com', 'phone' => '+421905000111', 'created_at' => '2026-01-01 10:00:00' ) );
	$ids['customers'][] = $ins( 'customers', array( 'first_name' => 'F18 Peter', 'last_name' => 'Blokovaný', 'email' => 'peter.f18@example.com', 'phone' => '0905 111 222', 'blocked' => 1, 'created_at' => '2026-01-02 10:00:00' ) );
	$ids['customers'][] = $ins( 'customers', array( 'first_name' => 'F18 Zuzana', 'last_name' => 'Aková', 'phone' => '0905 222 333', 'created_at' => '2026-01-03 10:00:00' ) );
	[ $C1, $C2, $C3 ]   = $ids['customers'];
	$bk                 = function ( string $key, array $r ) use ( $ins, $C1, $S1, $W1 ): int {
		return $ins(
			'bookings',
			$r + array(
				'token'       => 'f18seed' . $key . wp_generate_password( 12, false ),
				'customer_id' => $C1,
				'service_id'  => $S1,
				'worker_id'   => $W1,
				'status'      => 'pending',
				'price'       => 40,
				'source'      => 'web',
				'created_at'  => '2026-01-05 09:15:00',
				'updated_at'  => '2026-01-05 09:15:00',
			)
		);
	};
	$ids['bookings'][] = $bk( 'b1', array( 'start_at' => '2099-03-02 09:00:00', 'end_at' => '2099-03-02 10:00:00', 'note' => 'Prosím ticho', 'addons' => wp_json_encode( array( array( 'id' => 1, 'name' => 'Aróma', 'price' => 5, 'duration' => 10 ) ) ), 'price' => 45 ) );
	$ids['bookings'][] = $bk( 'b2', array( 'customer_id' => $C2, 'service_id' => $S2, 'worker_id' => $W2, 'start_at' => '2099-03-03 10:00:00', 'end_at' => '2099-03-03 10:45:00', 'status' => 'confirmed', 'price' => 30, 'paid' => 10, 'source' => 'admin' ) );
	$ids['bookings'][] = $bk( 'b3', array( 'start_at' => '2099-03-04 11:00:00', 'end_at' => '2099-03-04 12:00:00', 'status' => 'confirmed', 'discount' => 4, 'coupon_code' => 'F18LETO', 'paid' => 36 ) );
	$ids['bookings'][] = $bk( 'b4', array( 'customer_id' => $C3, 'start_at' => '2099-03-05 12:00:00', 'end_at' => '2099-03-05 13:00:00', 'status' => 'awaiting_payment', 'price' => 50, 'voucher_amount' => 20 ) );
	$ids['bookings'][] = $bk( 'b5', array( 'customer_id' => $C3, 'start_at' => '2099-03-06 13:00:00', 'end_at' => '2099-03-06 14:00:00', 'status' => 'cancelled', 'price' => 0 ) );
	$ids['bookings'][] = $bk( 'b6', array( 'start_at' => '2020-05-04 09:00:00', 'end_at' => '2020-05-04 10:00:00', 'status' => 'pending' ) );
	$ids['bookings'][] = $bk( 'b7', array( 'customer_id' => $C2, 'worker_id' => $W2, 'start_at' => '2020-05-05 09:00:00', 'end_at' => '2020-05-05 10:00:00', 'status' => 'confirmed', 'paid' => 40 ) );
	$ids['bookings'][] = $bk( 'b8', array( 'start_at' => '2020-05-06 09:00:00', 'end_at' => '2020-05-06 10:00:00', 'status' => 'completed' ) );
	$ids['bookings'][] = $bk( 'b9', array( 'customer_id' => $C3, 'start_at' => '2020-05-07 09:00:00', 'end_at' => '2020-05-07 10:00:00', 'status' => 'no_show', 'source' => 'admin' ) );
	[ , , , , , $B6, $B7, $B8 ] = $ids['bookings'];

	/* Čakacia listina. */
	foreach (
		array(
			array( $C1, $S1, $W1, '2099-03-10', 'waiting' ),
			array( $C2, $S2, null, '2099-03-11', 'notified' ),
			array( $C3, $S1, $W2, '2099-03-11', 'expired' ),
			array( $C3, $S2, $W2, '2099-03-12', 'booked' ),
			array( $C1, $S1, $W1, '2020-01-01', 'waiting' ),
		) as $i => [ $c, $s, $w, $d, $st ]
	) {
		$ids['waitlist'][] = $ins( 'waitlist', array( 'customer_id' => $c, 'service_id' => $s, 'worker_id' => $w, 'date' => $d, 'status' => $st, 'created_at' => '2026-01-06 0' . $i . ':00:00' ) );
	}

	/* Hodnotenia. */
	$ids['ratings'][] = $ins( 'ratings', array( 'booking_id' => $B8, 'customer_id' => $C1, 'service_id' => $S1, 'worker_id' => $W1, 'stars' => 5, 'comment' => "Výborné!\nOdporúčam", 'status' => 'pending', 'created_at' => '2026-01-08 10:00:00' ) );
	$ids['ratings'][] = $ins( 'ratings', array( 'booking_id' => $B7, 'customer_id' => $C2, 'service_id' => $S1, 'worker_id' => $W2, 'stars' => 3, 'comment' => 'Dobré', 'status' => 'published', 'reply' => 'Ďakujeme', 'created_at' => '2026-01-08 11:00:00' ) );
	$ids['ratings'][] = $ins( 'ratings', array( 'booking_id' => $B6, 'customer_id' => $C1, 'service_id' => $S1, 'worker_id' => $W1, 'stars' => 2, 'comment' => '', 'status' => 'hidden', 'created_at' => '2026-01-08 12:00:00' ) );

	/* Pripojenia kalendárov (všetky vypnuté). */
	$cal                = function ( array $data ): int {
		return Rezervacie\Sync\Manager::save( 0, $data + array( 'worker_id' => 0, 'do_push' => true, 'do_pull' => true, 'pull_changes' => true, 'details' => true, 'active' => false ) );
	};
	$ids['calendars'][] = $cal(
		array(
			'name'     => 'F18 Outlook',
			'provider' => 'ics',
			'worker_id' => $W1,
			'do_push'  => false,
			'pull_changes' => false,
			'config'   => array( 'url' => 'https://feeds.f18.invalid/ok.ics' ),
		)
	);
	$ids['calendars'][] = $cal(
		array(
			'name'     => 'F18 Nextcloud',
			'provider' => 'caldav',
			'worker_id' => $W2,
			'details'  => false,
			'config'   => array(
				'url'     => 'https://dav.f18.invalid/acct/',
				'user'    => 'f18user',
				'pass'    => Rezervacie\Sync\Secrets::encrypt( 'f18-dummy-pass' ),
				'choices' => array(
					array(
						'url'  => 'https://dav.f18.invalid/cal/work/',
						'name' => 'F18 Práca',
					),
					array(
						'url'  => 'https://dav.f18.invalid/cal/home/',
						'name' => 'Domov & rodina',
					),
				),
			),
		)
	);
	$ids['calendars'][] = $cal(
		array(
			'name'     => 'F18 Google',
			'provider' => 'google',
			'config'   => array(
				'refresh_token' => Rezervacie\Sync\Secrets::encrypt( 'f18-dummy-refresh' ),
				'access_token'  => Rezervacie\Sync\Secrets::encrypt( 'f18-dummy-access' ),
				'expires'       => 4102444800,
				'calendar_id'   => 'team@group.calendar.google.com',
			),
		)
	);
	// Stav poslednej synchronizácie pre stĺpec zoznamu.
	$wpdb->update( $tbl( 'calendars' ), array( 'last_sync' => '2026-01-09 08:00:00' ), array( 'id' => $ids['calendars'][0] ) );
	$wpdb->update( $tbl( 'calendars' ), array( 'last_sync' => '2026-01-09 08:05:00', 'last_error' => 'Prihlásenie zlyhalo: HTTP 401 Unauthorized' ), array( 'id' => $ids['calendars'][1] ) );

	update_option( 'rzv_f18_seed', $ids, false );
	$show            = $ids;
	$show['options'] = array_keys( $ids['options'] );
	echo wp_json_encode( $show, JSON_PRETTY_PRINT ) . "\n";
	return;
}

if ( 'unseed' === $mode ) {
	if ( ! $seed ) {
		echo "Nič nie je vložené.\n";
		return;
	}
	foreach ( $seed['calendars'] ?? array() as $id ) {
		$wpdb->delete( $tbl( 'calendar_events' ), array( 'calendar_id' => (int) $id ) );
		$wpdb->delete( $tbl( 'blocked' ), array( 'calendar_id' => (int) $id ) );
	}
	foreach ( $seed['bookings'] ?? array() as $id ) {
		$wpdb->delete( $tbl( 'calendar_events' ), array( 'booking_id' => (int) $id ) );
		$wpdb->delete( $tbl( 'payments' ), array( 'booking_id' => (int) $id ) );
	}
	foreach ( $seed['services'] ?? array() as $id ) {
		foreach ( array( 'service_worker', 'service_addon', 'service_resource', 'service_field' ) as $p ) {
			$wpdb->delete( $tbl( $p ), array( 'service_id' => (int) $id ) );
		}
	}
	foreach ( $seed['workers'] ?? array() as $id ) {
		$wpdb->delete( $tbl( 'service_worker' ), array( 'worker_id' => (int) $id ) );
		$wpdb->delete( $tbl( 'worker_rules' ), array( 'worker_id' => (int) $id ) );
	}
	foreach ( array( 'ratings', 'waitlist', 'bookings', 'calendars', 'customers', 'services', 'workers', 'addons', 'fields', 'categories' ) as $t ) {
		foreach ( $seed[ $t ] ?? array() as $id ) {
			$wpdb->delete( $tbl( $t ), array( 'id' => (int) $id ) );
		}
	}
	foreach ( $seed['options'] ?? array() as $name => $value ) {
		if ( null === $value ) {
			delete_option( $name );
		} else {
			update_option( $name, $value );
		}
	}
	delete_transient( 'rzv_sync_msg_1' );
	delete_option( 'rzv_f18_seed' );
	$show            = $seed;
	$show['options'] = array_keys( $seed['options'] ?? array() );
	echo "Zmazané:\n" . wp_json_encode( $show, JSON_PRETTY_PRINT ) . "\n";
	return;
}

if ( 'render' === $mode || 'rest' === $mode ) {
	if ( ! $seed ) {
		echo "Najprv spustite seed.\n";
		return;
	}
	$today = wp_date( 'Y-m-d' );
	add_filter(
		'pre_http_request',
		function ( $pre, $args, $url ) {
			if ( 0 === strpos( $url, 'https://www.googleapis.com/calendar/v3/users/me/calendarList' ) ) {
				return array(
					'headers'  => array( 'content-type' => 'application/json' ),
					'body'     => '{"items":[{"id":"primary","summary":"f18@example.com"},{"id":"team@group.calendar.google.com","summary":"Tím F18"}]}',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			}
			return new WP_Error( 'http_request_failed', 'F18: sieť je vypnutá.' );
		},
		10,
		3
	);
	$render = function ( callable $cb, array $get ) use ( $today ): string {
		$_GET                   = wp_slash( $get );
		$_REQUEST               = $_GET;
		$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?' . http_build_query( $get );
		ob_start();
		$cb();
		$h        = (string) ob_get_clean();
		$_GET     = array();
		$_REQUEST = array();
		$h        = (string) preg_replace( '/(_wpnonce(?:=|&#038;|"\s+value="))[a-f0-9]{10}/', '$1NONCE', $h );
		return str_replace( $today, 'TODAY', $h );
	};
	// Režim rest: odpoveď trasy GET obrazovky s parametrami adresy stránky (bez page).
	if ( 'rest' === $mode ) {
		$render = function ( callable $cb, array $get ) use ( $today ): array {
			$routes = array(
				'rzv-bookings' => '/admin/bookings',
				'rzv-waitlist' => '/admin/waitlist',
				'rzv-ratings'  => '/admin/ratings',
				'rzv-health'   => '/admin/health',
				'rzv-sync'     => '/admin/sync',
			);
			$query  = array_diff_key( $get, array( 'page' => 1 ) );
			$path   = $routes[ $get['page'] ];
			$param  = in_array( $get['page'], array( 'rzv-health', 'rzv-waitlist' ), true ) ? array() : $query;
			if ( 'rzv-sync' === $get['page'] && isset( $get['edit'] ) ) {
				$path  = '/admin/sync/form';
				$param = array(
					'id'       => $get['edit'],
					'provider' => $get['provider'] ?? '',
				);
			}
			$req = new WP_REST_Request( 'GET', '/rzv/v1' . $path );
			$req->set_query_params( $param );
			$res  = rest_do_request( $req );
			$data = $res->get_data();
			if ( is_array( $data ) ) {
				array_walk_recursive(
					$data,
					function ( &$v ) use ( $today ) {
						if ( is_string( $v ) ) {
							$v = str_replace( $today, 'TODAY', (string) preg_replace( '/(_wpnonce(?:=|&#038;|"\s+value="))[a-f0-9]{10}/', '$1NONCE', $v ) );
						}
					}
				);
			}
			return array(
				'screen' => $get['page'],
				'query'  => $query,
				'status' => $res->get_status(),
				'data'   => $data,
			);
		};
	}
	$menu   = function (): string {
		global $submenu;
		$submenu = array();
		Rezervacie\Admin\Catalog::menu( 'bottom' );
		foreach ( $submenu['rzv-calendar'] ?? array() as $it ) {
			if ( 'rzv-health' === $it[2] ) {
				return $it[0];
			}
		}
		return '';
	};
	$B      = array( Rezervacie\Admin\Bookings::class, 'render' );
	$WL     = array( Rezervacie\Admin\Bookings::class, 'render_waitlist' );
	$R      = array( Rezervacie\Admin\Extras::class, 'render_ratings' );
	$H      = array( Rezervacie\Admin\Catalog::class, 'render_health' );
	$S      = array( Rezervacie\Admin\Calendars::class, 'render' );
	[ $W1 ] = $seed['workers'];
	[ $C1 ] = $seed['customers'];
	$from   = array( 'from' => '2020-01-01' );
	$out    = array();

	$wpdb->query( 'START TRANSACTION' );
	$conn  = Rezervacie\Bridge\Wp::kernel()->db();
	$depth = property_exists( $conn, 'depth' ) ? new ReflectionProperty( $conn, 'depth' ) : null;
	if ( $depth ) {
		$depth->setAccessible( true );
		$depth->setValue( $conn, 1 );
	}
	try {
		$out['rzv-bookings']                 = $render( $B, array( 'page' => 'rzv-bookings' ) );
		$out['rzv-bookings from=2020']       = $render( $B, array( 'page' => 'rzv-bookings' ) + $from );
		$out['rzv-bookings status=confirmed'] = $render( $B, array( 'page' => 'rzv-bookings', 'status' => 'confirmed' ) + $from );
		$out['rzv-bookings customer']        = $render( $B, array( 'page' => 'rzv-bookings', 'customer_id' => (string) $C1 ) + $from );
		$out['rzv-bookings worker']          = $render( $B, array( 'page' => 'rzv-bookings', 'worker_id' => (string) $W1 ) + $from );
		$out['rzv-bookings q=F18 Peter']     = $render( $B, array( 'page' => 'rzv-bookings', 'q' => 'F18 Peter' ) + $from );
		$out['rzv-bookings to=2020-12-31']   = $render( $B, array( 'page' => 'rzv-bookings', 'to' => '2020-12-31' ) + $from );
		$out['rzv-bookings q=nikto']         = $render( $B, array( 'page' => 'rzv-bookings', 'q' => 'nikto' ) );
		$out['rzv-waitlist']                 = $render( $WL, array( 'page' => 'rzv-waitlist' ) );
		$out['rzv-ratings']                  = $render( $R, array( 'page' => 'rzv-ratings' ) );
		$out['rzv-ratings status=pending']   = $render( $R, array( 'page' => 'rzv-ratings', 'status' => 'pending' ) );
		$out['rzv-ratings status=hidden']    = $render( $R, array( 'page' => 'rzv-ratings', 'status' => 'hidden' ) );
		$out['rzv-ratings worker']           = $render( $R, array( 'page' => 'rzv-ratings', 'worker_id' => (string) $W1 ) );
		$out['rzv-ratings msg=saved']        = $render( $R, array( 'page' => 'rzv-ratings', 'msg' => 'saved' ) );
		$out['rzv-health']                   = $render( $H, array( 'page' => 'rzv-health' ) );
		$out['rzv-health menu']              = $menu();
		$out['rzv-sync']                     = $render( $S, array( 'page' => 'rzv-sync' ) );
		$out['rzv-sync new caldav']          = $render( $S, array( 'page' => 'rzv-sync', 'edit' => '0', 'provider' => 'caldav' ) );
		$out['rzv-sync new ics']             = $render( $S, array( 'page' => 'rzv-sync', 'edit' => '0', 'provider' => 'ics' ) );
		foreach ( $seed['calendars'] as $i => $id ) {
			$out[ 'rzv-sync edit ' . ( $i + 1 ) ] = $render( $S, array( 'page' => 'rzv-sync', 'edit' => (string) $id ) );
		}
		set_transient( 'rzv_sync_msg_1', array( 'error', 'F18: chybová správa po akcii.' ), MINUTE_IN_SECONDS );
		$out['rzv-sync message error']       = $render( $S, array( 'page' => 'rzv-sync' ) );
		set_transient( 'rzv_sync_msg_1', array( 'ok', 'F18: správa po akcii.' ), MINUTE_IN_SECONDS );
		$out['rzv-sync message ok']          = $render( $S, array( 'page' => 'rzv-sync', 'edit' => '0', 'provider' => 'ics' ) );

		// Vypnutá čakacia listina a hodnotenia (len v transakcii).
		$settings                    = (array) get_option( 'rzv_settings', array() );
		$settings['waitlist']        = 0;
		$settings['ratings_enabled'] = 0;
		update_option( 'rzv_settings', $settings );
		$cache = new ReflectionProperty( Rezervacie\Settings::class, 'cache' );
		$cache->setAccessible( true );
		$cache->setValue( null, null );
		$out['rzv-waitlist off'] = $render( $WL, array( 'page' => 'rzv-waitlist' ) );
		$out['rzv-ratings off']  = $render( $R, array( 'page' => 'rzv-ratings' ) );
	} finally {
		$wpdb->query( 'ROLLBACK' );
		if ( $depth ) {
			$depth->setValue( $conn, 0 );
		}
	}
	$show            = $seed;
	$show['options'] = array_keys( $seed['options'] ?? array() );
	echo wp_json_encode( array( 'seed' => $show, ( 'rest' === $mode ? 'rest' : 'html' ) => $out ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
	return;
}

echo "Použitie: wp eval-file f18-seed.php seed|render|rest|unseed\n";
