<?php
/**
 * - F8g: snímok zoznamov administrácie na porovnanie pred a po (wp eval-file, výstup JSON).
 * - Obrazovky sú rezervácie (rzv-bookings), čakacia listina (rzv-waitlist), hodnotenia (rzv-ratings), kontrola (rzv-health) a synchronizácia kalendárov (rzv-sync).
 * - Akcie sú admin-post rzv_status a rzv_export, mazanie čakateľa, akcie a odpovede hodnotení, rýchla oprava kontroly a akcie rezervacie_sync_* a rezervacie_google_oauth.
 * - Všetko beží v transakcii START TRANSACTION a ROLLBACK, testovacia databáza ostane bez zmeny.
 * - V transakcii zmaže riadky dotknutých tabuliek a vloží vlastné záznamy.
 * - Filter pre_http_request vráti pevné odpovede pre adresy f18.invalid a Google, ostatné požiadavky skončia chybou bez siete.
 * - Heslá, tokeny a tajomstvá sú skúšobné hodnoty a zašifrovaná hodnota má vo výstupe tvar ENC[skúšobná hodnota].
 * - Funkcie header a fclose v mennom priestore Rezervacie\Admin zachytia hlavičky CSV a zastavia export pred príkazom exit.
 * - Bez pluginu BS Cenník nahradí funkciu bs_cennik_get_tree pevný strom s dvoma položkami.
 * - Režim určí každá obrazovka sama podľa trás REST jadra (kľúč modes vo výstupe).
 * - Rezervácie predpokladajú trasy GET /admin/bookings, POST /admin/bookings/{id}/status a GET /admin/export.
 * - Čakacia listina predpokladá trasy GET /admin/waitlist a POST /admin/waitlist/{id}/delete.
 * - Hodnotenia predpokladajú trasy GET /admin/ratings, POST /admin/ratings/{id}/status, POST /admin/ratings/{id}/delete a POST /admin/ratings/{id}/reply.
 * - Kontrola predpokladá trasu GET /admin/health a ponecháva existujúcu trasu POST /admin/quickfix.
 * - Synchronizácia predpokladá trasy GET /admin/sync, GET /admin/sync/form, POST /admin/sync/save, POST /admin/sync/{id}/delete a POST /admin/sync/{id}/now.
 * - Synchronizácia ďalej predpokladá trasy POST /admin/sync/google-app a POST /admin/sync/google-connect; návrat OAuth ostáva vo WordPresse.
 * - Vetva REST prevedie odpovede zoznamov do tvaru čítania starých stránok podľa DOM z admin-ui/lists.js a admin-ui/sync.js.
 * - Akcie vo vetve REST prejdú kontrolou nonce REST (rest_cookie_check_errors) a nonce akcií v zozname má hodnotu rest.
 * - Export CSV ide v oboch vetvách cez admin-post rzv_export, lebo odkaz vo WordPresse ostáva rovnaký.
 * - ID sú relatívne k začiatku testu, nonce, state, dnešný dátum a časy zápisu sú zamaskované.
 * - Spustenie: wp eval-file /dev-scripts/tests/f18-lists.php.
 *
 * @package Rezervacie
 */

// phpcs:ignoreFile -- testovací skript pre wp eval-file.

wp_set_current_user( 1 );
global $wpdb;
require_once ABSPATH . 'wp-admin/includes/admin.php';

/* ---------- cenník bez pluginu BS Cenník ---------- */

// Náhradu funkcie bs_cennik_get_tree definuje až časť Kontrola, aby skoršie stavy videli stránku bez cenníka.
$cennik_stub = ! function_exists( 'bs_cennik_get_tree' );

/* ---------- zachytenie hlavičiek a konca exportu CSV ---------- */

// Admin::export_csv volá header() a fclose() bez menného priestoru, PHP najprv hľadá Rezervacie\Admin\header a Rezervacie\Admin\fclose.
$GLOBALS['f18_headers']     = null;
$GLOBALS['f18_trap_fclose'] = false;
eval(
	'namespace Rezervacie\Admin;
	function header( $h, $replace = true, $code = 0 ) {
		if ( is_array( $GLOBALS["f18_headers"] ?? null ) ) {
			$GLOBALS["f18_headers"][] = $h;
			return;
		}
		\header( $h, $replace, $code );
	}
	function fclose( $fp ) {
		$r = \fclose( $fp );
		if ( ! empty( $GLOBALS["f18_trap_fclose"] ) ) {
			throw new \RuntimeException( "f18-exit" );
		}
		return $r;
	}'
);

/* ---------- režim obrazoviek ---------- */

$routes = rest_get_server()->get_routes();
$has    = function ( string $path, string $method ) use ( $routes ): bool {
	foreach ( $routes[ '/rzv/v1' . $path ] ?? array() as $h ) {
		if ( ! empty( $h['methods'][ $method ] ) ) {
			return true;
		}
	}
	return false;
};
$modes  = array(
	'rzv-bookings' => $has( '/admin/bookings', 'GET' ) ? 'rest' : 'php',
	'rzv-waitlist' => $has( '/admin/waitlist', 'GET' ) ? 'rest' : 'php',
	'rzv-ratings'  => $has( '/admin/ratings', 'GET' ) ? 'rest' : 'php',
	'rzv-health'   => $has( '/admin/health', 'GET' ) ? 'rest' : 'php',
	'rzv-sync'     => $has( '/admin/sync', 'GET' ) ? 'rest' : 'php',
);
$is_rest = fn( string $page ): bool => 'rest' === $modes[ $page ];
$out     = array(
	'modes'       => $modes,
	'cennik_stub' => $cennik_stub,
);

$tbl    = fn( string $t ): string => $wpdb->prefix . 'rzv_' . $t;
$tables = array( 'bookings', 'customers', 'services', 'workers', 'categories', 'addons', 'fields', 'resources', 'waitlist', 'ratings', 'calendars', 'calendar_events', 'blocked', 'coupons', 'vouchers', 'voucher_uses', 'voucher_types', 'payments', 'tags' );
$clear  = array_merge( $tables, array( 'service_worker', 'service_addon', 'service_resource', 'service_field', 'worker_rules', 'customer_tag', 'coupon_service' ) );
$t0     = time();
$today  = wp_date( 'Y-m-d' );

/* ---------- pomocné funkcie HTML ---------- */

$ws    = fn( string $s ): string => trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
$dom   = function ( string $html ): array {
	$d = new DOMDocument();
	libxml_use_internal_errors( true );
	$d->loadHTML( '<html><head><meta charset="utf-8"></head><body><div id="f18root">' . $html . '</div></body></html>' );
	libxml_clear_errors();
	return array( $d, new DOMXPath( $d ) );
};
$inner = function ( ?DOMNode $n ) use ( $ws ): string {
	if ( ! $n ) {
		return '';
	}
	$h = '';
	foreach ( $n->childNodes as $c ) {
		$h .= $n->ownerDocument->saveHTML( $c );
	}
	return $ws( $h );
};
$text  = fn( ?DOMNode $n ): string => $n ? $ws( $n->textContent ) : '';
$q1    = fn( DOMXPath $x, string $q, ?DOMNode $ctx = null ): ?DOMNode => $x->query( $q, $ctx )->item( 0 );

/* ---------- relatívne ID a masky ---------- */

$base = array();
foreach ( $tables as $t ) {
	$base[ $t ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $tbl( $t ) ) ) - 1;
}
$base['posts'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $wpdb->posts ) ) - 1;
$rel           = function ( string $t, $id ) use ( &$base ) {
	if ( null === $id || '' === $id || 0 === (int) $id ) {
		return $id;
	}
	return (int) $id - $base[ $t ];
};
$page_table    = array(
	'rzv-customers' => 'customers',
	'rzv-services'  => 'services',
	'rzv-rentals'   => 'services',
	'rzv-addons'    => 'addons',
	'rzv-fields'    => 'fields',
	'rzv-workers'   => 'workers',
	'rzv-sync'      => 'calendars',
	'rzv-bookings'  => 'bookings',
);
$type_table    = array(
	'service'  => 'services',
	'addon'    => 'addons',
	'worker'   => 'workers',
	'field'    => 'fields',
	'category' => 'categories',
);
/** Nahradí nonce, state, dnešný dátum a absolútne ID v HTML alebo v adrese. */
$relhtml = function ( string $s, string $id_table = '' ) use ( $rel, $page_table, $type_table, $today ): string {
	$amp = '(?:&amp;|&#038;|&)';
	$s   = (string) preg_replace( '/(_wpnonce(?:=|"\s+value="))[a-f0-9]{10}/', '$1NONCE', $s );
	$s   = (string) preg_replace( '/(state=)[A-Za-z0-9]{32}/', '$1STATE', $s );
	$s   = str_replace( $today, 'TODAY', $s );
	$s   = (string) preg_replace_callback( '/(page=(rzv-[a-z]+)' . $amp . 'edit=)(\d+)/', fn( $m ) => $m[1] . ( isset( $page_table[ $m[2] ] ) && '0' !== $m[3] ? '{' . $page_table[ $m[2] ] . ':' . $rel( $page_table[ $m[2] ], $m[3] ) . '}' : $m[3] ), $s );
	$s   = (string) preg_replace_callback( '/(customer_id=|name="customer_id" value=")(\d+)/', fn( $m ) => $m[1] . ( '0' === $m[2] ? '0' : '{customers:' . $rel( 'customers', $m[2] ) . '}' ), $s );
	$s   = (string) preg_replace_callback( '/((?<![a-z_])worker_id=)(\d+)/', fn( $m ) => $m[1] . ( '0' === $m[2] ? '0' : '{workers:' . $rel( 'workers', $m[2] ) . '}' ), $s );
	$s   = (string) preg_replace_callback( '/((?<![a-z_])service_id=)(\d+)/', fn( $m ) => $m[1] . ( '0' === $m[2] ? '0' : '{services:' . $rel( 'services', $m[2] ) . '}' ), $s );
	$s   = (string) preg_replace_callback( '/(action=rzv_status' . $amp . 'id=|data-rzv-edit=")(\d+)/', fn( $m ) => $m[1] . '{bookings:' . $rel( 'bookings', $m[2] ) . '}', $s );
	$s   = (string) preg_replace_callback( '/((?<![a-z_])del=)(\d+)/', fn( $m ) => $m[1] . '{waitlist:' . $rel( 'waitlist', $m[2] ) . '}', $s );
	$s   = (string) preg_replace_callback( '/(rate_do=[a-z_]+' . $amp . 'id=|name="reply_id" value=")(\d+)/', fn( $m ) => $m[1] . '{ratings:' . $rel( 'ratings', $m[2] ) . '}', $s );
	$s   = (string) preg_replace_callback( '/(data-type="([a-z]+)" data-id=")(\d+)/', fn( $m ) => $m[1] . ( isset( $type_table[ $m[2] ] ) && '0' !== $m[3] ? '{' . $type_table[ $m[2] ] . ':' . $rel( $type_table[ $m[2] ], $m[3] ) . '}' : $m[3] ), $s );
	$s   = (string) preg_replace_callback( '/((?<![a-z_])post=)(\d+)/', fn( $m ) => $m[1] . '{posts:' . $rel( 'posts', $m[2] ) . '}', $s );
	$s   = (string) preg_replace_callback( '/(rzv_ical=)(\d+)-([a-f0-9]{32})/', fn( $m ) => $m[1] . ( '0' === $m[2] ? '0' : '{workers:' . $rel( 'workers', $m[2] ) . '}' ) . '-' . ( Rezervacie\Sync\Manager::feed_token( (int) $m[2] ) === $m[3] ? 'TOKEN' : 'TOKEN?' ), $s );
	if ( '' !== $id_table ) {
		$s = (string) preg_replace_callback( '/(name="id" value=")(\d+)/', fn( $m ) => $m[1] . ( '0' === $m[2] ? '0' : '{' . $id_table . ':' . $rel( $id_table, $m[2] ) . '}' ), $s );
	}
	return $s;
};
$html = function ( string $h, string $id_table = '' ) use ( $dom, $inner, $q1, $relhtml ): string {
	if ( '' === trim( $h ) ) {
		return '';
	}
	[ , $x ] = $dom( $h );
	return $relhtml( $inner( $q1( $x, '//div[@id="f18root"]' ) ), $id_table );
};
/** Text e-mailu alebo poznámky: ID rezervácie (#ID, UID, variabilný symbol) a platby (QR) na relatívne. */
$idtext = function ( string $s ) use ( $rel, $relhtml, $wpdb, $tbl ): string {
	$s   = $relhtml( $s );
	$s   = (string) preg_replace_callback( '#(rzv/v1/qr/)(\d+)\?k=[a-f0-9]+#', fn( $m ) => $m[1] . '{payments:' . $rel( 'payments', $m[2] ) . '}?k=KEY', $s );
	$s   = (string) preg_replace_callback( '/(rzv-)(\d+)(@)/', fn( $m ) => $m[1] . '{bookings:' . $rel( 'bookings', $m[2] ) . '}' . $m[3], $s );
	$s   = (string) preg_replace_callback( '/(?<![&\w])#(\d+)\b/', fn( $m ) => '#{bookings:' . $rel( 'bookings', $m[1] ) . '}', $s );
	$ids = array_flip( $wpdb->get_col( 'SELECT id FROM ' . $tbl( 'bookings' ) ) );
	return (string) preg_replace_callback( '/(?<=: )(\d+)(?= )/', fn( $m ) => isset( $ids[ $m[1] ] ) ? '{bookings:' . $rel( 'bookings', $m[1] ) . '}' : $m[1], $s );
};
/** Čas zápisu počas testu (aktuálny čas) nahradí textom NOW. */
$now_mask = function ( $v ) use ( $t0 ) {
	if ( ! is_string( $v ) || ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v ) ) {
		return $v;
	}
	$ts = ( new DateTimeImmutable( $v, wp_timezone() ) )->getTimestamp();
	return $ts >= $t0 - 120 && $ts <= time() + 120 ? 'NOW' : $v;
};
/** Dátum blízko dnešku ako posun v dňoch (bloky z kalendára). */
$day_mask = function ( $v ) use ( $today ) {
	if ( ! is_string( $v ) || ! preg_match( '/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})$/', $v, $m ) || $m[1] > '2090-01-01' ) {
		return $v;
	}
	$d = (int) ( new DateTimeImmutable( $today ) )->diff( new DateTimeImmutable( $m[1] ) )->format( '%r%a' );
	return 'D' . ( $d >= 0 ? '+' : '' ) . $d . ' ' . $m[2];
};
/** Zašifrovanú hodnotu nahradí jej skúšobným obsahom. */
$secret = function ( $v ) {
	if ( is_string( $v ) && '' !== $v && 0 === strpos( $v, Rezervacie\Sync\Secrets::PREFIX ) ) {
		$plain = Rezervacie\Sync\Secrets::decrypt( $v );
		return 'ENC[' . ( 0 === strpos( $plain, 'f18-' ) ? $plain : ( '' === $plain ? '' : 'NEZNÁME' ) ) . ']';
	}
	return $v;
};
$fk    = array(
	'customer_id' => 'customers',
	'service_id'  => 'services',
	'worker_id'   => 'workers',
	'booking_id'  => 'bookings',
	'voucher_id'  => 'vouchers',
	'calendar_id' => 'calendars',
	'type_id'     => 'voucher_types',
	'category_id' => 'categories',
);
$dbrow = function ( string $t, ?array $r ) use ( $rel, $fk, $now_mask, $day_mask, $secret, $idtext ) {
	if ( ! $r ) {
		return $r;
	}
	foreach ( $r as $k => $v ) {
		if ( 'id' === $k ) {
			$r[ $k ] = $rel( $t, $v );
		} elseif ( isset( $fk[ $k ] ) ) {
			$r[ $k ] = $rel( $fk[ $k ], $v );
		} elseif ( 'config' === $k && 'calendars' === $t ) {
			$c = json_decode( (string) $v, true );
			if ( is_array( $c ) ) {
				foreach ( $c as $ck => $cv ) {
					$c[ $ck ] = 'expires' === $ck && is_int( $cv ) && $cv > 1000000 ? ( abs( $cv - time() ) < 86400 ? 'NOW+' . (int) ( round( ( $cv - time() ) / 600 ) * 10 ) . 'min' : $cv ) : $secret( $cv );
				}
			}
			$r[ $k ] = $c;
		} elseif ( 'blocked' === $t && in_array( $k, array( 'start_at', 'end_at' ), true ) ) {
			$r[ $k ] = $day_mask( $v );
		} elseif ( 'blocked' === $t && 'remote_id' === $k && null !== $v ) {
			$r[ $k ] = 'MD5';
		} elseif ( 'note' === $k && is_string( $v ) && in_array( $t, array( 'voucher_uses', 'payments' ), true ) ) {
			$r[ $k ] = $idtext( $v );
		} elseif ( 'reference' === $k && 'payments' === $t && null !== $v ) {
			$r[ $k ] = (int) $v >= 9000000 ? 'V{vouchers:' . $rel( 'vouchers', (int) $v - 9000000 ) . '}' : '{bookings:' . $rel( 'bookings', $v ) . '}';
		} elseif ( 'provider_ref' === $k && 'payments' === $t && null !== $v ) {
			$r[ $k ] = 'REF';
		} elseif ( 'token' === $k && 'vouchers' === $t ) {
			$r[ $k ] = 'TOKEN';
		} else {
			$r[ $k ] = $now_mask( $v );
		}
	}
	return $r;
};
$cols  = array(
	'bookings' => 'id, status, price, discount, paid, coupon_code, voucher_id, voucher_amount, updated_at',
	'vouchers' => 'id, code, balance, entries_left, status',
	'coupons'  => 'id, code, uses',
);
$dump  = function ( string $t, string $where = '1=1' ) use ( $wpdb, $tbl, $dbrow, $cols ): array {
	return array_map( fn( $r ) => $dbrow( $t, $r ), $wpdb->get_results( 'SELECT ' . ( $cols[ $t ] ?? '*' ) . ' FROM ' . $tbl( $t ) . ' WHERE ' . $where . ' ORDER BY id', ARRAY_A ) );
};
$row   = function ( string $t, int $id ) use ( $wpdb, $tbl, $dbrow, $cols ) {
	return $dbrow( $t, $wpdb->get_row( $wpdb->prepare( 'SELECT ' . ( $cols[ $t ] ?? '*' ) . ' FROM ' . $tbl( $t ) . ' WHERE id = %d', $id ), ARRAY_A ) );
};

/* ---------- e-maily, HTTP a prerušenie ---------- */

$mails = array();
add_filter(
	'pre_wp_mail',
	function ( $none, $atts ) use ( &$mails, $ws, $idtext ) {
		$files = array();
		foreach ( (array) $atts['attachments'] as $f ) {
			$c       = is_readable( $f ) ? (string) file_get_contents( $f ) : '';
			$c       = (string) preg_replace( '/^(DTSTAMP|CREATED|LAST-MODIFIED):.*$/m', '$1:MASK', $c );
			$files[] = array(
				'ext'  => pathinfo( (string) $f, PATHINFO_EXTENSION ),
				'body' => $idtext( str_replace( "\r\n", "\n", $c ) ),
			);
		}
		$mails[] = array(
			'to'          => $atts['to'],
			'subject'     => $atts['subject'],
			'body'        => $idtext( $ws( wp_strip_all_tags( (string) $atts['message'] ) ) ),
			'attachments' => $files,
		);
		return true;
	},
	10,
	2
);
$mail_mark   = function () use ( &$mails ): int {
	return count( $mails );
};
$mails_since = function ( int $from ) use ( &$mails ): array {
	return array_slice( $mails, $from );
};

$http_log = array();
$dav      = function ( string $inner_xml ): string {
	return '<?xml version="1.0" encoding="utf-8"?><d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">' . $inner_xml . '</d:multistatus>';
};
$dav_cal  = function ( string $href, string $name, string $comps = '' ): string {
	return '<d:response><d:href>' . $href . '</d:href><d:propstat><d:prop><d:resourcetype><d:collection/><c:calendar/></d:resourcetype><d:displayname>' . $name . '</d:displayname>'
		. ( '' !== $comps ? '<c:supported-calendar-component-set>' . $comps . '</c:supported-calendar-component-set>' : '' ) . '</d:prop></d:propstat></d:response>';
};
// Udalosť zo zdroja .ics o tri dni o 10:00 miestneho času a udalosť mimo okna synchronizácie.
$ics_day = ( new DateTimeImmutable( $today . ' 10:00:00', wp_timezone() ) )->modify( '+3 days' )->setTimezone( new DateTimeZone( 'UTC' ) );
$ics_ok  = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//F18//EN\r\nBEGIN:VEVENT\r\nUID:f18-near@f18.invalid\r\nDTSTART:" . $ics_day->format( 'Ymd\THis\Z' ) . "\r\nDTEND:" . $ics_day->modify( '+1 hour' )->format( 'Ymd\THis\Z' )
	. "\r\nSUMMARY:F18 obsadené\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nUID:f18-far@f18.invalid\r\nDTSTART:20990101T100000Z\r\nDTEND:20990101T110000Z\r\nSUMMARY:F18 ďaleko\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) use ( &$http_log, $dav, $dav_cal, $ics_ok ) {
		$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		$h      = (array) ( $args['headers'] ?? array() );
		$entry  = array(
			'method' => $method,
			'url'    => (string) preg_replace( '/(timeMin|timeMax)=[^&]+/', '$1=MASK', $url ),
		);
		if ( isset( $h['Depth'] ) ) {
			$entry['depth'] = $h['Depth'];
		}
		if ( isset( $h['Authorization'] ) ) {
			$a = (string) $h['Authorization'];
			if ( 0 === strpos( $a, 'Basic ' ) ) {
				[ $u, $p ] = array_pad( explode( ':', (string) base64_decode( substr( $a, 6 ) ), 2 ), 2, '' );
				$a         = 'Basic ' . $u . ':' . ( 0 === strpos( $p, 'f18-' ) ? $p : ( '' === $p ? '' : 'NEZNÁME' ) );
			} elseif ( 0 === strpos( $a, 'Bearer ' ) ) {
				$a = 'Bearer ' . ( 0 === strpos( substr( $a, 7 ), 'f18-' ) ? substr( $a, 7 ) : 'NEZNÁME' );
			}
			$entry['auth'] = $a;
		}
		$body = is_array( $args['body'] ?? null ) ? $args['body'] : array();
		if ( $body ) {
			ksort( $body );
			$entry['body'] = array_map( fn( $v ) => 0 === strpos( (string) $v, 'f18-' ) || in_array( $v, array( 'authorization_code', 'refresh_token' ), true ) || false !== strpos( (string) $v, 'admin-post.php' ) ? $v : 'NEZNÁME', $body );
		}
		$http_log[] = $entry;
		$res        = function ( int $code, string $b, string $type = 'text/plain' ) {
			return array(
				'headers'  => array( 'content-type' => $type ),
				'body'     => $b,
				'response' => array(
					'code'    => $code,
					'message' => '',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};
		$p          = wp_parse_url( $url );
		$host       = $p['host'] ?? '';
		$path       = $p['path'] ?? '';
		if ( 'feeds.f18.invalid' === $host ) {
			if ( '/ok.ics' === $path ) {
				return $res( 200, $ics_ok, 'text/calendar' );
			}
			if ( '/html.ics' === $path ) {
				return $res( 200, '<html><body>Prihlásenie</body></html>', 'text/html' );
			}
			return $res( 404, 'Not found <b>here</b>' );
		}
		if ( 'dav.f18.invalid' === $host ) {
			$cal_work = $dav_cal( '/cal/work/', 'F18 Práca', '<c:comp name="VEVENT"/>' );
			if ( 'REPORT' === $method ) {
				return $res( 207, $dav( '' ), 'application/xml' );
			}
			switch ( $path ) {
				case '/cal/work/':
					return $res( 207, $dav( $cal_work ), 'application/xml' );
				case '/acct/':
					return $res( 207, $dav( '<d:response><d:href>/acct/</d:href><d:propstat><d:prop><d:resourcetype><d:collection/></d:resourcetype><d:current-user-principal><d:href>/principals/f18/</d:href></d:current-user-principal></d:prop></d:propstat></d:response>' ), 'application/xml' );
				case '/principals/f18/':
					return $res( 207, $dav( '<d:response><d:href>/principals/f18/</d:href><d:propstat><d:prop><c:calendar-home-set><d:href>/cal/</d:href></c:calendar-home-set></d:prop></d:propstat></d:response>' ), 'application/xml' );
				case '/cal/':
					return $res(
						207,
						$dav(
							'<d:response><d:href>/cal/</d:href><d:propstat><d:prop><d:resourcetype><d:collection/></d:resourcetype></d:prop></d:propstat></d:response>'
							. $cal_work . $dav_cal( '/cal/tasks/', 'Úlohy', '<c:comp name="VTODO"/>' ) . $dav_cal( '/cal/home', 'Domov &amp; rodina' )
						),
						'application/xml'
					);
				case '/none/':
					return $res( 207, $dav( '<d:response><d:href>/none/</d:href><d:propstat><d:prop><c:calendar-home-set><d:href>/empty/</d:href></c:calendar-home-set></d:prop></d:propstat></d:response>' ), 'application/xml' );
				case '/empty/':
					return $res( 207, $dav( '<d:response><d:href>/empty/</d:href><d:propstat><d:prop><d:resourcetype><d:collection/></d:resourcetype></d:prop></d:propstat></d:response>' ), 'application/xml' );
				case '/deny/':
					return $res( 401, 'Unauthorized' );
			}
			return $res( 404, '<html><body><h1>404 Not Found</h1></body></html>', 'text/html' );
		}
		if ( 'srv.f18.invalid' === $host ) {
			return $res( 404, 'Nič tu nie je' );
		}
		if ( 'oauth2.googleapis.com' === $host ) {
			$code    = (string) ( $body['code'] ?? '' );
			$refresh = (string) ( $body['refresh_token'] ?? '' );
			if ( 'f18-code-ok' === $code || 'f18-dummy-refresh' === $refresh ) {
				return $res(
					200,
					(string) wp_json_encode(
						array(
							'access_token'  => 'f18-dummy-access',
							'refresh_token' => 'f18-dummy-refresh',
							'expires_in'    => 3600,
						)
					),
					'application/json'
				);
			}
			if ( 'f18-code-norefresh' === $code ) {
				return $res( 200, '{"access_token":"f18-dummy-access","expires_in":3600}', 'application/json' );
			}
			return $res( 400, '{"error":"invalid_grant","error_description":"Bad <Request>"}', 'application/json' );
		}
		if ( 'www.googleapis.com' === $host ) {
			if ( '/calendar/v3/users/me/calendarList' === $path ) {
				return $res( 200, '{"items":[{"id":"primary","summary":"f18@example.com"},{"id":"team@group.calendar.google.com","summary":"Tím","summaryOverride":"Tím F18 & spol."}]}', 'application/json' );
			}
			if ( preg_match( '#^/calendar/v3/calendars/[^/]+/events$#', $path ) ) {
				return $res( 200, '{"items":[]}', 'application/json' );
			}
			return $res( 404, '{"error":{"message":"Not Found"}}', 'application/json' );
		}
		return new WP_Error( 'http_request_failed', 'F18: sieť je vypnutá (' . $host . ').' );
	},
	10,
	3
);
$http_mark  = function () use ( &$http_log ): int {
	return count( $http_log );
};
$http_since = function ( int $from ) use ( &$http_log ): array {
	return array_slice( $http_log, $from );
};

/** Spustí akciu a vráti presmerovanie, wp_die, exit alebo návrat. */
$run = function ( callable $fn ) use ( $relhtml, $ws ): array {
	$res  = array( 'outcome' => 'returned' );
	$stop = function ( $loc ) {
		throw new RuntimeException( 'f18-redirect:' . $loc );
	};
	$die  = function ( $message, $title = '', $args = array() ) {
		throw new RuntimeException( 'f18-die:' . wp_json_encode( array( is_wp_error( $message ) ? $message->get_error_message() : (string) $message, is_scalar( $title ) ? (string) $title : '', (int) ( is_array( $args ) ? ( $args['response'] ?? 500 ) : 500 ) ) ) );
	};
	$dh   = fn() => $die;
	$hooks = array( 'wp_die_handler', 'wp_die_ajax_handler', 'wp_die_json_handler', 'wp_die_jsonp_handler', 'wp_die_xml_handler', 'wp_die_xmlrpc_handler' );
	// WP-CLI má vlastný filter wp_redirect, ktorý adresu zahodí; tento beží pred ním.
	add_filter( 'wp_redirect', $stop, PHP_INT_MIN );
	foreach ( $hooks as $hk ) {
		add_filter( $hk, $dh, PHP_INT_MAX );
	}
	try {
		$fn();
	} catch ( RuntimeException $e ) {
		$m = $e->getMessage();
		if ( 0 === strpos( $m, 'f18-redirect:' ) ) {
			$res = array(
				'outcome'  => 'redirect',
				'location' => $relhtml( substr( $m, 13 ), 'calendars' ),
			);
		} elseif ( 0 === strpos( $m, 'f18-die:' ) ) {
			[ $msg, $title, $code ] = json_decode( substr( $m, 8 ), true );
			$res                    = array(
				'outcome' => 'die',
				'status'  => $code,
				'title'   => $title,
				'message' => $ws( wp_strip_all_tags( $msg ) ),
			);
		} elseif ( 'f18-exit' === $m ) {
			$res = array( 'outcome' => 'exit' );
		} else {
			throw $e;
		}
	} finally {
		remove_filter( 'wp_redirect', $stop, PHP_INT_MIN );
		foreach ( $hooks as $hk ) {
			remove_filter( $hk, $dh, PHP_INT_MAX );
		}
	}
	return $res;
};
$reset = function () {
	$_GET                      = array();
	$_POST                     = array();
	$_REQUEST                  = array();
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI']    = '/wp-admin/admin.php';
	unset( $_SERVER['HTTP_REFERER'] );
};
/** Nastaví požiadavku: metóda, $_GET, $_POST, nonce a adresa. */
$request = function ( string $method, array $get, array $post, ?string $nonce, string $uri ) use ( $reset ) {
	$reset();
	$_SERVER['REQUEST_METHOD'] = $method;
	$_GET                      = wp_slash( $get );
	$_POST                     = wp_slash( $post );
	$_REQUEST                  = array_merge( $_GET, $_POST );
	if ( null !== $nonce ) {
		$_REQUEST['_wpnonce'] = $nonce;
		if ( 'POST' === $method ) {
			$_POST['_wpnonce'] = $nonce;
		} else {
			$_GET['_wpnonce'] = $nonce;
		}
	}
	$_SERVER['REQUEST_URI'] = $uri;
};
$as   = function ( int $user ) {
	wp_set_current_user( $user );
	Rezervacie\Access::flush();
};
/** Vypíše obrazovku do reťazca. */
$capture = function ( callable $cb, array $get, string $uri ) use ( $request, $run ): array {
	$request( 'GET', $get, array(), null, $uri );
	ob_start();
	$res  = $run( $cb );
	$h    = (string) ob_get_clean();
	return array( $h, $res );
};
/**
 * Volanie REST; s parametrom nonce prejde najprv kontrola nonce pre prihlásenie cookie (rest_cookie_check_errors).
 * Hodnoty nonce: ok (wp_rest), bad (zlý reťazec), other (nonce inej akcie), none (bez hlavičky, WordPress odhlási používateľa).
 */
$call = function ( string $method, string $path, array $query = array(), ?array $body = null, ?string $nonce = null ): array {
	if ( null !== $nonce ) {
		$values = array(
			'ok'    => wp_create_nonce( 'wp_rest' ),
			'bad'   => 'deadbeef00',
			'other' => wp_create_nonce( 'rzv_other' ),
			'none'  => null,
		);
		unset( $_REQUEST['_wpnonce'], $_SERVER['HTTP_X_WP_NONCE'] );
		if ( null !== $values[ $nonce ] ) {
			$_SERVER['HTTP_X_WP_NONCE'] = $values[ $nonce ];
		}
		$GLOBALS['wp_rest_auth_cookie'] = true;
		$err                            = rest_cookie_check_errors( null );
		$GLOBALS['wp_rest_auth_cookie'] = false;
		unset( $_SERVER['HTTP_X_WP_NONCE'] );
		if ( is_wp_error( $err ) ) {
			$ed = $err->get_error_data();
			return array(
				(int) ( is_array( $ed ) ? ( $ed['status'] ?? 500 ) : 500 ),
				array(
					'code'    => $err->get_error_code(),
					'message' => $err->get_error_message(),
				),
			);
		}
	}
	$req = new WP_REST_Request( $method, '/rzv/v1' . $path );
	if ( $query ) {
		$req->set_query_params( $query );
	}
	if ( null !== $body ) {
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( wp_json_encode( $body ) );
	}
	$res = rest_do_request( $req );
	return array( $res->get_status(), $res->get_data() );
};
/** Výsledok volania REST v tvare výsledku akcie starého PHP. */
$rest_outcome = function ( int $st, $data ): array {
	return 200 === $st ? array(
		'outcome' => 'ok',
		'data'    => $data,
	) : array(
		'outcome' => 'error',
		'status'  => $st,
		'code'    => is_array( $data ) ? (string) ( $data['code'] ?? '' ) : '',
		'message' => is_array( $data ) ? (string) ( $data['message'] ?? '' ) : '',
	);
};
/**
 * Prevedie absolútne ID v odpovedi REST na relatívne podľa názvov kľúčov.
 * Kľúče id_{tabuľka} a {tabuľka}_id a reťazce s HTML idú cez rovnaké masky ako HTML starej stránky.
 */
$rest_rel = function ( $v, string $key = '' ) use ( &$rest_rel, $rel, $relhtml ) {
	if ( is_array( $v ) ) {
		$o = array();
		foreach ( $v as $k => $x ) {
			$o[ $k ] = $rest_rel( $x, is_string( $k ) ? $k : $key );
		}
		return $o;
	}
	$map = array(
		'booking_id'  => 'bookings',
		'customer_id' => 'customers',
		'worker_id'   => 'workers',
		'service_id'  => 'services',
		'rating_id'   => 'ratings',
		'waitlist_id' => 'waitlist',
		'calendar_id' => 'calendars',
	);
	if ( isset( $map[ $key ] ) && is_numeric( $v ) ) {
		return $rel( $map[ $key ], $v );
	}
	return is_string( $v ) ? $relhtml( $v, 'calendars' ) : $v;
};

/* ---------- odpovede REST v tvare čítania starých stránok ---------- */

// Prevody zodpovedajú DOM, ktorý vykreslí admin-ui/lists.js a admin-ui/sync.js; nonce akcií má hodnotu rest.
/** Vnútorné HTML fragmentu po prechode cez DOM (bez masiek). */
$plain = function ( $h ) use ( $dom, $inner, $q1 ): string {
	if ( '' === trim( (string) $h ) ) {
		return '';
	}
	[ , $x ] = $dom( (string) $h );
	return $inner( $q1( $x, '//div[@id="f18root"]' ) );
};
/** Text fragmentu HTML ako textContent. */
$txt = function ( $h ) use ( $dom, $q1, $text ): string {
	[ , $x ] = $dom( (string) $h );
	return $text( $q1( $x, '//div[@id="f18root"]' ) );
};
$jstr  = function ( $v ): string {
	if ( null === $v || false === $v || is_array( $v ) ) {
		return '';
	}
	return true === $v ? '1' : (string) $v;
};
$shown = fn( $v ): string => html_entity_decode( $jstr( $v ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
$esc   = fn( string $s ): string => htmlspecialchars( $s, ENT_QUOTES, 'UTF-8' );
/** Adresa stránky so zmeneným parametrom, ako here() v lists.js. */
$here = function ( string $uri, array $changes ): string {
	$parts = explode( '?', $uri, 2 );
	parse_str( $parts[1] ?? '', $qv );
	foreach ( $changes as $k => $v ) {
		$qv[ $k ] = (string) $v;
	}
	return $parts[0] . '?' . http_build_query( $qv );
};

$conv_bookings = function ( array $d, string $uri ) use ( $ws, $jstr, $relhtml, $rel, $html, $here ): array {
	$f    = $d['filters'] ?? array();
	$v    = $f['values'] ?? array();
	$ex   = $d['export'] ?? array();
	$head = array(
		array(
			'label' => $ws( $jstr( $d['new'] ?? '' ) ),
			'op'    => 'new',
		),
	);
	$url  = $jstr( $ex['url'] ?? '' );
	if ( '' !== $url ) {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $qv );
	} else {
		$qv = array_map( $jstr, (array) ( $ex['query'] ?? array() ) );
	}
	$item = array(
		'label' => $ws( $jstr( $ex['label'] ?? '' ) ),
		'op'    => 'export',
		'query' => array_map( fn( $x ) => is_string( $x ) ? $relhtml( $x ) : $x, $qv ),
	);
	if ( isset( $item['query']['_wpnonce'] ) ) {
		$item['query']['_wpnonce'] = 'NONCE';
	}
	foreach ( array( 'worker_id' => 'workers', 'service_id' => 'services', 'customer_id' => 'customers' ) as $k => $t ) {
		if ( isset( $item['query'][ $k ] ) ) {
			$item['query'][ $k ] = $rel( $t, $item['query'][ $k ] );
		}
	}
	$head[]  = $item;
	$filters = array( 'hidden' => array( 'page' => 'rzv-bookings' ) );
	$cust    = ! empty( $v['customer_id'] );
	if ( $cust ) {
		$filters['hidden']['customer_id'] = $rel( 'customers', $jstr( $v['customer_id'] ) );
	}
	$filters['customer_label'] = $cust && ! empty( $f['customer_label'] ) ? $ws( $jstr( $f['customer_label'] ) ) : null;
	$filters['from']           = $relhtml( $jstr( $v['from'] ?? '' ) );
	$filters['to']             = $relhtml( $jstr( $v['to'] ?? '' ) );
	$filters['q']              = $relhtml( $jstr( $v['q'] ?? '' ) );
	$filters['q_placeholder']  = $jstr( $f['placeholder'] ?? '' );
	$filters['labels']         = array( $ws( $jstr( $f['from'] ?? '' ) ), $ws( $jstr( $f['to'] ?? '' ) ) );
	foreach ( array( 'status' => '', 'worker_id' => 'workers', 'service_id' => 'services' ) as $name => $t ) {
		$opts = array();
		$val  = null;
		foreach ( (array) ( $f[ $name ] ?? array() ) as $i => $o ) {
			$ov     = $jstr( $o[0] ?? '' );
			$rv     = '' !== $t && '' !== $ov ? $rel( $t, $ov ) : $ov;
			$opts[] = array( $rv, $ws( $jstr( $o[1] ?? '' ) ) );
			if ( $i > 0 && $ov === $jstr( $v[ $name ] ?? '' ) ) {
				$val = $rv;
			}
		}
		$filters[ $name ] = array(
			'options' => $opts,
			'value'   => $val,
		);
	}
	$filters['button'] = $ws( $jstr( $f['button'] ?? '' ) );
	$filters['clear']  = array( $ws( $jstr( $f['clear'] ?? '' ) ), $relhtml( $jstr( $f['clear_url'] ?? '' ) ) );
	$rows              = array();
	foreach ( (array) ( $d['rows'] ?? array() ) as $b ) {
		$cells   = array_map( fn( $c ) => $html( $jstr( $c ) ), (array) ( $b['cells'] ?? array() ) );
		$id      = null;
		$actions = array();
		foreach ( (array) ( $b['actions'] ?? array() ) as $a ) {
			if ( 'edit' === ( $a['op'] ?? '' ) ) {
				$id        = $rel( 'bookings', $jstr( $b['id'] ?? '' ) );
				$actions[] = array(
					'op'    => 'edit',
					'label' => $ws( $jstr( $a['label'] ?? '' ) ),
				);
				continue;
			}
			$actions[] = array(
				'op'     => 'rzv_status',
				'id'     => $rel( 'bookings', $jstr( $b['id'] ?? '' ) ),
				'status' => $jstr( $a['status'] ?? '' ),
				'notify' => $jstr( $a['notify'] ?? '' ),
				'nonce'  => 'rest',
				'label'  => $ws( $jstr( $a['label'] ?? '' ) ),
				'class'  => 'button button-small',
			);
		}
		$status = preg_match( '/class="([^"]*rzv-badge--[^"]*)"/', $cells[6] ?? '', $m ) ? str_replace( 'rzv-badge rzv-badge--', '', $m[1] ) : '';
		$rows[] = array(
			'id'      => $id,
			'status'  => $status,
			'cells'   => $cells,
			'actions' => $actions,
		);
	}
	$pages = array();
	foreach ( (array) ( $d['pager'] ?? array() ) as $p ) {
		$kind    = $p['kind'] ?? '';
		$pages[] = array_filter(
			array(
				'text'    => $ws( $jstr( $p['text'] ?? '' ) ),
				'href'    => ! empty( $p['page'] ) && 'current' !== $kind && 'dots' !== $kind ? $relhtml( $here( $uri, array( 'paged' => $p['page'] ) ) ) : null,
				'current' => 'current' === $kind,
				'kind'    => in_array( $kind, array( 'prev', 'next', 'dots' ), true ) ? $kind : '',
			),
			fn( $x ) => null !== $x && '' !== $x
		);
	}
	return array(
		'title'   => $ws( $jstr( $d['title'] ?? '' ) ),
		'head'    => $head,
		'filters' => $filters,
		'columns' => array_map( fn( $c ) => $ws( $jstr( $c ) ), (array) ( $d['columns'] ?? array() ) ),
		'rows'    => $rows,
		'empty'   => $rows ? null : $ws( $jstr( $d['empty'] ?? '' ) ),
		'total'   => $ws( $jstr( $d['total'] ?? '' ) ),
		'pages'   => $pages,
	);
};

$conv_waitlist = function ( array $d ) use ( $ws, $jstr, $rel, $html, $plain ): array {
	$rows = array();
	foreach ( (array) ( $d['rows'] ?? array() ) as $r ) {
		$rows[] = array(
			'id'      => $rel( 'waitlist', $jstr( $r['id'] ?? '' ) ),
			'cells'   => array_map( fn( $c ) => $plain( $jstr( $c ) ), (array) ( $r['cells'] ?? array() ) ),
			'actions' => array(
				array(
					'op'    => 'delete',
					'label' => $ws( $jstr( $r['delete'] ?? '' ) ),
					'class' => 'button button-small button-link-delete',
					'page'  => 'rest',
					'nonce' => 'rest',
				),
			),
		);
	}
	$n = $d['notice'] ?? null;
	return array(
		'title'   => $ws( $jstr( $d['title'] ?? '' ) ),
		'notice'  => $n ? array( $jstr( $n['class'] ?? '' ), $html( $jstr( $n['html'] ?? '' ) ) ) : null,
		'columns' => array_map( fn( $c ) => $ws( $jstr( $c ) ), (array) ( $d['columns'] ?? array() ) ),
		'rows'    => $rows,
		'empty'   => $rows ? null : $ws( $jstr( $d['empty'] ?? '' ) ),
	);
};

$conv_ratings = function ( array $d ) use ( $ws, $jstr, $rel, $relhtml, $html, $plain, $txt ): array {
	$filters = array_values( (array) ( $d['filters'] ?? array() ) );
	$links   = array();
	foreach ( $filters as $i => $f ) {
		$links[] = array(
			'label'   => $ws( $jstr( $f['label'] ?? '' ) ),
			'href'    => $relhtml( $jstr( $f['url'] ?? '' ) ),
			'current' => ! empty( $f['current'] ),
			'sep'     => $i + 1 < count( $filters ),
		);
	}
	$rows = array();
	foreach ( (array) ( $d['rows'] ?? array() ) as $r ) {
		$rp      = (array) ( $r['reply'] ?? array() );
		$actions = array();
		foreach ( (array) ( $r['actions'] ?? array() ) as $a ) {
			$item = array(
				'op'    => $jstr( $a['op'] ?? '' ),
				'id'    => $rel( 'ratings', $jstr( $r['id'] ?? '' ) ),
				'label' => $ws( $jstr( $a['label'] ?? '' ) ),
				'keeps' => 'rest',
				'nonce' => 'rest',
			);
			if ( ! empty( $a['confirm'] ) ) {
				$item['confirm'] = $jstr( $a['confirm'] );
			}
			$actions[] = $item;
		}
		$rows[] = array(
			'id'      => $rel( 'ratings', $jstr( $r['id'] ?? '' ) ),
			'stars'   => $txt( $jstr( $r['stars'] ?? '' ) ),
			'comment' => isset( $r['comment'] ) ? $plain( $jstr( $r['comment'] ) ) : null,
			'reply'   => array(
				'toggle'  => $ws( $jstr( $rp['toggle'] ?? '' ) ),
				'value'   => $jstr( $rp['value'] ?? '' ),
				'rows'    => '2',
				'button'  => $ws( $jstr( $rp['button'] ?? '' ) ),
				'nonce'   => 'rest',
				'referer' => null,
				'shown'   => ! empty( $rp['shown'] ) ? $txt( $jstr( $rp['shown'] ) ) : null,
			),
			'cells'   => array_map( fn( $c ) => $plain( $jstr( $c ) ), (array) ( $r['cells'] ?? array() ) ),
			'actions' => $actions,
		);
	}
	return array(
		'title'       => $ws( $jstr( $d['title'] ?? '' ) ),
		'notices'     => array_map( fn( $n ) => array( $jstr( $n['class'] ?? '' ), $html( $jstr( $n['html'] ?? '' ) ) ), (array) ( $d['notices'] ?? array() ) ),
		'kpis'        => array_map( fn( $k ) => array( $ws( $jstr( $k[0] ?? '' ) ), $ws( $jstr( $k[1] ?? '' ) ), $ws( $jstr( $k[2] ?? '' ) ) ), (array) ( $d['kpis'] ?? array() ) ),
		'description' => $plain( $jstr( $d['description'] ?? '' ) ),
		'filters'     => $links,
		'columns'     => array_map( fn( $c ) => $ws( $jstr( $c ) ), (array) ( $d['columns'] ?? array() ) ),
		'rows'        => $rows,
		'empty'       => $rows ? null : $ws( $jstr( $d['empty'] ?? '' ) ),
	);
};

$conv_health = function ( array $d ) use ( $ws, $jstr, $shown, $esc, $rel, $relhtml, $plain, $type_table ): array {
	$groups = array();
	foreach ( (array) ( $d['groups'] ?? array() ) as $g ) {
		$rows = array();
		foreach ( (array) ( $g['rows'] ?? array() ) as $r ) {
			$q    = $r['quick'] ?? null;
			$l    = $r['link'] ?? null;
			$form = '';
			$quick = null;
			if ( $q ) {
				$t     = $shown( $q['type'] ?? '' );
				$quick = array(
					'type'   => $t,
					'id'     => isset( $type_table[ $t ] ) ? $rel( $type_table[ $t ], $jstr( $q['id'] ?? '' ) ) : (int) $jstr( $q['id'] ?? '' ),
					'field'  => $shown( $q['field'] ?? '' ),
					'input'  => array( 'number', '0', $jstr( $q['step'] ?? '' ), 'small-text', true ),
					'unit'   => trim( ' ' . $shown( $q['unit'] ?? '' ) . ' ' ),
					'button' => $ws( $jstr( $q['button'] ?? '' ) ),
				);
				$form  = '<form class="rzv-quickfix" data-type="' . $esc( $t ) . '" data-id="' . $esc( $jstr( $q['id'] ?? '' ) ) . '" data-field="' . $esc( $shown( $q['field'] ?? '' ) ) . '">'
					. '<input type="number" min="0" step="' . $esc( $jstr( $q['step'] ?? '' ) ) . '" class="small-text" required>'
					. $esc( ' ' . $shown( $q['unit'] ?? '' ) . ' ' )
					. '<button class="button button-small button-primary">' . $esc( $jstr( $q['button'] ?? '' ) ) . '</button></form>';
			}
			$link   = $l ? '<a class="button button-small" href="' . $esc( $shown( $l['url'] ?? '' ) ) . '">' . $esc( $jstr( $l['label'] ?? '' ) ) . '</a>' : '';
			$rows[] = array(
				'what'    => $ws( $shown( $r['what'] ?? '' ) ),
				'name'    => $plain( '<strong>' . $esc( $shown( $r['title'] ?? '' ) ) . '</strong>' ),
				'problem' => $ws( $shown( $r['problem'] ?? '' ) ),
				'quick'   => $quick,
				'link'    => $l ? array( $ws( $jstr( $l['label'] ?? '' ) ), $relhtml( $shown( $l['url'] ?? '' ) ), 'button button-small' ) : null,
				'fix_raw' => $relhtml( $plain( $form . ' ' . $link ) ),
			);
		}
		$groups[] = array(
			'heading' => $ws( $jstr( $g['label'] ?? '' ) . ' (' . count( $rows ) . ')' ),
			'class'   => 'rzv-health__h rzv-health__h--' . $jstr( $g['level'] ?? '' ),
			'columns' => array_map( fn( $c ) => array( $ws( $jstr( $c[0] ?? '' ) ), $jstr( $c[1] ?? '' ) ), (array) ( $d['columns'] ?? array() ) ),
			'rows'    => $rows,
		);
	}
	return array(
		'title'       => $ws( $jstr( $d['title'] ?? '' ) ),
		'description' => $ws( $jstr( $d['description'] ?? '' ) ),
		'ok'          => ! empty( $d['ok'] ) ? $ws( $jstr( $d['ok'] ) ) : null,
		'groups'      => $groups,
	);
};

/** Riadky form-table a malé formuláre z dát sync.js. */
$conv_rows = function ( $rows ) use ( $ws, $jstr, $shown, $rel, $relhtml ): array {
	$out = array();
	foreach ( (array) $rows as $r ) {
		$controls = array();
		foreach ( (array) ( $r['controls'] ?? array() ) as $c ) {
			if ( 'select' === ( $c['tag'] ?? '' ) ) {
				$item = array(
					'tag'     => 'select',
					'name'    => $jstr( $c['name'] ?? '' ),
					'options' => array(),
					'value'   => null,
				);
				foreach ( (array) ( $c['options'] ?? array() ) as $o ) {
					$v                 = $shown( $o[0] ?? '' );
					$v                 = 'worker_id' === $item['name'] && '0' !== $v ? $rel( 'workers', $v ) : $v;
					$item['options'][] = array( $v, $ws( $shown( $o[1] ?? '' ) ) );
					if ( ! empty( $o[2] ) ) {
						$item['value'] = $v;
					}
				}
			} elseif ( 'checkbox' === ( $c['type'] ?? '' ) ) {
				$item = array(
					'tag'     => 'input',
					'name'    => $jstr( $c['name'] ?? '' ),
					'type'    => 'checkbox',
					'value'   => $relhtml( $jstr( $c['value'] ?? '' ) ),
					'checked' => ! empty( $c['checked'] ),
					'label'   => $ws( ' ' . $jstr( $c['label'] ?? '' ) ),
				);
			} else {
				$item = array(
					'tag'  => 'input',
					'name' => $jstr( $c['name'] ?? '' ),
				);
				foreach ( array( 'type', 'class', 'placeholder', 'autocomplete', 'readonly', 'onfocus' ) as $a ) {
					if ( array_key_exists( $a, $c ) && null !== $c[ $a ] ) {
						$item[ $a ] = $jstr( $c[ $a ] );
					}
				}
				// Parser libxml vráti pre holý atribút readonly hodnotu readonly.
				if ( isset( $item['readonly'] ) && '' === $item['readonly'] ) {
					$item['readonly'] = 'readonly';
				}
				$item['value'] = $relhtml( array_key_exists( 'value', $c ) && null !== $c['value'] ? $shown( $c['value'] ) : '' );
			}
			$controls[] = $item;
		}
		$out[] = array(
			'label'    => $ws( $jstr( $r['label'] ?? '' ) ),
			'controls' => $controls,
			'help'     => array_map( fn( $p ) => array( $ws( $shown( $p[0] ?? '' ) ), $jstr( $p[1] ?? '' ) ), (array) ( $r['help'] ?? array() ) ),
		);
	}
	return $out;
};
$conv_button = function ( array $b, $id ) use ( $ws, $jstr, $rel ): array {
	$item = array(
		'action'  => 'rezervacie_sync_' . $jstr( $b['action'] ?? '' ),
		'id'      => $rel( 'calendars', $jstr( $id ) ),
		'label'   => $ws( $jstr( $b['label'] ?? '' ) ),
		'class'   => $jstr( $b['class'] ?? '' ),
		'nonce'   => 'rest',
		'referer' => false,
		'method'  => 'post',
		'to'      => '',
	);
	if ( ! empty( $b['confirm'] ) ) {
		$item['confirm'] = $jstr( $b['confirm'] );
	}
	return $item;
};
$conv_sync = function ( array $d ) use ( $ws, $jstr, $shown, $rel, $relhtml, $html, $conv_rows, $conv_button ): array {
	$n   = $d['notice'] ?? null;
	$res = array(
		'title'  => $ws( $jstr( $d['title'] ?? '' ) ),
		'notice' => $n ? array( 'notice notice-' . ( 'error' === ( $n['type'] ?? '' ) ? 'error' : 'success' ), $ws( $shown( $n['text'] ?? '' ) ) ) : null,
	);
	if ( 'form' === ( $d['view'] ?? '' ) ) {
		$hd          = (array) ( $d['hidden'] ?? array() );
		$s           = (array) ( $d['submit'] ?? array() );
		$back        = (array) ( $d['back'] ?? array() );
		$res['form'] = array(
			'heading' => $ws( $shown( $d['heading'] ?? '' ) ),
			'to'      => '',
			'nonce'   => 'rest',
			'referer' => null,
			'hidden'  => array(
				'action'   => $jstr( $hd['action'] ?? '' ),
				'id'       => $rel( 'calendars', $jstr( $hd['calendar_id'] ?? '' ) ),
				'provider' => $shown( $hd['provider'] ?? '' ),
			),
			'rows'    => $conv_rows( $d['rows'] ?? array() ),
			'submit'  => array( $jstr( $s[0] ?? '' ), $jstr( $s[1] ?? '' ) ),
			'back'    => array( $ws( $jstr( $back['label'] ?? '' ) ), $relhtml( $shown( $back['url'] ?? '' ) ) ),
		);
		return $res;
	}
	$res['intro']   = $ws( $jstr( $d['intro'] ?? '' ) );
	$res['add']     = array_map( fn( $a ) => array( $ws( $jstr( $a['label'] ?? '' ) ), $relhtml( $shown( $a['url'] ?? '' ) ), $jstr( $a['class'] ?? '' ) ), (array) ( $d['add'] ?? array() ) );
	$res['connect'] = ! empty( $d['connect'] ) ? array( $conv_button( (array) $d['connect'], '0' ) ) : array();
	$res['columns'] = array_map( fn( $c ) => $ws( $jstr( $c ) ), (array) ( $d['columns'] ?? array() ) );
	$res['rows']    = array();
	foreach ( (array) ( $d['rows'] ?? array() ) as $c ) {
		$res['rows'][] = array(
			'name'      => $ws( $shown( $c['name'] ?? '' ) ),
			'href'      => $relhtml( $shown( $c['url'] ?? '' ) ),
			'disabled'  => $ws( $jstr( $c['disabled'] ?? '' ) ),
			'type'      => $ws( $shown( $c['type'] ?? '' ) ),
			'worker'    => $ws( $shown( $c['worker'] ?? '' ) ),
			'direction' => $ws( $shown( $c['direction'] ?? '' ) ),
			'last_sync' => preg_replace( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/', 'TIME', $ws( $shown( $c['last_sync'] ?? '' ) ) ),
			'error'     => ! empty( $c['error'] ) ? array( $ws( $shown( $c['error'] ) ), 'color:#b32d2e' ) : null,
			'buttons'   => array_map( fn( $b ) => $conv_button( (array) $b, $c['calendar_id'] ?? '' ), (array) ( $c['buttons'] ?? array() ) ),
			'td_style'  => 'white-space:nowrap',
		);
	}
	$res['empty']      = $res['rows'] ? null : $ws( $jstr( $d['empty'] ?? '' ) );
	$g                 = (array) ( $d['google_app'] ?? array() );
	$gs                = (array) ( $g['submit'] ?? array() );
	$res['google_app'] = array(
		'heading' => $ws( $jstr( $g['heading'] ?? '' ) ),
		'info'    => $html( $jstr( $g['info'] ?? '' ) ),
		'nonce'   => 'rest',
		'rows'    => $conv_rows( $g['rows'] ?? array() ),
		'submit'  => array( $jstr( $gs[0] ?? '' ), $jstr( $gs[1] ?? '' ) ),
	);
	$f            = (array) ( $d['feeds'] ?? array() );
	$res['feeds'] = array(
		'heading' => $ws( $jstr( $f['heading'] ?? '' ) ),
		'intro'   => $ws( $jstr( $f['intro'] ?? '' ) ),
		'rows'    => $conv_rows( $f['rows'] ?? array() ),
	);
	return $res;
};

/* ---------- čítanie starých stránok ---------- */

/** Zoznam rezervácií: hlavička, filtre, stĺpce, riadky s akciami a stránkovanie. */
$parse_bookings = function ( string $h ) use ( $dom, $q1, $text, $inner, $relhtml, $rel ): array {
	[ $doc, $x ] = $dom( $h );
	$wrap        = $q1( $x, '//div[contains(@class,"wrap")]' );
	$head        = array();
	foreach ( $x->query( './/a[contains(@class,"page-title-action")]', $wrap ) as $a ) {
		$item = array( 'label' => $text( $a ) );
		if ( $a->hasAttribute( 'data-rzv-new' ) ) {
			$item['op'] = 'new';
		} else {
			parse_str( (string) wp_parse_url( html_entity_decode( $a->getAttribute( 'href' ) ), PHP_URL_QUERY ), $qv );
			$item['op']    = 'export';
			$item['query'] = array_map( fn( $v ) => is_string( $v ) ? $relhtml( $v ) : $v, $qv );
			if ( isset( $item['query']['_wpnonce'] ) ) {
				$item['query']['_wpnonce'] = 'NONCE';
			}
			foreach ( array( 'worker_id' => 'workers', 'service_id' => 'services', 'customer_id' => 'customers' ) as $k => $t ) {
				if ( isset( $item['query'][ $k ] ) ) {
					$item['query'][ $k ] = $rel( $t, $item['query'][ $k ] );
				}
			}
		}
		$head[] = $item;
	}
	$form    = $q1( $x, './/form[contains(@class,"rzv-filters")]', $wrap );
	$filters = array( 'hidden' => array() );
	foreach ( $x->query( './input[@type="hidden"]', $form ) as $i ) {
		$filters['hidden'][ $i->getAttribute( 'name' ) ] = 'customer_id' === $i->getAttribute( 'name' ) ? $rel( 'customers', $i->getAttribute( 'value' ) ) : $i->getAttribute( 'value' );
	}
	$strong                     = $q1( $x, './strong', $form );
	$filters['customer_label']  = $strong ? $text( $strong ) : null;
	foreach ( $x->query( './/input[@type="date" or @type="search"]', $form ) as $i ) {
		$filters[ $i->getAttribute( 'name' ) ] = $relhtml( $i->getAttribute( 'value' ) );
		if ( $i->hasAttribute( 'placeholder' ) ) {
			$filters['q_placeholder'] = $i->getAttribute( 'placeholder' );
		}
	}
	$filters['labels'] = array_map( fn( $l ) => $text( $l ), iterator_to_array( $x->query( './label', $form ) ) );
	$sel_table         = array(
		'worker_id'  => 'workers',
		'service_id' => 'services',
	);
	foreach ( $x->query( './select', $form ) as $s ) {
		$name = $s->getAttribute( 'name' );
		$opts = array();
		$val  = null;
		foreach ( $x->query( './option', $s ) as $o ) {
			$v      = $o->getAttribute( 'value' );
			$v      = isset( $sel_table[ $name ] ) && '' !== $v ? $rel( $sel_table[ $name ], $v ) : $v;
			$opts[] = array( $v, $text( $o ) );
			if ( $o->hasAttribute( 'selected' ) ) {
				$val = $v;
			}
		}
		$filters[ $name ] = array(
			'options' => $opts,
			'value'   => $val,
		);
	}
	$filters['button'] = $text( $q1( $x, './button', $form ) );
	$clear             = $q1( $x, './a', $form );
	$filters['clear']  = array( $text( $clear ), $relhtml( $clear->getAttribute( 'href' ) ) );
	$columns           = array_map( fn( $th ) => $text( $th ), iterator_to_array( $x->query( './/table[contains(@class,"rzv-table")]/thead/tr/th', $wrap ) ) );
	$rows              = array();
	$empty             = null;
	foreach ( $x->query( './/table[contains(@class,"rzv-table")]/tbody/tr', $wrap ) as $tr ) {
		$tds = $x->query( './td', $tr );
		if ( 1 === $tds->length && $tds->item( 0 )->hasAttribute( 'colspan' ) ) {
			$empty = $text( $tds->item( 0 ) );
			continue;
		}
		$cells = array();
		for ( $i = 0; $i < $tds->length - 1; $i++ ) {
			$cells[] = $relhtml( $inner( $tds->item( $i ) ) );
		}
		$id      = null;
		$actions = array();
		foreach ( $x->query( './/a', $tds->item( $tds->length - 1 ) ) as $a ) {
			if ( $a->hasAttribute( 'data-rzv-edit' ) ) {
				$id        = $rel( 'bookings', $a->getAttribute( 'data-rzv-edit' ) );
				$actions[] = array(
					'op'    => 'edit',
					'label' => $text( $a ),
				);
				continue;
			}
			parse_str( (string) wp_parse_url( html_entity_decode( $a->getAttribute( 'href' ) ), PHP_URL_QUERY ), $qv );
			$actions[] = array(
				'op'     => $qv['action'] ?? '?',
				'id'     => $rel( 'bookings', $qv['id'] ?? 0 ),
				'status' => $qv['status'] ?? null,
				'notify' => $qv['notify'] ?? null,
				'nonce'  => isset( $qv['_wpnonce'] ) && wp_verify_nonce( $qv['_wpnonce'], 'rzv_status_' . ( $qv['id'] ?? 0 ) ) ? 'ok' : 'bad',
				'label'  => $text( $a ),
				'class'  => $a->getAttribute( 'class' ),
			);
		}
		$rows[] = array(
			'id'      => $id,
			'status'  => str_replace( 'rzv-badge rzv-badge--', '', (string) $q1( $x, './/span[contains(@class,"rzv-badge--")]', $tds->item( 6 ) )?->getAttribute( 'class' ) ),
			'cells'   => $cells,
			'actions' => $actions,
		);
	}
	$nav   = $q1( $x, './/div[contains(@class,"tablenav-pages")]', $wrap );
	$pages = array();
	foreach ( $x->query( './/*[contains(@class,"page-numbers")]', $nav ) as $pn ) {
		$pages[] = array_filter(
			array(
				'text'    => $text( $pn ),
				'href'    => $pn->hasAttribute( 'href' ) ? $relhtml( $pn->getAttribute( 'href' ) ) : null,
				'current' => false !== strpos( $pn->getAttribute( 'class' ), 'current' ),
				'kind'    => trim( str_replace( array( 'page-numbers', 'current' ), '', $pn->getAttribute( 'class' ) ) ),
			),
			fn( $v ) => null !== $v && '' !== $v
		);
	}
	return array(
		'title'   => $text( $q1( $x, './/h1', $wrap ) ),
		'head'    => $head,
		'filters' => $filters,
		'columns' => $columns,
		'rows'    => $rows,
		'empty'   => $empty,
		'total'   => $text( $q1( $x, './/span[contains(@class,"displaying-num")]', $nav ) ),
		'pages'   => $pages,
	);
};

/** Čakacia listina: upozornenie, stĺpce a riadky s odkazom Zmazať. */
$parse_waitlist = function ( string $h ) use ( $dom, $q1, $text, $inner, $relhtml, $rel ): array {
	[ , $x ] = $dom( $h );
	$wrap    = $q1( $x, '//div[contains(@class,"wrap")]' );
	$notice  = $q1( $x, './div[contains(@class,"notice")]', $wrap );
	$rows    = array();
	$empty   = null;
	foreach ( $x->query( './/table/tbody/tr', $wrap ) as $tr ) {
		$tds = $x->query( './td', $tr );
		if ( 1 === $tds->length ) {
			$empty = $text( $tds->item( 0 ) );
			continue;
		}
		$cells = array();
		for ( $i = 0; $i < $tds->length - 1; $i++ ) {
			$cells[] = $inner( $tds->item( $i ) );
		}
		$a = $q1( $x, './/a', $tds->item( $tds->length - 1 ) );
		parse_str( (string) wp_parse_url( html_entity_decode( $a->getAttribute( 'href' ) ), PHP_URL_QUERY ), $qv );
		$rows[] = array(
			'id'      => $rel( 'waitlist', $qv['del'] ?? 0 ),
			'cells'   => $cells,
			'actions' => array(
				array(
					'op'    => 'delete',
					'label' => $text( $a ),
					'class' => $a->getAttribute( 'class' ),
					'page'  => $qv['page'] ?? null,
					'nonce' => isset( $qv['_wpnonce'] ) && wp_verify_nonce( $qv['_wpnonce'], 'rzv_wl_' . ( $qv['del'] ?? 0 ) ) ? 'ok' : 'bad',
				),
			),
		);
	}
	return array(
		'title'   => $text( $q1( $x, './h1', $wrap ) ),
		'notice'  => $notice ? array( $notice->getAttribute( 'class' ), $relhtml( $inner( $notice ) ) ) : null,
		'columns' => array_map( fn( $th ) => $text( $th ), iterator_to_array( $x->query( './/table/thead/tr/th', $wrap ) ) ),
		'rows'    => $rows,
		'empty'   => $empty,
	);
};

/** Hodnotenia: upozornenia, priemery, filtre, riadky s odpoveďou a akciami. */
$parse_ratings = function ( string $h ) use ( $dom, $q1, $text, $inner, $relhtml, $rel ): array {
	[ , $x ] = $dom( $h );
	$wrap    = $q1( $x, '//div[contains(@class,"wrap")]' );
	$notices = array();
	foreach ( $x->query( './div[contains(@class,"notice")]', $wrap ) as $n ) {
		$notices[] = array( $n->getAttribute( 'class' ), $relhtml( $inner( $n ) ) );
	}
	$kpis = array();
	foreach ( $x->query( './/div[contains(@class,"rzv-kpi")][not(contains(@class,"rzv-kpis"))]', $wrap ) as $k ) {
		$kpis[] = array( $text( $q1( $x, './span', $k ) ), $text( $q1( $x, './strong', $k ) ), $text( $q1( $x, './small', $k ) ) );
	}
	$links = array();
	foreach ( $x->query( './/ul[contains(@class,"subsubsub")]/li', $wrap ) as $li ) {
		$a       = $q1( $x, './a', $li );
		$links[] = array(
			'label'   => $text( $a ),
			'href'    => $relhtml( $a->getAttribute( 'href' ) ),
			'current' => 'current' === $a->getAttribute( 'class' ),
			'sep'     => $text( $li ) !== $text( $a ),
		);
	}
	$rows  = array();
	$empty = null;
	foreach ( $x->query( './/table/tbody/tr', $wrap ) as $tr ) {
		$tds = $x->query( './td', $tr );
		if ( 1 === $tds->length ) {
			$empty = $text( $tds->item( 0 ) );
			continue;
		}
		$td0     = $tds->item( 0 );
		$comment = $q1( $x, './p[not(@class)]', $td0 );
		$shown   = $q1( $x, './p[contains(@class,"rzv-muted")]', $td0 );
		$form    = $q1( $x, './/details/form', $td0 );
		$nonce   = $q1( $x, './input[@name="_wpnonce"]', $form );
		$rid     = (int) $q1( $x, './input[@name="reply_id"]', $form )->getAttribute( 'value' );
		$referer = $q1( $x, './input[@name="_wp_http_referer"]', $form );
		$actions = array();
		foreach ( $x->query( './/a', $tds->item( $tds->length - 1 ) ) as $a ) {
			parse_str( (string) wp_parse_url( html_entity_decode( $a->getAttribute( 'href' ) ), PHP_URL_QUERY ), $qv );
			$item = array(
				'op'    => $qv['rate_do'] ?? '?',
				'id'    => $rel( 'ratings', $qv['id'] ?? 0 ),
				'label' => $text( $a ),
				'keeps' => array_values( array_diff( array_keys( $qv ), array( 'rate_do', 'id', '_wpnonce' ) ) ),
				'nonce' => isset( $qv['_wpnonce'] ) && wp_verify_nonce( $qv['_wpnonce'], 'rzv_rating_' . ( $qv['id'] ?? 0 ) ) ? 'ok' : 'bad',
			);
			if ( preg_match( "/confirm\\('(.*)'\\)/s", $a->getAttribute( 'onclick' ), $m ) ) {
				$item['confirm'] = stripslashes( $m[1] );
			}
			$actions[] = $item;
		}
		$rows[] = array(
			'id'      => $rel( 'ratings', $rid ),
			'stars'   => $text( $q1( $x, './span[contains(@class,"rzv-stars-admin")]', $td0 ) ),
			'comment' => $comment ? $inner( $comment ) : null,
			'reply'   => array(
				'toggle'  => $text( $q1( $x, './/details/summary', $td0 ) ),
				'value'   => $q1( $x, './textarea', $form )->textContent,
				'rows'    => $q1( $x, './textarea', $form )->getAttribute( 'rows' ),
				'button'  => $text( $q1( $x, './button', $form ) ),
				'nonce'   => $nonce && wp_verify_nonce( $nonce->getAttribute( 'value' ), 'rzv_reply_' . $rid ) ? 'ok' : 'bad',
				'referer' => $referer ? $relhtml( $referer->getAttribute( 'value' ) ) : null,
				'shown'   => $shown ? $text( $shown ) : null,
			),
			'cells'   => array( $inner( $tds->item( 1 ) ), $inner( $tds->item( 2 ) ), $inner( $tds->item( 3 ) ) ),
			'actions' => $actions,
		);
	}
	return array(
		'title'       => $text( $q1( $x, './h1', $wrap ) ),
		'notices'     => $notices,
		'kpis'        => $kpis,
		'description' => $inner( $q1( $x, './p[contains(@class,"description")]', $wrap ) ),
		'filters'     => $links,
		'columns'     => array_map( fn( $th ) => $text( $th ), iterator_to_array( $x->query( './/table/thead/tr/th', $wrap ) ) ),
		'rows'        => $rows,
		'empty'       => $empty,
	);
};

/** Kontrola: skupiny podľa úrovne a riadky s rýchlou opravou a odkazom. */
$parse_health = function ( string $h ) use ( $dom, $q1, $text, $inner, $relhtml, $rel, $type_table ): array {
	[ , $x ] = $dom( $h );
	$wrap    = $q1( $x, '//div[contains(@class,"wrap")]' );
	$ok      = $q1( $x, './div[contains(@class,"notice-success")]', $wrap );
	$groups  = array();
	foreach ( $x->query( './h2', $wrap ) as $h2 ) {
		$table = $h2->nextSibling;
		while ( $table && ! ( $table instanceof DOMElement && 'table' === $table->tagName ) ) {
			$table = $table->nextSibling;
		}
		$rows = array();
		foreach ( $x->query( './tbody/tr', $table ) as $tr ) {
			$tds   = $x->query( './td', $tr );
			$fix   = $tds->item( 3 );
			$form  = $q1( $x, './form', $fix );
			$link  = $q1( $x, './a', $fix );
			$quick = null;
			if ( $form ) {
				$inp   = $q1( $x, './input', $form );
				$t     = $form->getAttribute( 'data-type' );
				$quick = array(
					'type'   => $t,
					'id'     => isset( $type_table[ $t ] ) ? $rel( $type_table[ $t ], $form->getAttribute( 'data-id' ) ) : (int) $form->getAttribute( 'data-id' ),
					'field'  => $form->getAttribute( 'data-field' ),
					'input'  => array( $inp->getAttribute( 'type' ), $inp->getAttribute( 'min' ), $inp->getAttribute( 'step' ), $inp->getAttribute( 'class' ), $inp->hasAttribute( 'required' ) ),
					'unit'   => trim( (string) $form->childNodes->item( 1 )?->textContent ),
					'button' => $text( $q1( $x, './button', $form ) ),
				);
			}
			$rows[] = array(
				'what'    => $text( $tds->item( 0 ) ),
				'name'    => $inner( $tds->item( 1 ) ),
				'problem' => $text( $tds->item( 2 ) ),
				'quick'   => $quick,
				'link'    => $link ? array( $text( $link ), $relhtml( $link->getAttribute( 'href' ) ), $link->getAttribute( 'class' ) ) : null,
				'fix_raw' => $relhtml( $inner( $fix ) ),
			);
		}
		$groups[] = array(
			'heading' => $text( $h2 ),
			'class'   => $h2->getAttribute( 'class' ),
			'columns' => array_map( fn( $th ) => array( $text( $th ), $th->getAttribute( 'style' ) ), iterator_to_array( $x->query( './thead/tr/th', $table ) ) ),
			'rows'    => $rows,
		);
	}
	return array(
		'title'       => $text( $q1( $x, './h1', $wrap ) ),
		'description' => $text( $q1( $x, './p[contains(@class,"description")]', $wrap ) ),
		'ok'          => $ok ? $text( $ok ) : null,
		'groups'      => $groups,
	);
};

/** Ovládacie prvky v bunke formulára (input, select, textarea, label). */
$controls = function ( DOMXPath $x, DOMNode $td ) use ( $text, $relhtml, $rel ): array {
	$out = array();
	foreach ( $x->query( './/input|.//select|.//textarea', $td ) as $el ) {
		$c = array(
			'tag'  => $el->tagName,
			'name' => $el->getAttribute( 'name' ),
		);
		foreach ( array( 'type', 'class', 'placeholder', 'autocomplete', 'readonly', 'onfocus' ) as $a ) {
			if ( $el->hasAttribute( $a ) ) {
				$c[ $a ] = $el->getAttribute( $a );
			}
		}
		if ( 'select' === $el->tagName ) {
			$c['options'] = array();
			$c['value']   = null;
			foreach ( $x->query( './option', $el ) as $o ) {
				$v              = $o->getAttribute( 'value' );
				$v              = 'worker_id' === $c['name'] && '0' !== $v ? $rel( 'workers', $v ) : $v;
				$c['options'][] = array( $v, $text( $o ) );
				if ( $o->hasAttribute( 'selected' ) ) {
					$c['value'] = $v;
				}
			}
		} elseif ( 'textarea' === $el->tagName ) {
			$c['value'] = $el->textContent;
		} else {
			$c['value'] = $relhtml( $el->getAttribute( 'value' ) );
			if ( 'checkbox' === $el->getAttribute( 'type' ) ) {
				$c['checked'] = $el->hasAttribute( 'checked' );
				$c['label']   = $text( $el->parentNode );
			}
		}
		$out[] = $c;
	}
	return $out;
};

/** Malé formuláre s jedným tlačidlom (admin-post rezervacie_sync_*). */
$post_buttons = function ( DOMXPath $x, DOMNode $ctx ) use ( $text, $rel ): array {
	$out = array();
	foreach ( $x->query( './/form[@style="display:inline"]', $ctx ) as $f ) {
		$action = $x->query( './input[@name="action"]', $f )->item( 0 )->getAttribute( 'value' );
		$nonce  = $x->query( './input[@name="_wpnonce"]', $f )->item( 0 );
		$item   = array(
			'action' => $action,
			'id'     => $rel( 'calendars', $x->query( './input[@name="id"]', $f )->item( 0 )->getAttribute( 'value' ) ),
			'label'  => $text( $x->query( './button', $f )->item( 0 ) ),
			'class'  => $x->query( './button', $f )->item( 0 )->getAttribute( 'class' ),
			'nonce'  => $nonce && wp_verify_nonce( $nonce->getAttribute( 'value' ), $action ) ? 'ok' : 'bad',
			'referer' => $x->query( './input[@name="_wp_http_referer"]', $f )->length > 0,
			'method' => $f->getAttribute( 'method' ),
			'to'     => $f->getAttribute( 'action' ),
		);
		if ( $f->hasAttribute( 'onsubmit' ) && preg_match( '/^return confirm\((.*)\)$/s', $f->getAttribute( 'onsubmit' ), $m ) ) {
			$item['confirm'] = json_decode( $m[1] );
		}
		$out[] = $item;
	}
	return $out;
};

/** Riadky tabuľky form-table (popis, ovládacie prvky, nápovedy). */
$form_rows = function ( DOMXPath $x, ?DOMNode $table ) use ( $text, $controls ): array {
	$rows = array();
	if ( ! $table ) {
		return $rows;
	}
	foreach ( $x->query( './/tr', $table ) as $tr ) {
		$td     = $x->query( './td', $tr )->item( 0 );
		$help   = array();
		foreach ( $x->query( './/p[contains(@class,"description")]', $td ) as $p ) {
			$help[] = array( $text( $p ), $p->getAttribute( 'style' ) );
		}
		$rows[] = array(
			'label'    => $text( $x->query( './th', $tr )->item( 0 ) ),
			'controls' => $controls( $x, $td ),
			'help'     => $help,
		);
	}
	return $rows;
};

/** Synchronizácia kalendárov: zoznam, aplikácia Google a odbery, alebo formulár pripojenia. */
$parse_sync = function ( string $h ) use ( $dom, $q1, $text, $inner, $relhtml, $rel, $post_buttons, $form_rows ): array {
	if ( '' === trim( $h ) ) {
		return array( 'empty_output' => true );
	}
	[ , $x ] = $dom( $h );
	$wrap    = $q1( $x, '//div[contains(@class,"wrap")]' );
	$notice  = $q1( $x, './div[contains(@class,"notice")]', $wrap );
	$res     = array(
		'title'  => $text( $q1( $x, './h1', $wrap ) ),
		'notice' => $notice ? array( $notice->getAttribute( 'class' ), $text( $notice ) ) : null,
	);
	$form    = $q1( $x, './form[.//input[@name="action" and @value="rezervacie_sync_save"]]', $wrap );
	if ( $form ) {
		$nonce        = $q1( $x, './input[@name="_wpnonce"]', $form );
		$referer      = $q1( $x, './input[@name="_wp_http_referer"]', $form );
		$back         = $q1( $x, './a', $form );
		$res['form']  = array(
			'heading' => $text( $q1( $x, './h2', $wrap ) ),
			'to'      => $form->getAttribute( 'action' ),
			'nonce'   => $nonce && wp_verify_nonce( $nonce->getAttribute( 'value' ), 'rezervacie_sync_save' ) ? 'ok' : 'bad',
			'referer' => $referer ? $relhtml( $referer->getAttribute( 'value' ) ) : null,
			'hidden'  => array(
				'action'   => $q1( $x, './input[@name="action"]', $form )->getAttribute( 'value' ),
				'id'       => $rel( 'calendars', $q1( $x, './input[@name="id"]', $form )->getAttribute( 'value' ) ),
				'provider' => $q1( $x, './input[@name="provider"]', $form )->getAttribute( 'value' ),
			),
			'rows'    => $form_rows( $x, $q1( $x, './table', $form ) ),
			'submit'  => array( $q1( $x, './/input[@type="submit"]', $form )->getAttribute( 'value' ), $q1( $x, './/input[@type="submit"]', $form )->getAttribute( 'class' ) ),
			'back'    => array( $text( $back ), $relhtml( $back->getAttribute( 'href' ) ) ),
		);
		return $res;
	}
	$ps           = $x->query( './p', $wrap );
	$res['intro'] = $text( $ps->item( 0 ) );
	$links        = array();
	foreach ( $x->query( './a', $ps->item( 1 ) ) as $a ) {
		$links[] = array( $text( $a ), $relhtml( $a->getAttribute( 'href' ) ), $a->getAttribute( 'class' ) );
	}
	$res['add']     = $links;
	// Formulár v odseku HTML parser vysunie za odsek, preto sa hľadá v celej obrazovke.
	$res['connect'] = array_values( array_filter( $post_buttons( $x, $wrap ), fn( $b ) => 'rezervacie_sync_google_connect' === $b['action'] ) );
	$table          = $q1( $x, './table[contains(@class,"widefat")]', $wrap );
	$res['columns'] = array_map( fn( $th ) => $text( $th ), iterator_to_array( $x->query( './thead/tr/th', $table ) ) );
	$res['rows']    = array();
	$res['empty']   = null;
	foreach ( $x->query( './tbody/tr', $table ) as $tr ) {
		$tds = $x->query( './td', $tr );
		if ( 1 === $tds->length ) {
			$res['empty'] = $text( $tds->item( 0 ) );
			continue;
		}
		$a             = $q1( $x, './/a', $tds->item( 0 ) );
		$err           = $q1( $x, './span', $tds->item( 4 ) );
		$res['rows'][] = array(
			'name'      => $text( $a ),
			'href'      => $relhtml( $a->getAttribute( 'href' ) ),
			'disabled'  => $text( $q1( $x, './em', $tds->item( 0 ) ) ),
			'type'      => $text( $tds->item( 1 ) ),
			'worker'    => $text( $tds->item( 2 ) ),
			'direction' => $text( $tds->item( 3 ) ),
			'last_sync' => preg_replace( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/', 'TIME', $text( $tds->item( 4 )->firstChild ) ),
			'error'     => $err ? array( $text( $err ), $err->getAttribute( 'style' ) ) : null,
			'buttons'   => $post_buttons( $x, $tds->item( 5 ) ),
			'td_style'  => $tds->item( 5 )->getAttribute( 'style' ),
		);
	}
	$h2s      = $x->query( './h2', $wrap );
	$gform    = $q1( $x, './form[.//input[@name="action" and @value="rezervacie_sync_google_app"]]', $wrap );
	$gnonce   = $q1( $x, './input[@name="_wpnonce"]', $gform );
	$res['google_app'] = array(
		'heading' => $text( $h2s->item( 0 ) ),
		'info'    => $relhtml( $inner( $h2s->item( 0 )->nextSibling ) ),
		'nonce'   => $gnonce && wp_verify_nonce( $gnonce->getAttribute( 'value' ), 'rezervacie_sync_google_app' ) ? 'ok' : 'bad',
		'rows'    => $form_rows( $x, $q1( $x, './table', $gform ) ),
		'submit'  => array( $q1( $x, './/input[@type="submit"]', $gform )->getAttribute( 'value' ), $q1( $x, './/input[@type="submit"]', $gform )->getAttribute( 'class' ) ),
	);
	$feeds    = $x->query( './table[contains(@class,"form-table")]', $wrap );
	$res['feeds'] = array(
		'heading' => $text( $h2s->item( 1 ) ),
		'intro'   => $text( $h2s->item( 1 )->nextSibling ),
		'rows'    => $form_rows( $x, $feeds->item( $feeds->length - 1 ) ),
	);
	return $res;
};

/* ---------- obrazovky v jednotnom tvare ---------- */

$bookings_list = function ( array $get ) use ( $is_rest, $call, $conv_bookings, $capture, $parse_bookings ): array {
	$uri = '/wp-admin/admin.php?' . http_build_query( array( 'page' => 'rzv-bookings' ) + $get );
	if ( $is_rest( 'rzv-bookings' ) ) {
		[ $st, $d ] = $call( 'GET', '/admin/bookings', $get );
		return 200 === $st ? $conv_bookings( $d, $uri ) : array( 'status' => $st, 'error' => $d );
	}
	[ $h ] = $capture( array( Rezervacie\Admin\Bookings::class, 'render' ), array( 'page' => 'rzv-bookings' ) + $get, $uri );
	return $parse_bookings( $h );
};
$waitlist_list = function ( array $get ) use ( $is_rest, $call, $conv_waitlist, $capture, $parse_waitlist ): array {
	if ( $is_rest( 'rzv-waitlist' ) ) {
		[ $st, $d ] = $call( 'GET', '/admin/waitlist', $get );
		return 200 === $st ? $conv_waitlist( $d ) : array( 'status' => $st, 'error' => $d );
	}
	[ $h, $res ] = $capture( array( Rezervacie\Admin\Bookings::class, 'render_waitlist' ), array( 'page' => 'rzv-waitlist' ) + $get, '/wp-admin/admin.php?page=rzv-waitlist' );
	return 'returned' === $res['outcome'] ? $parse_waitlist( $h ) : $res;
};
$ratings_list = function ( array $get ) use ( $is_rest, $call, $conv_ratings, $capture, $parse_ratings ): array {
	if ( $is_rest( 'rzv-ratings' ) ) {
		[ $st, $d ] = $call( 'GET', '/admin/ratings', $get );
		return 200 === $st ? $conv_ratings( $d ) : array( 'status' => $st, 'error' => $d );
	}
	$uri = '/wp-admin/admin.php?' . http_build_query( array( 'page' => 'rzv-ratings' ) + $get );
	[ $h ] = $capture( array( Rezervacie\Admin\Extras::class, 'render_ratings' ), array( 'page' => 'rzv-ratings' ) + $get, $uri );
	return $parse_ratings( $h );
};
/** Menu Kontrola s bublinou počtu chýb a upozornení. */
$bubble = function (): ?array {
	global $submenu;
	$submenu = array();
	Rezervacie\Admin\Catalog::menu( 'bottom' );
	foreach ( $submenu['rzv-calendar'] ?? array() as $it ) {
		if ( 'rzv-health' === $it[2] ) {
			return array(
				'menu'  => $it[0],
				'cap'   => $it[1],
				'title' => $it[3],
			);
		}
	}
	return null;
};
$health_page = function () use ( $is_rest, $call, $conv_health, $capture, $parse_health, $bubble, $rel, $type_table, $relhtml ): array {
	$issues = array_map(
		fn( $i ) => array(
			'level' => $i['level'],
			'code'  => $i['code'],
			'type'  => $i['type'],
			'id'    => isset( $type_table[ $i['type'] ] ) ? $rel( $type_table[ $i['type'] ], $i['id'] ) : $i['id'],
			'title' => $i['title'],
			'msg'   => $i['msg'],
			'url'   => $relhtml( $i['url'] ),
			'quick' => $i['quick'],
			'value' => $i['value'],
		),
		Rezervacie\Health::issues( true )
	);
	$data   = array(
		'issues' => $issues,
		'counts' => Rezervacie\Health::counts(),
		'menu'   => $bubble(),
	);
	if ( $is_rest( 'rzv-health' ) ) {
		[ $st, $d ] = $call( 'GET', '/admin/health' );
		return $data + array( 'page' => 200 === $st ? $conv_health( $d ) : array( 'status' => $st, 'error' => $d ) );
	}
	[ $h ] = $capture( array( Rezervacie\Admin\Catalog::class, 'render_health' ), array( 'page' => 'rzv-health' ), '/wp-admin/admin.php?page=rzv-health' );
	return $data + array( 'page' => $parse_health( $h ) );
};
$sync_page = function ( array $get ) use ( $is_rest, $call, $conv_sync, $capture, $parse_sync ): array {
	if ( $is_rest( 'rzv-sync' ) ) {
		[ $st, $d ] = isset( $get['edit'] ) ? $call( 'GET', '/admin/sync/form', array( 'id' => (int) $get['edit'], 'provider' => (string) ( $get['provider'] ?? '' ) ) ) : $call( 'GET', '/admin/sync' );
		return 200 === $st ? $conv_sync( $d ) : array( 'status' => $st, 'error' => $d );
	}
	$uri = '/wp-admin/admin.php?' . http_build_query( array( 'page' => 'rzv-sync' ) + $get );
	[ $h ] = $capture( array( Rezervacie\Admin\Calendars::class, 'render' ), array( 'page' => 'rzv-sync' ) + $get, $uri );
	return $parse_sync( $h );
};

/* ---------- test ---------- */

$wpdb->query( 'START TRANSACTION' );
// Vnorená transakcia jadra (Bridge\Db::transaction) nesmie urobiť COMMIT.
$conn  = Rezervacie\Bridge\Wp::kernel()->db();
$depth = property_exists( $conn, 'depth' ) ? new ReflectionProperty( $conn, 'depth' ) : null;
if ( $depth ) {
	$depth->setAccessible( true );
	$depth->setValue( $conn, 1 );
}
try {
	foreach ( $clear as $t ) {
		$wpdb->query( 'DELETE FROM ' . $tbl( $t ) );
	}
	delete_transient( 'rzv_sync_msg_1' );
	delete_transient( 'rzv_sync_msg_0' );
	update_option( Rezervacie\Cennik::OPTION, array( 'enabled' => 0 ), false );
	update_option(
		Prenota\Core\Calendar\Sync\Manager::OPTION,
		array(
			'google_client_id'     => '',
			'google_client_secret' => '',
			'feed_secret'          => 'f18-feed-secret-0123456789abcdefghijklmnop',
		)
	);
	$page_id = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'publish',
			'post_title'  => 'F18 Rezervácia',
			'post_content' => '[rezervacie]',
		)
	);
	Rezervacie\Settings::set( 'booking_page', $page_id );
	Rezervacie\Settings::set( 'waitlist', 1 );
	Rezervacie\Settings::set( 'waitlist_auto', 1 );
	Rezervacie\Settings::set( 'ratings_enabled', 1 );
	$ins = function ( string $t, array $r ) use ( $wpdb, $tbl ): int {
		$wpdb->insert( $tbl( $t ), $r );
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
	$hours = wp_json_encode(
		array(
			'custom' => false,
		)
	);

	/* Katalóg, pracovníci a zákazníci. */
	$K1 = $ins( 'categories', array( 'name' => 'Masáže', 'priority' => 1, 'visible' => 1 ) );
	$R1 = $ins( 'resources', array( 'name' => 'Salónik', 'quantity' => 1, 'active' => 1 ) );
	$W1 = $ins( 'workers', array( 'name' => 'Eva Krásna', 'email' => 'eva@example.com', 'skill_mode' => 'manual', 'hours' => $hours, 'active' => 1, 'visible' => 1, 'priority' => 2 ) );
	$W2 = $ins( 'workers', array( 'name' => 'Ján Nový', 'email' => 'jan@example.com', 'skill_mode' => 'manual', 'hours' => $hours, 'active' => 1, 'visible' => 1, 'priority' => 1 ) );
	$W3 = $ins( 'workers', array( 'name' => 'Oto Neaktívny', 'skill_mode' => 'manual', 'hours' => $hours, 'active' => 0, 'priority' => 0 ) );
	$S1 = $ins( 'services', array( 'name' => 'Masáž chrbta', 'kind' => 'service', 'category_id' => $K1, 'duration' => 60, 'price' => 40, 'priority' => 3, 'active' => 1, 'visible' => 1, 'capacity' => 1, 'auto_confirm' => 1 ) );
	$S2 = $ins( 'services', array( 'name' => 'Pleťové <ošetrenie>', 'kind' => 'service', 'category_id' => $K1, 'duration' => 45, 'price' => 30, 'priority' => 2, 'active' => 1, 'visible' => 1, 'capacity' => 1 ) );
	$S3 = $ins( 'services', array( 'name' => 'Prenájom salónika', 'kind' => 'rental', 'duration' => 120, 'price' => 50, 'priority' => 1, 'active' => 1, 'visible' => 1, 'capacity' => 1 ) );
	$link( 'service_worker', 'service_id', $S1, 'worker_id', $W1 );
	$link( 'service_worker', 'service_id', $S1, 'worker_id', $W2 );
	$link( 'service_worker', 'service_id', $S2, 'worker_id', $W2 );
	$link( 'service_resource', 'service_id', $S3, 'resource_id', $R1 );
	$T1 = $ins( 'tags', array( 'name' => 'VIP', 'color' => '#ffcc00', 'priority' => 2 ) );
	$T2 = $ins( 'tags', array( 'name' => 'Alergia', 'color' => '', 'alert' => 1, 'priority' => 1 ) );
	$C1 = $ins( 'customers', array( 'first_name' => 'Jana', 'last_name' => 'Nováková', 'email' => 'jana@example.com', 'phone' => '+421905000111', 'marketing' => 1, 'note' => 'Stála', 'created_at' => '2026-01-01 10:00:00' ) );
	$C2 = $ins( 'customers', array( 'first_name' => 'Peter', 'last_name' => 'Blokovaný "P"', 'email' => 'peter@example.com', 'phone' => '0905 111 222', 'blocked' => 1, 'created_at' => '2026-01-02 10:00:00' ) );
	$C3 = $ins( 'customers', array( 'first_name' => 'Zuzana', 'last_name' => '100% Aková; s bodkočiarkou', 'email' => '', 'phone' => '0905 222 333', 'created_at' => '2026-01-03 10:00:00' ) );
	$C4 = $ins( 'customers', array( 'first_name' => '', 'last_name' => '', 'email' => 'bezmena@example.com', 'created_at' => '2026-01-04 10:00:00' ) );
	$link( 'customer_tag', 'customer_id', $C1, 'tag_id', $T1 );
	$link( 'customer_tag', 'customer_id', $C1, 'tag_id', $T2 );
	Rezervacie\Tags::flush();

	/* Zľavový kód a poukážka pre vrátenie a obnovenie pri zmene stavu. */
	$CP1 = $ins( 'coupons', array( 'code' => 'LETO10', 'type' => 'percent', 'value' => 10, 'uses' => 2, 'active' => 1, 'created_at' => '2026-01-01 00:00:00' ) );
	$V1  = $ins( 'vouchers', array( 'code' => 'F18-POUK', 'token' => 'f18vouchertoken', 'kind' => 'value', 'name' => 'Poukážka 30 €', 'initial_value' => 30, 'balance' => 10, 'status' => 'active', 'valid_to' => '2099-12-31', 'source' => 'admin', 'created_at' => '2026-01-01 00:00:00' ) );

	/* Rezervácie v rôznych stavoch a stavoch platby. */
	$bk = function ( string $key, array $r ) use ( $ins, $C1, $S1, $W1 ): int {
		return $ins(
			'bookings',
			$r + array(
				'token'       => 'f18' . $key . str_repeat( 'x', 20 ),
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
	$B1  = $bk( 'b1', array( 'start_at' => '2099-03-02 09:00:00', 'end_at' => '2099-03-02 10:00:00', 'note' => 'Prosím <ticho>', 'addons' => wp_json_encode( array( array( 'id' => 1, 'name' => 'Aróma', 'price' => 5, 'duration' => 10 ), array( 'id' => 2, 'name' => 'Zábal & teplo', 'price' => 3, 'duration' => 5 ) ) ), 'answers' => wp_json_encode( array( array( 'label' => 'Tehotná?', 'value' => 'Nie' ), array( 'label' => 'Poznámka', 'value' => "Riadok 1\nRiadok 2" ) ) ), 'price' => 48 ) );
	$B2  = $bk( 'b2', array( 'customer_id' => $C2, 'service_id' => $S2, 'worker_id' => $W2, 'start_at' => '2099-03-03 10:00:00', 'end_at' => '2099-03-03 10:45:00', 'status' => 'confirmed', 'price' => 30, 'paid' => 10, 'source' => 'admin' ) );
	$B3  = $bk( 'b3', array( 'start_at' => '2099-03-04 11:00:00', 'end_at' => '2099-03-04 12:00:00', 'status' => 'confirmed', 'price' => 40, 'discount' => 4, 'coupon_code' => 'LETO10', 'paid' => 36 ) );
	$B4  = $bk( 'b4', array( 'customer_id' => $C3, 'start_at' => '2099-03-05 12:00:00', 'end_at' => '2099-03-05 13:00:00', 'status' => 'awaiting_payment', 'price' => 50, 'voucher_id' => $V1, 'voucher_amount' => 20, 'pay_online' => 30, 'expires_at' => '2099-03-01 00:00:00' ) );
	$B5  = $bk( 'b5', array( 'customer_id' => $C4, 'service_id' => $S3, 'worker_id' => 0, 'start_at' => '2099-03-06 13:00:00', 'end_at' => '2099-03-06 15:00:00', 'status' => 'cancelled', 'price' => 0 ) );
	$B6  = $bk( 'b6', array( 'start_at' => '2020-05-04 09:00:00', 'end_at' => '2020-05-04 10:00:00', 'status' => 'pending' ) );
	$B7  = $bk( 'b7', array( 'customer_id' => $C2, 'worker_id' => $W2, 'start_at' => '2020-05-05 09:00:00', 'end_at' => '2020-05-05 10:00:00', 'status' => 'confirmed', 'paid' => 40 ) );
	$B8  = $bk( 'b8', array( 'start_at' => '2020-05-06 09:00:00', 'end_at' => '2020-05-06 10:00:00', 'status' => 'completed', 'paid' => 0 ) );
	$B9  = $bk( 'b9', array( 'customer_id' => $C3, 'start_at' => '2020-05-07 09:00:00', 'end_at' => '2020-05-07 10:00:00', 'status' => 'no_show', 'source' => 'admin' ) );
	$B10 = $bk( 'b10', array( 'start_at' => '2099-03-10 09:00:00', 'end_at' => '2099-03-10 10:00:00', 'status' => 'confirmed', 'price' => 40, 'discount' => 4, 'coupon_code' => 'LETO10', 'voucher_id' => $V1, 'voucher_amount' => 20, 'paid' => 0 ) );
	$B11 = $bk( 'b11', array( 'customer_id' => $C2, 'start_at' => '2099-03-11 09:00:00', 'end_at' => '2099-03-11 10:00:00', 'status' => 'pending', 'price' => 40, 'paid' => 50 ) );
	$ins( 'voucher_uses', array( 'voucher_id' => $V1, 'booking_id' => $B10, 'amount' => 20, 'entries' => 0, 'note' => 'F18 použitie', 'created_at' => '2026-01-05 09:15:00' ) );
	$ins( 'voucher_uses', array( 'voucher_id' => $V1, 'booking_id' => $B4, 'amount' => 20, 'entries' => 0, 'note' => 'F18 použitie 2', 'created_at' => '2026-01-05 09:15:00' ) );

	/* ---------- rezervácie: zoznam ---------- */

	$from = array( 'from' => '2020-01-01' );
	$out['bookings']['lists'] = array(
		'default'                => $bookings_list( array() ),
		'from=2020'              => $bookings_list( $from ),
		'from=2020 to=2020-12-31' => $bookings_list( $from + array( 'to' => '2020-12-31' ) ),
		'to only'                => $bookings_list( array( 'to' => '2099-03-04' ) ),
		'status=confirmed'       => $bookings_list( $from + array( 'status' => 'confirmed' ) ),
		'status=Cancelled'       => $bookings_list( $from + array( 'status' => 'Cancelled' ) ),
		'status=bogus'           => $bookings_list( $from + array( 'status' => 'bogus' ) ),
		'status empty'           => $bookings_list( $from + array( 'status' => '' ) ),
		'worker W2'              => $bookings_list( $from + array( 'worker_id' => (string) $W2 ) ),
		'service S2'             => $bookings_list( $from + array( 'service_id' => (string) $S2 ) ),
		'customer C1'            => $bookings_list( $from + array( 'customer_id' => (string) $C1 ) ),
		'customer C4 no name'    => $bookings_list( $from + array( 'customer_id' => (string) $C4 ) ),
		'customer missing'       => $bookings_list( $from + array( 'customer_id' => (string) ( $base['customers'] + 900 ) ) ),
		'worker x'               => $bookings_list( $from + array( 'worker_id' => 'x' ) ),
		'q=nov'                  => $bookings_list( $from + array( 'q' => 'nov' ) ),
		'q=jana nov'             => $bookings_list( $from + array( 'q' => 'jana nov' ) ),
		'q=+421'                 => $bookings_list( $from + array( 'q' => '+421' ) ),
		'q=%'                    => $bookings_list( $from + array( 'q' => '%' ) ),
		'q=<b>x</b> quotes'      => $bookings_list( $from + array( 'q' => ' <b>Peter</b> "P" ' ) ),
		'q=nikto'                => $bookings_list( $from + array( 'q' => 'nikto' ) ),
		'from bad'               => $bookings_list( array( 'from' => '2020-1-1', 'to' => 'zajtra' ) ),
		'all filters'            => $bookings_list( $from + array( 'to' => '2099-12-31', 'status' => 'confirmed', 'worker_id' => (string) $W1, 'service_id' => (string) $S1, 'customer_id' => (string) $C1, 'q' => 'jana' ) ),
	);

	/* ---------- rezervácie: zmena stavu (admin-post rzv_status) ---------- */

	$status = function ( string $case, int $id, string $st, string $notify, string $nonce = 'ok', int $user = 1, array $extra = array() ) use ( $is_rest, $call, $rest_outcome, $request, $run, $as, $rel, $row, $mail_mark, $mails_since, $dump, $V1, $CP1, $wpdb, $tbl ): array {
		$as( $user );
		$m0 = $mail_mark();
		if ( $is_rest( 'rzv-bookings' ) ) {
			[ $code, $data ] = $call( 'POST', '/admin/bookings/' . $id . '/status', array(), array( 'status' => $st, 'notify' => '' !== $notify && '0' !== $notify ), $nonce );
			$res             = $rest_outcome( $code, $data );
		} else {
			$n = 'ok' === $nonce ? wp_create_nonce( 'rzv_status_' . $id ) : ( 'other' === $nonce ? wp_create_nonce( 'rzv_status_' . ( $id + 1 ) ) : 'deadbeef00' );
			$request( 'GET', array( 'action' => 'rzv_status', 'id' => (string) $id, 'status' => $st, 'notify' => $notify ), array(), $n, '/wp-admin/admin-post.php?action=rzv_status&id=' . $id );
			if ( isset( $extra['referer'] ) ) {
				$_SERVER['HTTP_REFERER'] = $extra['referer'];
			}
			if ( isset( $extra['wp_referer'] ) ) {
				$_REQUEST['_wp_http_referer'] = $extra['wp_referer'];
			}
			$res = $run( array( Rezervacie\Admin\Admin::class, 'post_status' ) );
		}
		$as( 1 );
		return array(
			'case'     => $case,
			'request'  => array( 'id' => $rel( 'bookings', $id ), 'status' => $st, 'notify' => $notify, 'nonce' => $nonce, 'user' => $user ) + $extra,
			'result'   => $res,
			'booking'  => $row( 'bookings', $id ),
			'mails'    => $mails_since( $m0 ),
			'coupon'   => $row( 'coupons', $CP1 ),
			'voucher'  => $row( 'vouchers', $V1 ),
			'uses'     => $dump( 'voucher_uses' ),
			'waitlist' => $dump( 'waitlist' ),
		);
	};
	// Čakateľ na deň rezervácie B2 pre uvoľnenie termínu po zrušení.
	$WL0 = $ins( 'waitlist', array( 'customer_id' => $C3, 'service_id' => $S2, 'worker_id' => $W2, 'date' => '2099-03-03', 'status' => 'waiting', 'created_at' => '2026-01-06 08:00:00' ) );
	$out['bookings']['status'] = array(
		$status( 'pending → confirmed s e-mailom a odkazom späť', $B1, 'confirmed', '1', 'ok', 1, array( 'referer' => 'http://localhost:8080/wp-admin/admin.php?page=rzv-bookings&from=2020-01-01' ) ),
		$status( 'confirmed → cancelled s e-mailom, uvoľní termín', $B2, 'cancelled', '1' ),
		$status( 'confirmed → cancelled bez e-mailu vráti kód a poukážku', $B10, 'cancelled', '0', 'ok', 1, array( 'wp_referer' => '/wp-admin/admin.php?page=rzv-bookings&status=confirmed' ) ),
		$status( 'cancelled → confirmed bez e-mailu znova započíta kód a poukážku', $B10, 'confirmed', '' ),
		$status( 'pending v minulosti → completed', $B6, 'completed', '0' ),
		$status( 'confirmed v minulosti → no_show', $B7, 'no_show', '0' ),
		$status( 'rovnaký stav', $B3, 'confirmed', '1' ),
		$status( 'awaiting_payment → confirmed bez e-mailu', $B4, 'confirmed', '1' ),
		$status( 'pending → cancelled s e-mailom', $B11, 'cancelled', '1' ),
		$status( 'neznámy stav', $B1, 'bogus', '1' ),
		$status( 'stav veľkými písmenami', $B9, 'COMPLETED', '0' ),
		$status( 'prázdny stav', $B1, '', '1' ),
		$status( 'neznáma rezervácia', $base['bookings'] + 900, 'confirmed', '1' ),
		$status( 'id 0', 0, 'confirmed', '1' ),
		$status( 'cudzí odkaz späť', $B9, 'no_show', '0', 'ok', 1, array( 'referer' => 'https://evil.example/x' ) ),
		$status( 'zlý nonce', $B9, 'cancelled', '1', 'bad' ),
		$status( 'nonce inej rezervácie', $B9, 'cancelled', '1', 'other' ),
		$status( 'bez oprávnenia', $B9, 'cancelled', '1', 'ok', 0 ),
	);
	$out['bookings']['lists']['after status'] = $bookings_list( $from );

	/* ---------- rezervácie: export CSV (admin-post rzv_export) ---------- */

	$export = function ( string $case, array $get, string $nonce = 'ok', int $user = 1 ) use ( $is_rest, $call, $rest_outcome, $request, $run, $as, $rel, $relhtml, $today ): array {
		$as( $user );
		$headers = array();
		$body    = '';
		// Vo WordPresse odkaz exportu (ListsExtras) ostáva admin-post rzv_export; trasa GET /admin/export slúži hostiteľovi bez WordPressu.
		if ( false ) {
			[ $code, $data ] = $call( 'GET', '/admin/export', $get );
			$res             = $rest_outcome( $code, 200 === $code ? null : $data );
			if ( 200 === $code ) {
				$headers = array( 'Content-Type: ' . ( $data['content_type'] ?? '' ), 'Content-Disposition: attachment; filename=' . ( $data['filename'] ?? '' ) );
				$body    = (string) ( $data['csv'] ?? '' );
			}
		} else {
			$n = 'ok' === $nonce ? wp_create_nonce( 'rzv_export' ) : 'deadbeef00';
			$request( 'GET', array( 'action' => 'rzv_export' ) + $get, array(), $n, '/wp-admin/admin-post.php?action=rzv_export' );
			$GLOBALS['f18_headers']     = array();
			$GLOBALS['f18_trap_fclose'] = true;
			ob_start();
			try {
				$res = $run( array( Rezervacie\Admin\Admin::class, 'export_csv' ) );
			} finally {
				$body                       = (string) ob_get_clean();
				$headers                    = $GLOBALS['f18_headers'];
				$GLOBALS['f18_headers']     = null;
				$GLOBALS['f18_trap_fclose'] = false;
			}
		}
		$as( 1 );
		$bom = 0 === strpos( $body, "\xEF\xBB\xBF" );
		$fh  = fopen( 'php://memory', 'r+' );
		fwrite( $fh, $bom ? substr( $body, 3 ) : $body );
		rewind( $fh );
		$lines = array();
		while ( false !== ( $l = fgetcsv( $fh, 0, ';' ) ) ) {
			$lines[] = $l;
		}
		fclose( $fh );
		$customers = 'customers' === ( $get['what'] ?? '' );
		foreach ( $lines as $i => &$l ) {
			if ( $i > 0 && isset( $l[0] ) && ctype_digit( (string) $l[0] ) ) {
				$l[0] = $rel( $customers ? 'customers' : 'bookings', $l[0] );
			}
		}
		unset( $l );
		foreach ( array( 'worker_id' => 'workers', 'service_id' => 'services', 'customer_id' => 'customers' ) as $k => $t ) {
			if ( isset( $get[ $k ] ) ) {
				$get[ $k ] = $rel( $t, $get[ $k ] );
			}
		}
		return array(
			'case'    => $case,
			'request' => $get + array( 'nonce' => $nonce, 'user' => $user ),
			'result'  => $res,
			'headers' => array_map( fn( $h ) => str_replace( $today, 'TODAY', $h ), $headers ),
			'bom'     => $bom,
			'crlf'    => false !== strpos( $body, "\r\n" ),
			'rows'    => $lines,
		);
	};
	$out['bookings']['export'] = array(
		$export( 'predvolené (od dnes)', array( 'what' => 'bookings' ) ),
		$export( 'bez what', array() ),
		$export( 'od 2020', array( 'what' => 'bookings' ) + $from ),
		$export( 'filtre', array( 'what' => 'bookings', 'status' => 'confirmed', 'worker_id' => (string) $W1, 'q' => 'jana' ) + $from ),
		$export( 'zákazník', array( 'what' => 'bookings', 'customer_id' => (string) $C2 ) + $from ),
		$export( 'nič', array( 'what' => 'bookings', 'q' => 'nikto' ) ),
		$export( 'zákazníci', array( 'what' => 'customers' ) ),
		$export( 'neznáme what', array( 'what' => 'Bogus Type' ) + $from ),
		$export( 'zlý nonce', array( 'what' => 'bookings' ), 'bad' ),
		$export( 'bez oprávnenia', array( 'what' => 'customers' ), 'ok', 0 ),
	);

	/* ---------- rezervácie: stránkovanie (55 rezervácií navyše) ---------- */

	$extra = array();
	for ( $i = 1; $i <= 55; $i++ ) {
		$at      = gmdate( 'Y-m-d H:i:s', gmmktime( 8, 0, 0, 4, 1, 2099 ) + $i * 3600 );
		$extra[] = $bk( sprintf( 'p%03d', $i ), array( 'customer_id' => $C3, 'start_at' => $at, 'end_at' => gmdate( 'Y-m-d H:i:s', strtotime( $at . ' UTC' ) + 1800 ), 'status' => 'confirmed', 'price' => $i ) );
	}
	$pg    = function ( array $get ) use ( $bookings_list ): array {
		$l         = $bookings_list( $get );
		$n         = count( $l['rows'] );
		$l['rows'] = array(
			'count' => $n,
			'first' => $l['rows'][0] ?? null,
			'last'  => $n ? $l['rows'][ $n - 1 ] : null,
		);
		unset( $l['filters'] );
		return $l;
	};
	$out['bookings']['paging'] = array(
		'page 1'        => $pg( $from ),
		'page 2'        => $pg( $from + array( 'paged' => '2' ) ),
		'page 9'        => $pg( $from + array( 'paged' => '9' ) ),
		'paged=0'       => $pg( $from + array( 'paged' => '0' ) ),
		'paged=-2'      => $pg( $from + array( 'paged' => '-2' ) ),
		'paged=abc'     => $pg( $from + array( 'paged' => 'abc' ) ),
		'q paged=2'     => $pg( $from + array( 'q' => 'zuzana', 'paged' => '2' ) ),
		'status paged=2' => $pg( $from + array( 'status' => 'confirmed', 'paged' => '2' ) ),
	);
	foreach ( $extra as $id ) {
		$wpdb->delete( $tbl( 'bookings' ), array( 'id' => $id ) );
	}

	/* ---------- čakacia listina ---------- */

	$wpdb->delete( $tbl( 'waitlist' ), array( 'id' => $WL0 ) );
	$WL1 = $ins( 'waitlist', array( 'customer_id' => $C1, 'service_id' => $S1, 'worker_id' => $W1, 'date' => '2099-03-10', 'time_from' => '08:00:00', 'time_to' => '12:00:00', 'status' => 'waiting', 'created_at' => '2026-01-06 08:00:00' ) );
	$WL2 = $ins( 'waitlist', array( 'customer_id' => $C2, 'service_id' => $S2, 'worker_id' => null, 'date' => '2099-03-11', 'status' => 'notified', 'notified_at' => '2026-01-07 08:00:00', 'created_at' => '2026-01-06 09:00:00' ) );
	$WL3 = $ins( 'waitlist', array( 'customer_id' => $C3, 'service_id' => $S1, 'worker_id' => $W2, 'date' => '2099-03-11', 'status' => 'expired', 'created_at' => '2026-01-06 10:00:00' ) );
	$WL4 = $ins( 'waitlist', array( 'customer_id' => $C4, 'service_id' => $S3, 'worker_id' => 0, 'date' => '2099-03-09', 'status' => 'booked', 'created_at' => '2026-01-06 11:00:00' ) );
	$WL5 = $ins( 'waitlist', array( 'customer_id' => $C1, 'service_id' => $S1, 'worker_id' => $W1, 'date' => '2020-01-01', 'status' => 'waiting', 'created_at' => '2019-12-30 11:00:00' ) );
	$WL6 = $ins( 'waitlist', array( 'customer_id' => $base['customers'] + 900, 'service_id' => $base['services'] + 900, 'worker_id' => $base['workers'] + 900, 'date' => '2099-03-12', 'status' => 'weird', 'created_at' => '2026-01-06 12:00:00' ) );
	$wl_del = function ( string $case, int $id, string $nonce = 'ok', int $user = 1 ) use ( $is_rest, $call, $rest_outcome, $capture, $as, $rel, $parse_waitlist, $dump, $waitlist_list ): array {
		$as( $user );
		if ( $is_rest( 'rzv-waitlist' ) ) {
			[ $code, $data ] = $call( 'POST', '/admin/waitlist/' . $id . '/delete', array(), array(), $nonce );
			$res             = $rest_outcome( $code, $data );
			// Po akcii lists.js načíta zoznam znova.
			$page = 200 === $code ? $waitlist_list( array() ) : null;
		} else {
			$n = 'ok' === $nonce ? wp_create_nonce( 'rzv_wl_' . $id ) : 'deadbeef00';
			[ $h, $res ] = $capture(
				function () use ( $n ) {
					$_GET['_wpnonce']     = $n;
					$_REQUEST['_wpnonce'] = $n;
					Rezervacie\Admin\Bookings::render_waitlist();
				},
				array( 'page' => 'rzv-waitlist', 'del' => (string) $id ),
				'/wp-admin/admin.php?page=rzv-waitlist&del=' . $id
			);
			$page = 'returned' === $res['outcome'] ? $parse_waitlist( $h ) : null;
		}
		$as( 1 );
		return array(
			'case'     => $case,
			'request'  => array( 'id' => $rel( 'waitlist', $id ), 'nonce' => $nonce, 'user' => $user ),
			'result'   => $res,
			'page'     => $page ? array_column( $page['rows'], 'id' ) : null,
			'waitlist' => array_column( $dump( 'waitlist' ), 'id' ),
		);
	};
	$out['waitlist']['lists'] = array( 'default' => $waitlist_list( array() ) );
	Rezervacie\Settings::set( 'waitlist', 0 );
	$out['waitlist']['lists']['turned off'] = $waitlist_list( array() );
	Rezervacie\Settings::set( 'waitlist', 1 );
	$out['waitlist']['delete'] = array(
		$wl_del( 'zlý nonce', $WL3, 'bad' ),
		$wl_del( 'zmazanie', $WL3 ),
		$wl_del( 'neznámy záznam', $base['waitlist'] + 900 ),
		$wl_del( 'id 0', 0 ),
		$wl_del( 'starý záznam mimo zoznamu', $WL5 ),
	);
	$out['waitlist']['lists']['after delete'] = $waitlist_list( array() );
	$out['waitlist']['rows']                  = $dump( 'waitlist' );

	/* ---------- hodnotenia ---------- */

	$RT1 = $ins( 'ratings', array( 'booking_id' => $B8, 'customer_id' => $C1, 'service_id' => $S1, 'worker_id' => $W1, 'stars' => 5, 'comment' => "Výborné!\n<b>Odporúčam</b> & ďakujem", 'status' => 'pending', 'created_at' => '2026-01-08 10:00:00' ) );
	$RT2 = $ins( 'ratings', array( 'booking_id' => $B7, 'customer_id' => $C2, 'service_id' => $S1, 'worker_id' => $W2, 'stars' => 3, 'comment' => 'Dobré', 'status' => 'published', 'reply' => 'Ďakujeme "veľmi"', 'created_at' => '2026-01-08 11:00:00' ) );
	$RT3 = $ins( 'ratings', array( 'booking_id' => $base['bookings'] + 900, 'customer_id' => $C3, 'service_id' => null, 'worker_id' => null, 'stars' => 1, 'comment' => '', 'status' => 'hidden', 'created_at' => '2026-01-08 12:00:00' ) );
	$RT4 = $ins( 'ratings', array( 'booking_id' => $B6, 'customer_id' => $C1, 'service_id' => $S1, 'worker_id' => $W1, 'stars' => 4, 'comment' => null, 'status' => 'pending', 'created_at' => '2026-01-08 13:00:00' ) );
	$RT5 = $ins( 'ratings', array( 'booking_id' => $B9, 'customer_id' => $base['customers'] + 900, 'service_id' => $S2, 'worker_id' => $W3, 'stars' => 2, 'comment' => 'Spam?', 'status' => 'spam', 'created_at' => '2026-01-08 14:00:00' ) );
	$out['ratings']['lists'] = array(
		'default'          => $ratings_list( array() ),
		'status=pending'   => $ratings_list( array( 'status' => 'pending' ) ),
		'status=published' => $ratings_list( array( 'status' => 'published' ) ),
		'status=hidden'    => $ratings_list( array( 'status' => 'hidden' ) ),
		'status=Hidden'    => $ratings_list( array( 'status' => 'Hidden' ) ),
		'status=spam'      => $ratings_list( array( 'status' => 'spam' ) ),
		'worker W1'        => $ratings_list( array( 'worker_id' => (string) $W1 ) ),
		'worker missing'   => $ratings_list( array( 'worker_id' => (string) ( $base['workers'] + 900 ) ) ),
		'pending + W2'     => $ratings_list( array( 'status' => 'pending', 'worker_id' => (string) $W2 ) ),
		'msg=saved'        => $ratings_list( array( 'msg' => 'saved' ) ),
		'msg=other'        => $ratings_list( array( 'msg' => 'other' ) ),
	);
	Rezervacie\Settings::set( 'ratings_enabled', 0 );
	$out['ratings']['lists']['turned off'] = $ratings_list( array() );
	Rezervacie\Settings::set( 'ratings_enabled', 1 );

	$rate = function ( string $case, int $id, string $op, string $nonce = 'ok', int $user = 1 ) use ( $is_rest, $call, $rest_outcome, $request, $run, $as, $rel, $row ): array {
		$as( $user );
		if ( $is_rest( 'rzv-ratings' ) ) {
			[ $code, $data ] = 'delete' === $op ? $call( 'POST', '/admin/ratings/' . $id . '/delete', array(), array(), $nonce ) : $call( 'POST', '/admin/ratings/' . $id . '/status', array(), array( 'status' => $op ), $nonce );
			$res             = $rest_outcome( $code, $data );
		} else {
			$n = 'ok' === $nonce ? wp_create_nonce( 'rzv_rating_' . $id ) : ( 'none' === $nonce ? null : 'deadbeef00' );
			$q = array( 'page' => 'rzv-ratings', 'status' => 'pending', 'rate_do' => $op, 'id' => (string) $id );
			$request( 'GET', $q, array(), $n, '/wp-admin/admin.php?' . http_build_query( $q + ( null === $n ? array() : array( '_wpnonce' => $n ) ) ) );
			$res = $run( array( Rezervacie\Admin\Extras::class, 'handle_ratings' ) );
		}
		$as( 1 );
		return array(
			'case'    => $case,
			'request' => array( 'id' => $rel( 'ratings', $id ), 'op' => $op, 'nonce' => $nonce, 'user' => $user ),
			'result'  => $res,
			'rating'  => $row( 'ratings', $id ),
		);
	};
	$reply = function ( string $case, int $id, ?string $text, string $nonce = 'ok', int $user = 1 ) use ( $is_rest, $call, $rest_outcome, $request, $run, $as, $rel, $row ): array {
		$as( $user );
		if ( $is_rest( 'rzv-ratings' ) ) {
			[ $code, $data ] = $call( 'POST', '/admin/ratings/' . $id . '/reply', array(), null === $text ? array() : array( 'reply' => $text ), $nonce );
			$res             = $rest_outcome( $code, $data );
		} else {
			$n    = 'ok' === $nonce ? wp_create_nonce( 'rzv_reply_' . $id ) : 'deadbeef00';
			$post = array( 'reply_id' => (string) $id );
			if ( null !== $text ) {
				$post['reply'] = $text;
			}
			$request( 'POST', array( 'page' => 'rzv-ratings', 'status' => 'hidden' ), $post, $n, '/wp-admin/admin.php?page=rzv-ratings&status=hidden' );
			$res = $run( array( Rezervacie\Admin\Extras::class, 'handle_ratings' ) );
		}
		$as( 1 );
		return array(
			'case'    => $case,
			'request' => array( 'id' => $rel( 'ratings', $id ), 'reply' => $text, 'nonce' => $nonce, 'user' => $user ),
			'result'  => $res,
			'rating'  => $row( 'ratings', $id ),
		);
	};
	$out['ratings']['actions'] = array(
		$rate( 'zverejniť', $RT1, 'published' ),
		$rate( 'skryť', $RT2, 'hidden' ),
		$rate( 'späť na čakajúce', $RT3, 'pending' ),
		$rate( 'zmazať', $RT4, 'delete' ),
		$rate( 'neznáma akcia', $RT5, 'bogus' ),
		$rate( 'akcia veľkými písmenami', $RT5, 'HIDDEN' ),
		$rate( 'neznáme hodnotenie', $base['ratings'] + 900, 'published' ),
		$rate( 'zlý nonce', $RT5, 'published', 'bad' ),
		$rate( 'bez nonce', $RT5, 'published', 'none' ),
		$rate( 'bez oprávnenia', $RT5, 'delete', 'ok', 0 ),
	);
	$out['ratings']['reply'] = array(
		$reply( 'nová odpoveď', $RT1, "Ďakujeme!\n<script>x</script><b>tučne</b>  medzery " ),
		$reply( 'prázdna odpoveď', $RT2, '' ),
		$reply( 'bez poľa reply', $RT3, null ),
		$reply( 'neznáme hodnotenie', $base['ratings'] + 900, 'X' ),
		$reply( 'zlý nonce', $RT5, 'Nie', 'bad' ),
		$reply( 'bez oprávnenia', $RT5, 'Nie', 'ok', 0 ),
	);
	$out['ratings']['lists']['after actions'] = $ratings_list( array() );
	$out['ratings']['rows']                   = $dump( 'ratings' );

	/* ---------- synchronizácia kalendárov ---------- */

	$sync_msg = function () use ( $wpdb ) {
		// Správa po presmerovaní (transient zmizne až pri vykreslení stránky).
		return get_transient( 'rzv_sync_msg_' . get_current_user_id() ) ?: null;
	};
	$sync = function ( string $case, string $action, array $post, string $nonce = 'ok', int $user = 1, array $get = array() ) use ( $is_rest, $call, $rest_outcome, $request, $run, $as, $sync_msg, $dump, $http_mark, $http_since, $rel, $relhtml ): array {
		$as( $user );
		delete_transient( 'rzv_sync_msg_' . $user );
		$h0  = $http_mark();
		$msg = null;
		if ( $is_rest( 'rzv-sync' ) && 'google_oauth' !== $action ) {
			$id = (int) ( $post['id'] ?? 0 );
			$p  = array(
				'save'           => '/admin/sync/save',
				'delete'         => '/admin/sync/' . $id . '/delete',
				'now'            => '/admin/sync/' . $id . '/now',
				'google_app'     => '/admin/sync/google-app',
				'google_connect' => '/admin/sync/google-connect',
			);
			[ $code, $data ] = $call( 'POST', $p[ $action ], array(), $post, $nonce );
			if ( 200 === $code && is_array( $data ) ) {
				if ( isset( $data['edit'] ) ) {
					$data['edit'] = $rel( 'calendars', $data['edit'] );
				}
				if ( isset( $data['redirect'] ) ) {
					$data['redirect'] = $relhtml( (string) $data['redirect'] );
				}
				// Hláška ide v odpovedi namiesto transientu pre ďalšie vykreslenie.
				$msg = $data['notice'] ?? null;
			}
			$res = $rest_outcome( $code, $data );
		} elseif ( 'google_oauth' === $action ) {
			$request( 'GET', array( 'action' => 'rezervacie_google_oauth' ) + $get, array(), null, '/wp-admin/admin-post.php?action=rezervacie_google_oauth' );
			$res = $run( array( Rezervacie\Admin\Calendars::class, 'handle_google_oauth' ) );
			$msg = $sync_msg();
		} else {
			$n = 'ok' === $nonce ? wp_create_nonce( 'rezervacie_sync_' . $action ) : 'deadbeef00';
			$request( 'POST', array(), array( 'action' => 'rezervacie_sync_' . $action ) + $post, $n, '/wp-admin/admin-post.php' );
			$res = $run( array( Rezervacie\Admin\Calendars::class, 'handle_' . $action ) );
			$msg = $sync_msg();
		}
		$state = get_transient( 'rzv_gstate_' . get_current_user_id() );
		if ( is_string( $state ) && 'redirect' === $res['outcome'] ) {
			$res['state_matches'] = false !== strpos( $res['location'], 'state=STATE' ) && 32 === strlen( $state );
		} elseif ( is_string( $state ) && isset( $res['data']['redirect'] ) ) {
			$res['state_matches'] = false !== strpos( $res['data']['redirect'], 'state=STATE' ) && 32 === strlen( $state );
		}
		$as( 1 );
		foreach ( array( 'pass', 'client_secret' ) as $k ) {
			if ( isset( $post[ $k ] ) && '' !== $post[ $k ] ) {
				$post[ $k ] = 'SECRET:' . $post[ $k ];
			}
		}
		if ( isset( $post['id'] ) ) {
			$post['id'] = $rel( 'calendars', $post['id'] );
		}
		if ( isset( $post['worker_id'] ) ) {
			$post['worker_id'] = $rel( 'workers', $post['worker_id'] );
		}
		return array(
			'case'      => $case,
			'request'   => array( 'action' => $action, 'nonce' => $nonce, 'user' => $user ) + $post + $get,
			'result'    => $res,
			'message'   => $msg,
			'http'      => $http_since( $h0 ),
			'calendars' => $dump( 'calendars' ),
			'options'   => array_map(
				fn( $v ) => is_string( $v ) && 0 === strpos( $v, Rezervacie\Sync\Secrets::PREFIX ) ? 'ENC[' . Rezervacie\Sync\Secrets::decrypt( $v ) . ']' : $v,
				(array) get_option( Prenota\Core\Calendar\Sync\Manager::OPTION )
			),
		);
	};
	$cal_id = fn( int $n ): int => $base['calendars'] + $n;
	$out['sync']['pages']['empty list'] = $sync_page( array() );
	$out['sync']['pages']['new caldav'] = $sync_page( array( 'edit' => '0', 'provider' => 'caldav' ) );
	$out['sync']['pages']['new ics']    = $sync_page( array( 'edit' => '0', 'provider' => 'ics' ) );
	$out['sync']['pages']['new google'] = $sync_page( array( 'edit' => '0', 'provider' => 'google' ) );
	$out['sync']['pages']['new bogus']  = $sync_page( array( 'edit' => '0', 'provider' => 'Bogus' ) );
	$out['sync']['pages']['edit 0 no provider'] = $sync_page( array( 'edit' => '0' ) );
	$as( 0 );
	$out['sync']['pages']['no permission'] = $sync_page( array() );
	$as( 1 );

	$ics = array(
		'name'         => ' F18 <b>Outlook</b> ',
		'provider'     => 'ics',
		'url'          => 'https://feeds.f18.invalid/ok.ics',
		'worker_id'    => (string) $W1,
		'do_push'      => '1',
		'do_pull'      => '1',
		'pull_changes' => '1',
		'details'      => '1',
		'active'       => '1',
	);
	$out['sync']['handlers'] = array(
		$sync( 'zlý nonce', 'save', $ics, 'bad' ),
		$sync( 'bez oprávnenia', 'save', $ics, 'ok', 0 ),
		$sync( 'nové ics, hneď synchronizuje', 'save', $ics ),
		$sync( 'nové ics s webcal, bez mena, vypnuté', 'save', array( 'provider' => 'ics', 'url' => 'webcal://feeds.f18.invalid/ok.ics', 'name' => '', 'worker_id' => '0' ) ),
		$sync( 'nové ics s chybnou adresou', 'save', array( 'provider' => 'ics', 'url' => 'javascript:alert(1)', 'active' => '1' ) ),
		$sync( 'nové ics s 404', 'save', array( 'provider' => 'ics', 'url' => 'https://feeds.f18.invalid/missing.ics', 'name' => 'F18 Chyba', 'do_pull' => '1', 'active' => '1' ) ),
		$sync( 'nové ics s HTML', 'save', array( 'provider' => 'ics', 'url' => 'https://feeds.f18.invalid/html.ics', 'name' => 'F18 HTML', 'do_pull' => '1', 'active' => '1' ) ),
		$sync( 'nové ics s neexistujúcim pracovníkom', 'save', array( 'provider' => 'ics', 'url' => 'https://feeds.f18.invalid/ok.ics', 'name' => 'F18 Duch', 'worker_id' => (string) ( $base['workers'] + 900 ), 'do_pull' => '' ) ),
		$sync( 'nové google nejde', 'save', array( 'provider' => 'google', 'name' => 'G' ) ),
		$sync( 'neznámy typ', 'save', array( 'provider' => 'Bogus' ) ),
		$sync( 'nové caldav jeden kalendár', 'save', array( 'provider' => 'caldav', 'name' => 'F18 Nextcloud', 'url' => 'https://dav.f18.invalid/cal/work', 'user' => 'f18user', 'pass' => 'f18-dummy-pass', 'worker_id' => (string) $W2, 'do_push' => '1', 'do_pull' => '1', 'pull_changes' => '', 'details' => '', 'active' => '1' ) ),
		$sync( 'nové caldav účet s dvoma kalendármi', 'save', array( 'provider' => 'caldav', 'name' => 'F18 Účet', 'url' => 'https://dav.f18.invalid/acct/', 'user' => 'f18user', 'pass' => 'f18-dummy-pass', 'do_push' => '1', 'do_pull' => '1', 'active' => '1' ) ),
		$sync( 'nové caldav zlé prihlásenie', 'save', array( 'provider' => 'caldav', 'name' => 'F18 Zamknuté', 'url' => 'https://dav.f18.invalid/deny/', 'user' => 'f18user', 'pass' => 'f18-dummy-wrong', 'active' => '1' ) ),
		$sync( 'nové caldav bez kalendárov', 'save', array( 'provider' => 'caldav', 'name' => 'F18 Prázdne', 'url' => 'https://dav.f18.invalid/none/', 'active' => '1' ) ),
		$sync( 'nové caldav len server', 'save', array( 'provider' => 'caldav', 'name' => 'F18 Server', 'url' => 'https://srv.f18.invalid', 'active' => '1' ) ),
		$sync( 'nové caldav bez siete', 'save', array( 'provider' => 'caldav', 'name' => 'F18 Offline', 'url' => 'https://offline.f18.invalid/dav/', 'active' => '1' ) ),
	);
	// Pripojenia: 1 ics, 2 webcal, 3 chyba 404, 4 HTML, 5 duch, 6 caldav, 7 účet s výberom, 8 zamknuté, 9 prázdne, 10 server, 11 offline.
	$out['sync']['pages']['list after save'] = $sync_page( array() );
	$out['sync']['pages']['edit ics']        = $sync_page( array( 'edit' => (string) $cal_id( 1 ) ) );
	$out['sync']['pages']['edit ics provider caldav'] = $sync_page( array( 'edit' => (string) $cal_id( 1 ), 'provider' => 'caldav' ) );
	$out['sync']['pages']['edit caldav']     = $sync_page( array( 'edit' => (string) $cal_id( 6 ) ) );
	$out['sync']['pages']['edit choices']    = $sync_page( array( 'edit' => (string) $cal_id( 7 ) ) );
	$out['sync']['pages']['edit missing']    = $sync_page( array( 'edit' => (string) $cal_id( 900 ) ) );
	$out['sync']['handlers'] = array_merge(
		$out['sync']['handlers'],
		array(
			$sync( 'výber kalendára z účtu', 'save', array( 'id' => (string) $cal_id( 7 ), 'provider' => 'ics', 'name' => 'F18 Účet', 'url' => 'https://dav.f18.invalid/acct/', 'url_choice' => 'https://dav.f18.invalid/cal/work/', 'user' => 'f18user', 'pass' => '', 'do_push' => '1', 'do_pull' => '1', 'active' => '1' ) ),
			$sync( 'úprava caldav nové heslo, vypnuté', 'save', array( 'id' => (string) $cal_id( 6 ), 'name' => 'F18 Nextcloud 2', 'url' => 'https://dav.f18.invalid/cal/work/', 'user' => 'f18user2', 'pass' => 'f18-dummy-pass2', 'worker_id' => '0', 'do_push' => '', 'do_pull' => '', 'pull_changes' => '1', 'details' => '1', 'active' => '' ) ),
			$sync( 'úprava ics zmení meno a pracovníka', 'save', array( 'id' => (string) $cal_id( 1 ), 'provider' => 'caldav', 'name' => 'F18 Outlook 2', 'url' => 'https://feeds.f18.invalid/ok.ics', 'worker_id' => (string) $W2, 'do_push' => '1', 'pull_changes' => '1', 'do_pull' => '1', 'details' => '', 'active' => '1' ) ),
			$sync( 'úprava neznámeho pripojenia', 'save', array( 'id' => (string) $cal_id( 900 ), 'provider' => 'ics', 'url' => 'https://feeds.f18.invalid/ok.ics' ) ),
			$sync( 'synchronizovať teraz ics', 'now', array( 'id' => (string) $cal_id( 1 ) ) ),
			$sync( 'synchronizovať teraz 404', 'now', array( 'id' => (string) $cal_id( 3 ) ) ),
			$sync( 'synchronizovať teraz len zápis', 'now', array( 'id' => (string) $cal_id( 6 ) ) ),
			$sync( 'synchronizovať teraz neznáme', 'now', array( 'id' => (string) $cal_id( 900 ) ) ),
			$sync( 'synchronizovať teraz zlý nonce', 'now', array( 'id' => (string) $cal_id( 1 ) ), 'bad' ),
		)
	);
	$out['sync']['blocked after now'] = $dump( 'blocked' );
	// Väzba rezervácie na udalosť pripojenia 1 pre zmazanie.
	$ins( 'calendar_events', array( 'calendar_id' => $cal_id( 1 ), 'booking_id' => $B1, 'remote_id' => 'f18-remote', 'start_at' => '2099-03-02 09:00:00', 'end_at' => '2099-03-02 10:00:00', 'dirty' => 0 ) );
	$out['sync']['handlers'] = array_merge(
		$out['sync']['handlers'],
		array(
			$sync( 'zmazať zlý nonce', 'delete', array( 'id' => (string) $cal_id( 1 ) ), 'bad' ),
			$sync( 'zmazať bez oprávnenia', 'delete', array( 'id' => (string) $cal_id( 1 ) ), 'ok', 0 ),
			$sync( 'zmazať', 'delete', array( 'id' => (string) $cal_id( 1 ) ) ),
			$sync( 'zmazať neznáme', 'delete', array( 'id' => (string) $cal_id( 900 ) ) ),
			$sync( 'google bez údajov aplikácie', 'google_connect', array( 'id' => '0' ) ),
			$sync( 'údaje aplikácie Google', 'google_app', array( 'client_id' => ' f18-client.apps.googleusercontent.com <b>x</b> ', 'client_secret' => 'f18-dummy-secret' ) ),
			$sync( 'údaje aplikácie Google bez tajomstva ponechá staré', 'google_app', array( 'client_id' => 'f18-client.apps.googleusercontent.com', 'client_secret' => '' ) ),
			$sync( 'údaje aplikácie zlý nonce', 'google_app', array( 'client_id' => 'x' ), 'bad' ),
			$sync( 'pripojiť Google', 'google_connect', array( 'id' => '0' ) ),
			$sync( 'pripojiť Google bez oprávnenia', 'google_connect', array( 'id' => '0' ), 'ok', 0 ),
		)
	);
	$set_state = fn() => set_transient( 'rzv_gstate_1', 'f18statef18statef18statef18state', 900 );
	$oauth     = array();
	$oauth[]   = $sync( 'návrat Google bez oprávnenia', 'google_oauth', array(), 'ok', 0, array( 'state' => 'x', 'code' => 'f18-code-ok' ) );
	$oauth[]   = $sync( 'návrat Google bez state', 'google_oauth', array(), 'ok', 1, array( 'code' => 'f18-code-ok' ) );
	$set_state();
	$oauth[] = $sync( 'návrat Google zlý state', 'google_oauth', array(), 'ok', 1, array( 'state' => 'zly', 'code' => 'f18-code-ok' ) );
	$oauth[] = $sync( 'návrat Google state už použitý', 'google_oauth', array(), 'ok', 1, array( 'state' => 'f18statef18statef18statef18state', 'code' => 'f18-code-ok' ) );
	$set_state();
	$oauth[] = $sync( 'návrat Google odmietnutý', 'google_oauth', array(), 'ok', 1, array( 'state' => 'f18statef18statef18statef18state', 'error' => 'access_denied' ) );
	$set_state();
	$oauth[] = $sync( 'návrat Google bez kódu', 'google_oauth', array(), 'ok', 1, array( 'state' => 'f18statef18statef18statef18state' ) );
	$set_state();
	$oauth[] = $sync( 'návrat Google zlý kód', 'google_oauth', array(), 'ok', 1, array( 'state' => 'f18statef18statef18statef18state', 'code' => 'f18-code-bad' ) );
	$set_state();
	$oauth[] = $sync( 'návrat Google bez obnovovacieho tokenu', 'google_oauth', array(), 'ok', 1, array( 'state' => 'f18statef18statef18statef18state', 'code' => 'f18-code-norefresh' ) );
	$set_state();
	$oauth[] = $sync( 'návrat Google v poriadku', 'google_oauth', array(), 'ok', 1, array( 'state' => 'f18statef18statef18statef18state', 'code' => 'f18-code-ok' ) );
	$out['sync']['oauth'] = $oauth;
	$G1 = (int) $wpdb->get_var( 'SELECT MAX(id) FROM ' . $tbl( 'calendars' ) . " WHERE provider = 'google'" );
	// Google s vypršaným tokenom a odvolaným obnovovacím tokenom.
	$G2 = Rezervacie\Sync\Manager::save(
		0,
		array(
			'name'     => 'F18 Google odvolaný',
			'provider' => 'google',
			'active'   => 1,
			'config'   => array(
				'access_token'  => Rezervacie\Sync\Secrets::encrypt( 'f18-dummy-old' ),
				'refresh_token' => Rezervacie\Sync\Secrets::encrypt( 'f18-dummy-revoked' ),
				'expires'       => 1,
				'calendar_id'   => 'team@group.calendar.google.com',
			),
		)
	);
	$h0 = $http_mark();
	$out['sync']['pages']['edit google']         = $sync_page( array( 'edit' => (string) $G1 ) );
	$out['sync']['pages']['edit google revoked'] = $sync_page( array( 'edit' => (string) $G2 ) );
	$out['sync']['pages']['google http']         = $http_since( $h0 );
	$out['sync']['handlers'] = array_merge(
		$out['sync']['handlers'],
		array(
			$sync( 'úprava google prázdny kalendár = primary', 'save', array( 'id' => (string) $G1, 'calendar_id' => '', 'name' => '', 'do_push' => '1', 'do_pull' => '1', 'pull_changes' => '1', 'details' => '1', 'active' => '1' ) ),
			$sync( 'úprava google iný kalendár, vypnuté', 'save', array( 'id' => (string) $G1, 'calendar_id' => 'team@group.calendar.google.com', 'name' => 'F18 Google', 'do_push' => '1', 'active' => '' ) ),
			$sync( 'synchronizovať teraz google', 'now', array( 'id' => (string) $G1 ) ),
			$sync( 'synchronizovať teraz google odvolaný', 'now', array( 'id' => (string) $G2 ) ),
		)
	);
	// Správa po presmerovaní sa vypíše raz a zmizne.
	$sync( 'správa pre stránku', 'delete', array( 'id' => (string) $cal_id( 900 ) ) );
	$out['sync']['pages']['list with message']  = $sync_page( array() );
	$out['sync']['pages']['list message gone']  = $sync_page( array() );
	$out['sync']['pages']['form with message']  = ( function () use ( $sync, $sync_page, $cal_id ) {
		$sync( 'správa pre formulár', 'save', array( 'provider' => 'ics', 'url' => 'ftp://zle' ) );
		return $sync_page( array( 'edit' => '0', 'provider' => 'ics' ) );
	} )();
	$out['sync']['calendars']       = $dump( 'calendars' );
	$out['sync']['calendar_events'] = $dump( 'calendar_events' );
	$out['sync']['blocked']         = $dump( 'blocked' );
	$wpdb->query( 'DELETE FROM ' . $tbl( 'blocked' ) );

	/* ---------- kontrola (stavy katalógu) ---------- */

	$out['health'] = array();
	$wipe_catalog  = function () use ( $wpdb, $tbl ) {
		foreach ( array( 'services', 'categories', 'workers', 'addons', 'fields', 'resources', 'service_worker', 'service_addon', 'service_resource', 'service_field', 'worker_rules' ) as $t ) {
			$wpdb->query( 'DELETE FROM ' . $tbl( $t ) );
		}
	};
	$out['health']['current data'] = $health_page();
	$wipe_catalog();
	$out['health']['empty catalog'] = $health_page();

	// Katalóg bez pracovníkov: jedno spoločné upozornenie namiesto riadku pri službe.
	$HS1 = $ins( 'services', array( 'name' => 'Bez pracovníka', 'kind' => 'service', 'duration' => 30, 'price' => 10, 'active' => 1, 'visible' => 1, 'priority' => 0 ) );
	$out['health']['no workers'] = $health_page();
	$wipe_catalog();

	// Veľa nedostatkov naraz.
	$HK1 = $ins( 'categories', array( 'name' => 'Prázdna kategória', 'visible' => 1, 'priority' => 0 ) );
	$HK2 = $ins( 'categories', array( 'name' => 'Rodič', 'visible' => 1, 'priority' => 0 ) );
	$HK3 = $ins( 'categories', array( 'name' => 'Dieťa', 'visible' => 0, 'priority' => 0, 'parent_id' => $HK2 ) );
	$HK4 = $ins( 'categories', array( 'name' => 'Skrytá', 'visible' => 0, 'priority' => 0 ) );
	$HW1 = $ins( 'workers', array( 'name' => 'Eva', 'skill_mode' => 'manual', 'hours' => $hours, 'active' => 1, 'priority' => 0 ) );
	$HW2 = $ins( 'workers', array( 'name' => 'Nečinná', 'skill_mode' => 'manual', 'hours' => $hours, 'active' => 1, 'priority' => 0 ) );
	$HW3 = $ins( 'workers', array( 'name' => 'Neaktívna', 'skill_mode' => 'manual', 'hours' => $hours, 'active' => 0, 'priority' => 0 ) );
	$hs  = function ( array $r ) use ( $ins ): int {
		return $ins( 'services', $r + array( 'kind' => 'service', 'duration' => 30, 'price' => 10, 'active' => 1, 'visible' => 1, 'priority' => 0, 'capacity' => 1 ) );
	};
	$HS1 = $hs( array( 'name' => 'Bez trvania', 'duration' => 0, 'category_id' => $HK3 ) );
	$HS2 = $hs( array( 'name' => 'Bez pracovníka', 'category_id' => $HK2 ) );
	$HS3 = $hs( array( 'name' => 'Nula eur', 'price' => 0, 'category_id' => $HK2 ) );
	$HS4 = $hs( array( 'name' => 'Cena od', 'price' => 25, 'price_from' => 1 ) );
	$HS5 = $hs( array( 'name' => 'Neexistujúca kategória', 'category_id' => $base['categories'] + 900 ) );
	$HS6 = $hs( array( 'name' => 'Prenájom bez miestnosti', 'kind' => 'rental', 'category_id' => $HK2 ) );
	$HS7 = $hs( array( 'name' => 'Neaktívna služba', 'duration' => 0, 'active' => 0 ) );
	$HS8 = $hs( array( 'name' => 'Iba neaktívny pracovník', 'category_id' => $HK2 ) );
	$HS9 = $hs( array( 'name' => 'Dobrá služba', 'category_id' => $HK2 ) );
	$HS10 = $hs( array( 'name' => 'a malé písmeno', 'duration' => 0, 'category_id' => $HK2 ) );
	foreach ( array( $HS1, $HS3, $HS4, $HS5, $HS9, $HS10 ) as $sid ) {
		$link( 'service_worker', 'service_id', $sid, 'worker_id', $HW1 );
	}
	$link( 'service_worker', 'service_id', $HS8, 'worker_id', $HW3 );
	$HA1 = $ins( 'addons', array( 'name' => 'Nepriradený doplnok', 'applies' => 'selected', 'duration' => 5, 'price' => 2, 'active' => 1, 'priority' => 0 ) );
	$HA2 = $ins( 'addons', array( 'name' => 'Doplnok všade', 'applies' => 'all', 'duration' => 5, 'price' => 2, 'active' => 1, 'priority' => 0 ) );
	$HA3 = $ins( 'addons', array( 'name' => 'Neaktívny doplnok', 'applies' => 'selected', 'duration' => 5, 'price' => 2, 'active' => 0, 'priority' => 0 ) );
	$HF1 = $ins( 'fields', array( 'label' => 'Výber s jednou možnosťou', 'type' => 'select', 'options' => "Jedna\n  \n", 'applies' => 'all', 'all_services' => 1, 'active' => 1, 'priority' => 0 ) );
	$HF2 = $ins( 'fields', array( 'label' => 'Áno/nie s chybnou odpoveďou', 'type' => 'yesno', 'expect' => 'Možno', 'applies' => 'all', 'all_services' => 1, 'active' => 1, 'priority' => 0 ) );
	$HF3 = $ins( 'fields', array( 'label' => 'Nepriradená otázka', 'type' => 'text', 'applies' => 'selected', 'all_services' => 0, 'active' => 1, 'priority' => 0 ) );
	$HF4 = $ins( 'fields', array( 'label' => 'Radio s očakávaním mimo', 'type' => 'radio', 'options' => "A\nB", 'expect' => 'C', 'applies' => 'all', 'all_services' => 1, 'active' => 1, 'priority' => 0 ) );
	$draft = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'draft',
			'post_title'  => 'F18 Koncept',
		)
	);
	Rezervacie\Settings::set( 'booking_page', $draft );
	$out['health']['many issues draft page'] = $health_page();
	Rezervacie\Settings::set( 'booking_page', 0 );
	$out['health']['many issues no page'] = $health_page();
	Rezervacie\Settings::set( 'booking_page', $page_id );

	// Rýchla oprava cez existujúcu trasu REST /admin/quickfix.
	$quick = function ( string $case, array $body ) use ( $call, $rel, $row, $type_table ): array {
		[ $st, $d ] = $call( 'POST', '/admin/quickfix', array(), $body );
		$t          = 'addon' === ( $body['type'] ?? '' ) ? 'addons' : 'services';
		$id         = (int) ( $body['id'] ?? 0 );
		$r          = $row( $t, $id );
		if ( isset( $body['id'] ) ) {
			$body['id'] = $rel( $t, $body['id'] );
		}
		return array(
			'case'   => $case,
			'body'   => $body,
			'status' => $st,
			'data'   => is_array( $d ) ? array_intersect_key( $d, array_flip( array( 'ok', 'issues', 'code', 'message' ) ) ) : $d,
			'row'    => $r ? array_intersect_key( $r, array_flip( array( 'id', 'name', 'duration', 'price' ) ) ) : null,
		);
	};
	$out['health']['quickfix'] = array(
		$quick( 'trvanie služby', array( 'type' => 'service', 'id' => $HS1, 'field' => 'duration', 'value' => '35' ) ),
		$quick( 'záporné trvanie', array( 'type' => 'service', 'id' => $HS10, 'field' => 'duration', 'value' => '-5' ) ),
		$quick( 'cena s čiarkou', array( 'type' => 'service', 'id' => $HS3, 'field' => 'price', 'value' => '12,345' ) ),
		$quick( 'cena doplnku', array( 'type' => 'addon', 'id' => $HA1, 'field' => 'price', 'value' => '4.5' ) ),
		$quick( 'zlé pole', array( 'type' => 'service', 'id' => $HS3, 'field' => 'name', 'value' => 'X' ) ),
		$quick( 'neznáma služba', array( 'type' => 'service', 'id' => $base['services'] + 900, 'field' => 'price', 'value' => '1' ) ),
		$quick( 'neznámy typ ide na služby', array( 'type' => 'bogus', 'id' => $HS4, 'field' => 'price', 'value' => 'abc' ) ),
	);
	$out['health']['after quickfix'] = $health_page();

	// Cenník dostupný (bez pluginu BS Cenník pevný strom s položkami 7 a 8, bez spätného zápisu).
	if ( $cennik_stub ) {
		/** Pevný strom cenníka pre test F8g (položka 7 má trvanie, položka 8 nie). */
		function bs_cennik_get_tree() {
			return array(
				'kategorie' => array(
					array(
						'id'           => 1,
						'nazov'        => 'Masáže',
						'polozky'      => array(
							array(
								'id'      => 7,
								'nazov'   => 'Masáž chrbta',
								'popis'   => '',
								'cena'    => '40 €',
								'trvanie' => 60,
							),
							array(
								'id'      => 8,
								'nazov'   => 'Peeling',
								'popis'   => 'tvár',
								'cena'    => '8 €',
								'trvanie' => '',
							),
						),
						'podkategorie' => array(),
					),
				),
			);
		}
	}
	$wipe_catalog();
	$CK1 = $ins( 'categories', array( 'name' => 'Masáže', 'visible' => 1, 'priority' => 0, 'cennik_ref' => 'k:1' ) );
	$CW1 = $ins( 'workers', array( 'name' => 'Eva', 'skill_mode' => 'manual', 'hours' => $hours, 'active' => 1, 'priority' => 0 ) );
	$CS1 = $hs( array( 'name' => 'Z cenníka', 'category_id' => $CK1, 'cennik_id' => 7, 'price_text' => '40 €', 'price' => 40 ) );
	$CS2 = $hs( array( 'name' => 'Zmazaná v cenníku', 'category_id' => $CK1, 'cennik_id' => 99, 'price_text' => 'dohodou', 'price' => 0 ) );
	$CS3 = $hs( array( 'name' => 'Vlastná v prepojenej kategórii', 'category_id' => $CK1 ) );
	$CA1 = $ins( 'addons', array( 'name' => 'Zmazaný doplnok', 'applies' => 'all', 'duration' => 5, 'price' => 0, 'price_text' => 'zadarmo?', 'cennik_id' => 98, 'active' => 1, 'priority' => 0 ) );
	foreach ( array( $CS1, $CS2, $CS3 ) as $sid ) {
		$link( 'service_worker', 'service_id', $sid, 'worker_id', $CW1 );
	}
	$out['health']['cennik available off'] = $health_page();
	update_option( Rezervacie\Cennik::OPTION, array( 'enabled' => 1, 'direction' => 'both', 'auto_new' => 1, 'map' => array(), 'skip' => array() ), false );
	$out['health']['cennik on'] = $health_page();
	update_option( Rezervacie\Cennik::OPTION, array( 'enabled' => 0 ), false );

	$out['mails']  = $mails;
	$out['http']   = count( $http_log );
	$out['tables'] = array(
		'bookings' => $dump( 'bookings' ),
		'coupons'  => $dump( 'coupons' ),
		'vouchers' => $dump( 'vouchers' ),
		'uses'     => $dump( 'voucher_uses' ),
		'payments' => $dump( 'payments' ),
	);
} finally {
	$wpdb->query( 'ROLLBACK' );
	if ( $depth ) {
		$depth->setValue( $conn, 0 );
	}
	$reset();
	wp_set_current_user( 1 );
	Rezervacie\Tags::flush();
}

echo wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
