<?php
/**
 * - F8c: snímok nastavení na porovnanie pred a po (wp eval-file, výstup JSON).
 * - Zapíše záložky a polia v jazykoch en_US a sk_SK.
 * - Pre každú záložku uloží tri sady vstupov (záložka payments štyri) a zapíše uložené nastavenia a chybu.
 * - Pred F8c ukladá cez SettingsPage::save, po F8c cez REST POST /rzv/v1/admin/settings.
 * - Na konci obnoví pôvodné nastavenia.
 *
 * @package Rezervacie
 */

wp_set_current_user( 1 );
$orig  = get_option( 'rzv_settings', array() );
$route = '/rzv/v1/admin/settings';
$rest  = isset( rest_get_server()->get_routes()[ $route ] );
$out   = array( 'mode' => $rest ? 'rest' : 'php' );

/** Záložky v jednotnom tvare: kľúč => [ názov, polia ], možnosti výberu ako zoznam [ hodnota, text ]. */
$tabs_now = function () use ( $rest, $route ): array {
	if ( $rest ) {
		$res = rest_do_request( new WP_REST_Request( 'GET', $route ) );
		$out = array();
		foreach ( $res->get_data()['tabs'] as $t ) {
			$out[ $t['key'] ] = array( $t['label'], $t['fields'] );
		}
		return $out;
	}
	$out = array();
	foreach ( Rezervacie\Admin\SettingsPage::tabs() as $k => $t ) {
		$fields = array();
		foreach ( $t[1] as $f ) {
			if ( isset( $f['options'] ) ) {
				$pairs = array();
				foreach ( $f['options'] as $ov => $ol ) {
					$pairs[] = array( (string) $ov, (string) $ol );
				}
				$f['options'] = $pairs;
			}
			$fields[] = $f;
		}
		$out[ $k ] = array( $t[0], $fields );
	}
	return $out;
};

foreach ( array( 'en_US', 'sk_SK' ) as $loc ) {
	switch_to_locale( $loc );
	Rezervacie\Settings::flush();
	$out['tabs'][ $loc ] = $tabs_now();
	restore_current_locale();
	Rezervacie\Settings::flush();
}

/** Vstup pre pole podľa typu a varianty (0–2). */
$input = function ( array $f, int $v ) {
	switch ( $f['type'] ?? 'text' ) {
		case 'checkbox':
			return array( '1', null, '0' )[ $v ];
		case 'number':
			return array( '12.50', '3', 'abc' )[ $v ];
		case 'textarea':
			return array( "Riadok 1\r\n<script>x</script> Riadok 2  \n", "Dobrý deň {meno},\n\nďakujeme.", '' )[ $v ];
		case 'select':
			$o = $f['options'];
			return array( $o[0][0], $o[ count( $o ) - 1 ][0], 'neexistuje' )[ $v ];
		case 'email':
			return array( ' Test@Example.com ', 'bad email', '' )[ $v ];
		case 'url':
			return array( 'https://example.com/a b?x=1&y=<2>', 'javascript:alert(1)', '' )[ $v ];
		case 'color':
			return array( '#ABCDEF', '#abc', 'red' )[ $v ];
		case 'hours':
			return array(
				array(
					'days' => array(
						1 => array(
							'open'      => '1',
							'intervals' => '8:00-12:00, 13:00-17:30',
						),
						2 => array(
							'open'      => '1',
							'intervals' => 'bad',
						),
						6 => array( 'intervals' => '09:00-12:00' ),
					),
				),
				array(),
				array(
					'days' => array(
						1 => array(
							'open'      => '1',
							'intervals' => '18:00-09:00;10:00-11:00',
						),
					),
				),
			)[ $v ];
		case 'levels':
			return array(
				array(
					array(
						'name'     => ' Zlatá ',
						'min'      => '10',
						'discount' => '150',
					),
					array(
						'name'     => '',
						'min'      => '5',
						'discount' => '5',
					),
					array(
						'name'     => 'Strieborná',
						'min'      => '0',
						'discount' => '5',
					),
				),
				array(
					array(
						'name'     => 'Bronz',
						'min'      => '2.5',
						'discount' => '-3',
					),
				),
				array(),
			)[ $v ];
		default:
			return array( " <b>Ahoj</b>\n  svet  ", 'Salón Ružička & syn', '' )[ $v ];
	}
};

$saved = array();
add_action(
	'rezervacie_settings_saved',
	function ( $tab, $in ) use ( &$saved ) {
		$saved[] = array( $tab, array_keys( (array) $in ) );
	},
	10,
	2
);

$tabs = $out['tabs']['en_US'];
foreach ( $tabs as $tab => $t ) {
	$variants = 'payments' === $tab ? 4 : 3;
	for ( $v = 0; $v < $variants; $v++ ) {
		update_option( 'rzv_settings', $orig, false );
		Rezervacie\Settings::flush();
		$in = array();
		foreach ( $t[1] as $f ) {
			$val = $input( $f, min( $v, 2 ) );
			if ( null !== $val ) {
				$in[ $f['key'] ] = $val;
			}
		}
		if ( 3 === $v ) {
			$in['iban']           = 'SK31 1200 0000 1987 4263 7541';
			$in['qr_enabled']     = '1';
			$in['stripe_secret']  = 'sk_test_abc';
			$in['online_enabled'] = '1';
		}
		$saved = array();
		$err   = null;
		if ( $rest ) {
			$req = new WP_REST_Request( 'POST', $route );
			$req->set_header( 'content-type', 'application/json' );
			$req->set_body( wp_json_encode( array( 'tab' => $tab, 'values' => $in ) ) );
			$res  = rest_do_request( $req );
			$data = $res->get_data();
			$err  = $data['error'] ?? null;
			$st   = $res->get_status();
		} else {
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = wp_slash(
				array(
					'rzv_settings_tab' => $tab,
					's'                => $in,
				)
			);
			$_REQUEST['_wpnonce']      = wp_create_nonce( 'rzv_settings' );
			$stop                      = function () {
				throw new RuntimeException( 'redirect' );
			};
			add_filter( 'wp_redirect', $stop );
			try {
				Rezervacie\Admin\SettingsPage::save();
			} catch ( RuntimeException $e ) {
				unset( $e );
			}
			remove_filter( 'wp_redirect', $stop );
			$err = get_transient( 'rzv_settings_err' ) ?: null;
			delete_transient( 'rzv_settings_err' );
			$st     = 200;
			$_POST  = array();
		}
		$opt = get_option( 'rzv_settings', array() );
		ksort( $opt );
		$out['save'][ $tab ][ $v ] = array(
			'status' => $st,
			'error'  => $err,
			'action' => $saved,
			'option' => $opt,
		);
	}
}
update_option( 'rzv_settings', $orig, false );
Rezervacie\Settings::flush();
echo wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
