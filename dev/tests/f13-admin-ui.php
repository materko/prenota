<?php
/**
 * - F8: dáta RZV, ktoré WordPress odovzdá kalendáru administrácie (wp eval-file, výstup JSON na porovnanie pred a po).
 * - Režim manager zostaví dáta pre správcu, režim worker pre prvého aktívneho pracovníka s účtom.
 * - Nonce sa v JSON nahradí textom NONCE, lebo sa mení pri každom behu.
 *
 * @package Rezervacie
 */

$mode = $args[0] ?? 'manager';
if ( 'worker' === $mode ) {
	global $wpdb;
	$uid = (int) $wpdb->get_var( "SELECT user_id FROM {$wpdb->prefix}rzv_workers WHERE user_id > 0 AND active = 1 ORDER BY id LIMIT 1" );
	if ( ! $uid ) {
		echo "{}\n";
		return;
	}
	wp_set_current_user( $uid );
} else {
	wp_set_current_user( 1 );
}
$_GET['page'] = 'rzv-calendar';
Rezervacie\Admin\Admin::assets( '' );
$out = array();
foreach ( array( 'rzv-calendar', 'rzv-admin' ) as $handle ) {
	$data = wp_scripts()->get_data( $handle, 'data' );
	if ( $data ) {
		$out[ $handle ] = preg_replace( '/"nonce":"[^"]*"/', '"nonce":"NONCE"', $data );
	}
}
$out['scripts'] = array();
foreach ( wp_scripts()->queue as $h ) {
	$s                     = wp_scripts()->registered[ $h ];
	$out['scripts'][ $h ] = array( 'src' => preg_replace( '#^.*/plugins/#', '', $s->src ), 'deps' => $s->deps );
}
$out['styles'] = array();
foreach ( wp_styles()->queue as $h ) {
	$s                    = wp_styles()->registered[ $h ];
	$out['styles'][ $h ] = array( 'src' => preg_replace( '#^.*/plugins/#', '', (string) $s->src ), 'deps' => $s->deps );
}
echo wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
