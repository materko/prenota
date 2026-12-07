<?php
/**
 * - Test F11 – snímka dnešného výstupu samostatných stránok pred presunom do jadra.
 * - Stránky: poukážka na tlač, hodnotenie, QR platba, odber .ics, shortcode hodnotení.
 * - Beh cez `wp eval-file` s pozičným argumentom $args[0]: setup | page <meno> | cleanup.
 * - `setup` vytvorí dáta s pevnými tokenmi/kódmi (rovnaký výstup pri každom behu) a uloží
 *   pôvodné nastavenia do stavového súboru.
 * - `page <meno>` vykreslí jeden variant do dev/_pages/<meno>.html (aj prázdny výstup).
 * - `cleanup` zmaže testovacie dáta a obnoví nastavenia zo stavového súboru.
 * - Spustenie: pozri dev/tests/f11-pages.sh.
 */

use Rezervacie\Booking;
use Rezervacie\Db;
use Rezervacie\Frontend;
use Rezervacie\Payments;
use Rezervacie\Ratings;
use Rezervacie\Settings;
use Rezervacie\Sync\Feed;
use Rezervacie\Sync\Manager;
use Rezervacie\Vouchers;

global $wpdb;

// Hodnotenie a aktivácia poukážky odosielajú e-mail; v testovacom kontajneri bez MTA to len
// zdržiava a hlási chybu, obsah e-mailu snímka nepotrebuje.
add_filter(
	'pre_wp_mail',
	static function () {
		return true;
	},
	10,
	2
);

const F11_SERVICE_ID = 2;
const F11_WORKER_ID  = 1;
const F11_EMAIL      = 'f11-pages@example.test';

/**
 * Pevný alfanumerický token/kód dĺžky 32 pre dané meno (stabilný pri každom behu).
 */
function f11_token( string $name ): string {
	return substr( 'f11' . preg_replace( '/[^a-z0-9]/', '', strtolower( $name ) ) . str_repeat( 'x', 40 ), 0, 32 );
}

/**
 * Priečinok pre výstupy a stavový súbor (/dev-scripts/_pages v kontajneri).
 */
function f11_base(): string {
	$base = dirname( __DIR__ ) . '/_pages';
	if ( ! is_dir( $base ) ) {
		mkdir( $base, 0777, true );
	}
	return $base;
}

/**
 * Zmaže všetky testovacie dáta F11 (rezervácie, poukážky, typy) podľa pevných značiek. Idempotentné.
 */
function f11_cleanup_data( $wpdb ): void {
	$cid = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE email = %s', Db::t( 'customers' ), F11_EMAIL ) );
	if ( $cid ) {
		$bids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE customer_id = %d', Db::t( 'bookings' ), $cid ) ) );
		foreach ( $bids as $bid ) {
			$wpdb->delete( Db::t( 'payments' ), array( 'booking_id' => $bid ) );
			$wpdb->delete( Db::t( 'ratings' ), array( 'booking_id' => $bid ) );
			$wpdb->delete( Db::t( 'bookings' ), array( 'id' => $bid ) );
		}
		$wpdb->delete( Db::t( 'customers' ), array( 'id' => $cid ) );
	}
	$vids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE token LIKE %s', Db::t( 'vouchers' ), 'f11%' ) ) );
	foreach ( $vids as $vid ) {
		$wpdb->delete( Db::t( 'payments' ), array( 'voucher_id' => $vid ) );
		$wpdb->delete( Db::t( 'voucher_uses' ), array( 'voucher_id' => $vid ) );
		$wpdb->delete( Db::t( 'vouchers' ), array( 'id' => $vid ) );
	}
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE name LIKE %s', Db::t( 'voucher_types' ), 'F11 Voucher Type%' ) );
}

/**
 * Ak existuje stavový súbor (prerušený beh), obnoví z neho pôvodné nastavenia a súbor zmaže.
 */
function f11_restore_state_if_any( string $state_file ): void {
	if ( ! file_exists( $state_file ) ) {
		return;
	}
	$state = json_decode( (string) file_get_contents( $state_file ), true );
	if ( is_array( $state ) && array_key_exists( 'settings', $state ) ) {
		update_option( Settings::OPTION, $state['settings'] );
	}
	unlink( $state_file );
}

/**
 * Zapíše obsah priamo do súboru <meno>.html a vypíše veľkosť.
 */
function f11_write( string $base, string $name, string $content ): void {
	file_put_contents( $base . '/' . $name . '.html', $content );
	echo '  zapísané: ' . $name . '.html (' . strlen( $content ) . " B)\n";
}

/**
 * Zachytí výstup funkcie, ktorá môže (ale nemusí) zavolať exit(), a zapíše ho do <meno>.html.
 *
 * Nepoužíva register_shutdown_function: WP-CLI si registruje vlastnú shutdown funkciu skôr
 * (pri štarte procesu) a tá pri exit() vyprázdni výstupné buffery ešte predtým, než sa dostane
 * slovo našej (shutdown funkcie bežia v poradí registrácie). Callback v ob_start() sa naproti
 * tomu zavolá presne vo chvíli, keď sa buffer vyprázdňuje – aj pri tom skoršom vyprázdnení.
 */
function f11_capture_exit( string $base, string $name, callable $trigger ): void {
	$outfile = $base . '/' . $name . '.html';
	ob_start(
		static function ( $buffer ) use ( $outfile, $name ) {
			file_put_contents( $outfile, $buffer );
			fwrite( STDOUT, '  zapísané: ' . $name . '.html (' . strlen( $buffer ) . " B)\n" );
			return '';
		}
	);
	$trigger();
	if ( ob_get_level() > 0 ) {
		ob_end_flush();
	}
}

/* ---------------------------------------------------------------------- setup */

function f11_cmd_setup( $wpdb ): void {
	$base       = f11_base();
	$state_file = $base . '/state.json';
	f11_restore_state_if_any( $state_file );
	f11_cleanup_data( $wpdb );

	$original = get_option( Settings::OPTION, array() );
	file_put_contents( $state_file, (string) wp_json_encode( array( 'settings' => $original ), JSON_PRETTY_PRINT ) );

	foreach (
		array(
			'business_name'         => 'F11 Test Business',
			'qr_enabled'            => 1,
			'iban'                  => 'SK0011000000000000000000',
			'bic'                   => 'TESTSKBX',
			'beneficiary'           => 'F11 Test Business',
			'ratings_enabled'       => 1,
			'ratings_mode'          => 'both',
			'ratings_external_url'  => 'https://example.test/f11-review',
			'ratings_external_name' => 'TestPortal',
			'ratings_threshold'     => 4,
			'ratings_autopublish'   => 1,
		) as $k => $v
	) {
		Settings::set( $k, $v );
	}

	$tz     = Db::tz();
	$date   = ( new DateTimeImmutable( 'last monday', $tz ) )->format( 'Y-m-d' );
	$person = array(
		'first_name' => 'F11',
		'last_name'  => 'Test',
		'email'      => F11_EMAIL,
		'phone'      => '0905111222',
	);

	$bookings = array(
		'ratingform'    => array(
			'time'   => '09:00',
			'status' => 'completed',
		),
		'ratingdone'    => array(
			'time'   => '10:00',
			'status' => 'completed',
		),
		'ratingpostok'  => array(
			'time'   => '11:00',
			'status' => 'completed',
		),
		'ratingposterr' => array(
			'time'   => '12:00',
			'status' => 'completed',
		),
		'qrpending'     => array(
			'time'   => '13:00',
			'status' => 'confirmed',
		),
		'qrpaid'        => array(
			'time'   => '14:00',
			'status' => 'confirmed',
		),
		'qrother'       => array(
			'time'   => '15:00',
			'status' => 'confirmed',
		),
	);
	foreach ( $bookings as $name => $cfg ) {
		$b = Booking::create(
			$person + array(
				'service_id' => F11_SERVICE_ID,
				'worker_id'  => F11_WORKER_ID,
				'date'       => $date,
				'time'       => $cfg['time'],
				'status'     => $cfg['status'],
				'force'      => 1,
			),
			true
		);
		if ( is_wp_error( $b ) ) {
			echo '  CHYBA pri vytváraní rezervácie ' . $name . ': ' . $b->get_error_message() . "\n";
			continue;
		}
		$wpdb->update( Db::t( 'bookings' ), array( 'token' => f11_token( $name ) ), array( 'id' => (int) $b['id'] ) );
	}

	$done_booking = Booking::by_token( f11_token( 'ratingdone' ) );
	if ( $done_booking ) {
		Ratings::save( $done_booking, 5, 'Super, ďakujem!' );
	}

	$pending_host = Booking::by_token( f11_token( 'qrpending' ) );
	$paid_host    = Booking::by_token( f11_token( 'qrpaid' ) );
	$other_host   = Booking::by_token( f11_token( 'qrother' ) );
	if ( $pending_host ) {
		Payments::create(
			array(
				'booking_id' => (int) $pending_host['id'],
				'method'     => 'transfer',
				'amount'     => 20,
				'status'     => 'pending',
			)
		);
	}
	if ( $paid_host ) {
		$pid = Payments::create(
			array(
				'booking_id' => (int) $paid_host['id'],
				'method'     => 'transfer',
				'amount'     => 20,
				'status'     => 'pending',
			)
		);
		Payments::mark_paid( $pid, 'transfer' );
	}
	if ( $other_host ) {
		$pid = Payments::create(
			array(
				'booking_id' => (int) $other_host['id'],
				'method'     => 'transfer',
				'amount'     => 20,
				'status'     => 'pending',
			)
		);
		$wpdb->update( Db::t( 'payments' ), array( 'status' => 'cancelled' ), array( 'id' => $pid ) );
	}

	$wpdb->insert(
		Db::t( 'voucher_types' ),
		array(
			'name'        => 'F11 Voucher Type A',
			'kind'        => 'value',
			'value'       => 20,
			'price'       => 20,
			'sell_online' => 1,
			'active'      => 1,
		)
	);
	$type_a = Db::row( 'voucher_types', (int) $wpdb->insert_id );
	$wpdb->insert(
		Db::t( 'voucher_types' ),
		array(
			'name'        => 'F11 Voucher Type B',
			'kind'        => 'value',
			'value'       => 35,
			'price'       => 35,
			'sell_online' => 1,
			'active'      => 1,
			'color'       => '#2e7d32',
			'image'       => 'https://example.test/f11-voucher.jpg',
		)
	);
	$type_b = Db::row( 'voucher_types', (int) $wpdb->insert_id );

	$buyer = array(
		'buyer_name'  => 'F11 Buyer',
		'buyer_email' => 'f11-voucher@example.test',
		'recipient'   => 'F11 Recipient',
		'message'     => 'Pekný darček k narodeninám!',
		'source'      => 'admin',
	);

	$v_active = Vouchers::create_from_type( $type_a, $buyer + array( 'status' => 'unpaid' ) );
	$wpdb->update(
		Db::t( 'vouchers' ),
		array(
			'token' => f11_token( 'voucheractive' ),
			'code'  => 'F11-ACTV-0001',
		),
		array( 'id' => (int) $v_active['id'] )
	);
	Vouchers::activate( (int) $v_active['id'], false );

	$v_typed = Vouchers::create_from_type( $type_b, $buyer + array( 'status' => 'unpaid' ) );
	$wpdb->update(
		Db::t( 'vouchers' ),
		array(
			'token' => f11_token( 'vouchertyped' ),
			'code'  => 'F11-TYPE-0001',
		),
		array( 'id' => (int) $v_typed['id'] )
	);
	Vouchers::activate( (int) $v_typed['id'], false );

	$v_unpaid = Vouchers::create_from_type( $type_a, $buyer + array( 'status' => 'unpaid' ) );
	$wpdb->update(
		Db::t( 'vouchers' ),
		array(
			'token' => f11_token( 'voucherunpaid' ),
			'code'  => 'F11-UNPD-0001',
		),
		array( 'id' => (int) $v_unpaid['id'] )
	);
	Payments::create(
		array(
			'voucher_id' => (int) $v_unpaid['id'],
			'method'     => 'transfer',
			'amount'     => 20,
			'status'     => 'pending',
		)
	);

	echo "setup hotovo\n";
}

/* ---------------------------------------------------------------------- page */

function f11_cmd_page( string $name, $wpdb ): void {
	$base = f11_base();
	$tok  = static fn( string $n ) => f11_token( $n );

	switch ( $name ) {
		case 'voucher-active':
			$_GET = array( 'rzv_voucher' => $tok( 'voucheractive' ) );
			f11_capture_exit(
				$base,
				$name,
				static function () {
					Frontend::voucher_page();
				}
			);
			break;
		case 'voucher-typed':
			$_GET = array( 'rzv_voucher' => $tok( 'vouchertyped' ) );
			f11_capture_exit(
				$base,
				$name,
				static function () {
					Frontend::voucher_page();
				}
			);
			break;
		case 'voucher-unpaid':
			$_GET = array( 'rzv_voucher' => $tok( 'voucherunpaid' ) );
			f11_capture_exit(
				$base,
				$name,
				static function () {
					Frontend::voucher_page();
				}
			);
			break;

		case 'rating-form':
			$_GET                      = array( 'rzv_rate' => $tok( 'ratingform' ) );
			$_SERVER['REQUEST_METHOD'] = 'GET';
			f11_capture_exit(
				$base,
				$name,
				static function () {
					Ratings::page();
				}
			);
			break;
		case 'rating-done':
			$_GET                      = array( 'rzv_rate' => $tok( 'ratingdone' ) );
			$_SERVER['REQUEST_METHOD'] = 'GET';
			f11_capture_exit(
				$base,
				$name,
				static function () {
					Ratings::page();
				}
			);
			break;
		case 'rating-post-ok':
			$_GET                      = array( 'rzv_rate' => $tok( 'ratingpostok' ) );
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = array(
				'stars'   => '5',
				'comment' => 'Super, ďakujem!',
			);
			f11_capture_exit(
				$base,
				$name,
				static function () {
					Ratings::page();
				}
			);
			break;
		case 'rating-post-err':
			$_GET                      = array( 'rzv_rate' => $tok( 'ratingposterr' ) );
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = array(
				'stars'   => '0',
				'comment' => '',
			);
			f11_capture_exit(
				$base,
				$name,
				static function () {
					Ratings::page();
				}
			);
			break;

		case 'qr-pending':
		case 'qr-paid':
		case 'qr-other':
			$host_names = array(
				'qr-pending' => 'qrpending',
				'qr-paid'    => 'qrpaid',
				'qr-other'   => 'qrother',
			);
			$b          = Booking::by_token( $tok( $host_names[ $name ] ) );
			if ( ! $b ) {
				f11_write( $base, $name, "CHYBA: rezervácia nenájdená, spusti najprv setup\n" );
				break;
			}
			$payments = Payments::for_booking( (int) $b['id'] );
			$p        = $payments[0] ?? null;
			if ( ! $p ) {
				f11_write( $base, $name, "CHYBA: platba nenájdená, spusti najprv setup\n" );
				break;
			}
			$id  = (int) $p['id'];
			$k   = Payments::sign( $id );
			$req = new WP_REST_Request( 'GET', '/rzv/v1/qr/' . $id );
			$req->set_query_params( array( 'k' => $k ) );
			f11_capture_exit(
				$base,
				$name,
				static function () use ( $req ) {
					rest_do_request( $req );
				}
			);
			break;

		case 'qr-badsign':
			$b        = Booking::by_token( $tok( 'qrpending' ) );
			$payments = $b ? Payments::for_booking( (int) $b['id'] ) : array();
			$p        = $payments[0] ?? null;
			$id       = $p ? (int) $p['id'] : 0;
			$req      = new WP_REST_Request( 'GET', '/rzv/v1/qr/' . $id );
			$req->set_query_params( array( 'k' => 'bad-signature-0000000000000000000' ) );
			$res  = rest_do_request( $req );
			$data = array(
				'status' => $res->get_status(),
				'data'   => $res->get_data(),
			);
			f11_write( $base, $name, (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			break;

		case 'ical-valid':
			$_GET = array( 'rzv_ical' => F11_WORKER_ID . '-' . Manager::feed_token( F11_WORKER_ID ) );
			f11_capture_exit(
				$base,
				$name,
				static function () {
					Feed::serve();
				}
			);
			break;
		case 'ical-badshape':
			$_GET = array( 'rzv_ical' => F11_WORKER_ID . '-badshape' );
			f11_capture_exit(
				$base,
				$name,
				static function () {
					Feed::serve();
				}
			);
			break;
		case 'ical-badtoken':
			$_GET = array( 'rzv_ical' => F11_WORKER_ID . '-' . str_repeat( '0', 32 ) );
			f11_capture_exit(
				$base,
				$name,
				static function () {
					Feed::serve();
				}
			);
			break;

		case 'shortcode-default':
			f11_write( $base, $name, (string) do_shortcode( '[rezervacie_hodnotenia]' ) );
			break;
		case 'shortcode-atts':
			f11_write( $base, $name, (string) do_shortcode( '[rezervacie_hodnotenia limit="1" min="5"]' ) );
			break;
		case 'stars-html':
			f11_write( $base, $name, Ratings::stars_html( 3 ) );
			break;

		default:
			echo 'Neznámy variant: ' . $name . "\n";
	}
}

/* ---------------------------------------------------------------------- cleanup */

function f11_cmd_cleanup( $wpdb ): void {
	$base       = f11_base();
	$state_file = $base . '/state.json';
	f11_restore_state_if_any( $state_file );
	f11_cleanup_data( $wpdb );
	echo "cleanup hotovo\n";
}

/* ---------------------------------------------------------------------- dispatch */

$f11_cmd = $args[0] ?? '';
switch ( $f11_cmd ) {
	case 'setup':
		f11_cmd_setup( $wpdb );
		break;
	case 'page':
		f11_cmd_page( (string) ( $args[1] ?? '' ), $wpdb );
		break;
	case 'cleanup':
		f11_cmd_cleanup( $wpdb );
		break;
	default:
		echo "Použitie: wp eval-file f11-pages.php setup|page <meno>|cleanup\n";
}
