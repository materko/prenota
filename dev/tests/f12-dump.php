<?php
/**
 * - F7: výpis tabuliek pluginu a dát z migrácie na porovnanie pred a po (wp eval-file, režim dump alebo seed).
 * - Režim seed vloží do starej verzie zákazníka so štítkami v texte a otázku bez rozsahu služieb.
 * - Režim dump vypíše SHOW CREATE TABLE bez počítadla AUTO_INCREMENT, verziu DB a dáta migrácie v5.
 *
 * @package Rezervacie
 */

global $wpdb;
$mode = $args[0] ?? 'dump';
$p    = $wpdb->prefix . 'rzv_';

if ( 'seed' === $mode ) {
	$wpdb->suppress_errors( true );
	$wpdb->insert( $p . 'customers', array( 'first_name' => 'Eva', 'last_name' => 'Test', 'email' => 'eva@example.test', 'phone' => '+421900000000', 'tags' => 'VIP; Nový', 'created_at' => '2026-01-01 10:00:00' ) );
	$wpdb->insert( $p . 'fields', array( 'label' => 'Otázka', 'all_services' => 0 ) );
	echo 'seed: ' . (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}customers" ) . "\n";
	return;
}

$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $p ) . '%' ) );
sort( $tables );
foreach ( $tables as $t ) {
	$row = $wpdb->get_row( "SHOW CREATE TABLE `$t`", ARRAY_N );
	echo preg_replace( '/ AUTO_INCREMENT=\d+/', '', $row[1] ) . ";\n\n";
}
echo 'rzv_db_version=' . get_option( 'rzv_db_version' ) . "\n";
echo 'rzv_migrated_v5=' . get_option( 'rzv_migrated_v5' ) . "\n";
foreach ( $wpdb->get_results( "SELECT name, color, alert, note, priority FROM {$p}tags ORDER BY name", ARRAY_A ) as $r ) {
	echo 'tag: ' . implode( ' | ', $r ) . "\n";
}
echo 'customer_tag: ' . $wpdb->get_var( "SELECT COUNT(*) FROM {$p}customer_tag" ) . "\n";
foreach ( $wpdb->get_results( "SELECT label, all_services, applies FROM {$p}fields ORDER BY id", ARRAY_A ) as $r ) {
	echo 'field: ' . implode( ' | ', $r ) . "\n";
}
