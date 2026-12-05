<?php
/**
 * Plugin Name: Rezervácie
 * Description: Online rezervačný systém – služby, pracovníci, prenájmy, online formulár, kalendár, e-maily, storno, čakacia listina, zľavové kódy, poukážky a permanentky, QR a online platby, hodnotenia, vernostný program, štatistiky, synchronizácia s kalendármi (Google, CalDAV, .ics).
 * Version: 0.5.11
 * Requires at least: 6.2
 * Requires PHP: 8.0
 * Author: Salonik AKTA
 * Text Domain: rezervacie
 *
 * @package Rezervacie
 */

defined( 'ABSPATH' ) || exit;

define( 'REZERVACIE_VERSION', '0.5.11' );
define( 'REZERVACIE_DB_VERSION', 6 );
define( 'REZERVACIE_FILE', __FILE__ );
define( 'REZERVACIE_DIR', plugin_dir_path( __FILE__ ) );
define( 'REZERVACIE_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	function ( $class_name ) {
		if ( strpos( $class_name, 'Rezervacie\\' ) !== 0 ) {
			return;
		}
		$rel   = strtolower( str_replace( array( 'Rezervacie\\', '_' ), array( '', '-' ), $class_name ) );
		$rel   = str_replace( '\\', '/', $rel );
		$parts = explode( '/', $rel );
		$last  = array_pop( $parts );
		$path  = REZERVACIE_DIR . 'includes/' . ( $parts ? implode( '/', $parts ) . '/' : '' ) . 'class-' . $last . '.php';
		if ( is_readable( $path ) ) {
			require $path;
		}
	}
);

add_filter(
	'cron_schedules',
	function ( $s ) {
		$s['rzv_quarter'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => 'Každých 15 minút',
		);
		return $s;
	}
);

register_activation_hook( __FILE__, array( 'Rezervacie\\Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Rezervacie\\Install', 'deactivate' ) );

add_action(
	'plugins_loaded',
	function () {
		Rezervacie\Plugin::instance();
	}
);
// Upgrade až na init – vytváranie stránok potrebuje inicializovaný $wp_rewrite.
add_action( 'init', array( 'Rezervacie\\Install', 'maybe_upgrade' ), 1 );
