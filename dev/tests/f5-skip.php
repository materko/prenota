<?php
/** Test: vynechanie riadku cenníka a zmazanie riadku v cenníku. Spustenie: sh dev/wp.sh eval-file /dev-scripts/tests/f5-skip.php */
use Rezervacie\Cennik;
use Rezervacie\Db;
use Rezervacie\Tree;
use Rezervacie\Health;
global $wpdb;
wp_set_current_user( 1 );
if ( ! Cennik::available() ) {
	echo "Listino (bs-cennik) nie je aktívny – test preskočený\n";
	return;
}
$ok  = function ( $c, $m ) { echo ( $c ? '  OK   ' : '  FAIL ' ) . $m . "\n"; };
$cfg = Cennik::config();
$cfg['enabled'] = 1; $cfg['direction'] = 'both'; $cfg['auto_new'] = 1; $cfg['skip'] = array();
update_option( Cennik::OPTION, $cfg, false );
Cennik::sync( true );
$svc = function ( int $cid ) { $r = Db::all( 'services', 'cennik_id = ' . $cid, 'id ASC' ); return $r[0] ?? null; };
// vyber službu bez rezervácií
$pick = null;
foreach ( Db::all( 'services', 'cennik_id IS NOT NULL', 'id DESC' ) as $s ) {
	if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE service_id = %d', Db::t( 'bookings' ), $s['id'] ) ) ) { $pick = $s; break; }
}
$cid = (int) $pick['cennik_id'];
$n   = count( Db::all( 'services', '1=1', 'id ASC' ) );
Cennik::set_skip( array( $cid ) );
$st = Cennik::sync();
$ok( null === $svc( $cid ) && 1 === $st['removed'], 'vynechaný riadok: služba zmizla' );
$ok( isset( Cennik::items()[ $cid ] ), 'riadok v cenníku ostal' );
$st = Cennik::sync( true );
$ok( null === $svc( $cid ) && 0 === $st['created'], 'ďalšia synchronizácia ho nepreberie' );
$codes = array_column( Health::issues( true ), 'code' );
$ok( ! in_array( 'not_imported', $codes, true ), 'kontrola ho nehlási ako neprebratý' );
Cennik::set_skip( array() );
$st = Cennik::sync();
$ok( null !== $svc( $cid ) && 1 === $st['created'], 'po vrátení sa preberie znova' );
// zmazanie cez editor služieb = vynechať
$t = Tree::get(); $sid = (int) $svc( $cid )['id'];
$drop = function ( &$list ) use ( $sid ) { $list = array_values( array_filter( $list, fn( $s ) => (int) $s['id'] !== $sid ) ); };
foreach ( $t['categories'] as &$c ) { $drop( $c['services'] ); foreach ( $c['children'] as &$k ) { $drop( $k['services'] ); } unset( $k ); } unset( $c );
$r = Tree::save( $t );
$ok( ! is_wp_error( $r ) && null === $svc( $cid ) && in_array( $cid, Cennik::config()['skip'], true ), 'zmazanie v editore: služba preč, riadok vynechaný' );
Cennik::set_skip( array() ); Cennik::sync();
// zmazanie riadku v cenníku
$tree = bs_cennik_get_tree(); $found = false;
$rm = function ( &$items ) use ( $cid, &$found ) { foreach ( $items as $i => $it ) { if ( (int) $it['id'] === $cid ) { unset( $items[ $i ] ); $found = $it; } } $items = array_values( $items ); };
foreach ( $tree['kategorie'] as &$k ) { $rm( $k['polozky'] ); foreach ( $k['podkategorie'] as &$p ) { $rm( $p['polozky'] ); } unset( $p ); } unset( $k );
$before = count( Db::all( 'services', '1=1', 'id ASC' ) );
bs_cennik_save_tree( $tree, 'test zmazania' );
$ok( $found && count( Db::all( 'services', '1=1', 'id ASC' ) ) === $before - 1, 'zmazaný riadok cenníka: služba sa odstráni sama' );
echo "počet služieb na začiatku $n, teraz " . count( Db::all( 'services', '1=1', 'id ASC' ) ) . " (riadok „{$found['nazov']}“ je z demo cenníka zmazaný)\n";
