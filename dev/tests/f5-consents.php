<?php
/** Test: súhlasy. Spustenie: sh dev/wp.sh eval-file /dev-scripts/tests/f5-consents.php */
use Rezervacie\Consents;
use Rezervacie\Customers;
use Rezervacie\Install;
use Rezervacie\Db;
global $wpdb;
$ok = function ( $c, $m ) { echo ( $c ? '  OK   ' : '  FAIL ' ) . $m . "\n"; };
Install::maybe_upgrade();
$ok( (bool) $wpdb->get_var( "SHOW COLUMNS FROM {$wpdb->prefix}rzv_customers LIKE 'marketing_at'" ), 'stĺpec marketing_at existuje' );
$t = Consents::text( 'terms_text' );
$ok( strlen( $t ) > 800 && false === strpos( $t, '{' ), 'podmienky: značky sú nahradené' );
$ok( false !== strpos( Consents::html( "## Nadpis\n\nText <b>" ), '<h3>Nadpis</h3><p>Text &lt;b&gt;</p>' ), 'HTML: nadpis, odsek, escapovanie' );
$cfg = Consents::public_config();
$ok( $cfg['marketing'] && $cfg['all'] && '' !== $cfg['privacy_text'], 'konfigurácia pre formulár' );
$ok( false !== strpos( do_shortcode( '[rezervacie_dokument typ="ochrana"]' ), 'Prevádzkovateľ' ), 'shortcode dokumentu' );
$id  = Customers::upsert( array( 'first_name' => 'Test', 'last_name' => 'Suhlas', 'email' => 'suhlas' . wp_rand() . '@example.com', 'phone' => '', 'marketing' => 0 ) );
$row = Db::row( 'customers', $id );
$ok( ! $row['marketing'] && null === $row['marketing_at'], 'bez súhlasu: dátum prázdny' );
Customers::upsert( array( 'id' => $id, 'marketing' => 1 ) );
$row = Db::row( 'customers', $id );
$ok( 1 === (int) $row['marketing'] && null !== $row['marketing_at'], 'udelenie súhlasu zapíše dátum' );
$wpdb->delete( Db::t( 'customers' ), array( 'id' => $id ) );
