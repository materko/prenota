<?php
/**
 * - F8e: HTML starej stránky štatistík pre každé obdobie (wp eval-file, výstup JSON na porovnanie pred a po).
 * - Obdobia: päť predvolieb, vlastný rozsah, rozsah s opačným poradím dátumov a neplatný dátum.
 * - Po F8e slúži výstup ako vzor pre porovnanie stránky z admin-ui v prehliadači.
 * - Režim rest (wp eval-file f16-stats.php rest) vypíše pre rovnaké obdobia odpoveď GET /admin/stats namiesto HTML.
 *
 * @package Rezervacie
 */

wp_set_current_user( 1 );
$cases = array(
	'default'    => array(),
	'month'      => array( 'preset' => 'month' ),
	'last_month' => array( 'preset' => 'last_month' ),
	'30'         => array( 'preset' => '30' ),
	'next30'     => array( 'preset' => 'next30' ),
	'year'       => array( 'preset' => 'year' ),
	'custom'     => array(
		'from' => '2026-11-01',
		'to'   => '2026-12-31',
	),
	'swapped'    => array(
		'from' => '2026-12-31',
		'to'   => '2026-12-01',
	),
	'invalid'    => array(
		'preset' => 'xyz',
		'from'   => '2026-13',
		'to'     => '',
	),
);
$rest  = in_array( 'rest', $args ?? array(), true );
$out   = array();
foreach ( $cases as $k => $get ) {
	if ( $rest ) {
		$req = new WP_REST_Request( 'GET', '/rzv/v1/admin/stats' );
		$req->set_query_params( $get );
		$res       = rest_do_request( $req );
		$out[ $k ] = array(
			'query'  => $get,
			'status' => $res->get_status(),
			'rest'   => rest_get_server()->response_to_data( $res, false ),
		);
		continue;
	}
	$_GET = $get + array( 'page' => 'rzv-stats' );
	ob_start();
	Rezervacie\Admin\Stats::render();
	$out[ $k ] = array(
		'query' => $get,
		'html'  => ob_get_clean(),
	);
}
echo wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
