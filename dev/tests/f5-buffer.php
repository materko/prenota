<?php
/** Test: stĺpec rezervy v editore služieb. Spustenie: sh dev/wp.sh eval-file /dev-scripts/tests/f5-buffer.php */
use Rezervacie\Tree;
use Rezervacie\Db;
wp_set_current_user( 1 );
$t   = Tree::get();
$svc = null;
foreach ( $t['categories'] as $ci => $c ) {
	if ( $c['services'] ) {
		$svc = array( $ci, 0 );
		break;
	}
}
$old = $t['categories'][ $svc[0] ]['services'][0];
$t['categories'][ $svc[0] ]['services'][0]['buffer'] = 25;
$r   = Tree::save( $t );
$row = Db::row( 'services', (int) $old['id'] );
echo ( ! is_wp_error( $r ) && 25 === (int) $row['buffer_after'] ) ? "OK buffer ulozeny\n" : "FAIL buffer\n";
$t = Tree::get();
unset( $t['categories'][ $svc[0] ]['services'][0]['buffer'] );
Tree::save( $t );
$row = Db::row( 'services', (int) $old['id'] );
echo 25 === (int) $row['buffer_after'] ? "OK bez kluca sa nemeni\n" : "FAIL bez kluca\n";
$t = Tree::get();
$t['categories'][ $svc[0] ]['services'][0]['buffer'] = (int) $old['buffer'];
Tree::save( $t );
