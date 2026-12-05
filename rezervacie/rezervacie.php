<?php
/**
 * Plugin Name: Prenota
 * Description: Online booking system – services, staff, rentals, booking form, calendar, e-mails, cancellations, waitlist, discount codes, vouchers and passes, QR and online payments, reviews, loyalty program, statistics, calendar sync (Google, CalDAV, .ics).
 * Version: 0.6.0
 * Requires at least: 6.2
 * Requires PHP: 8.0
 * Author: Parmigiana
 * Text Domain: rezervacie
 * Domain Path: /languages
 *
 * @package Rezervacie
 */

defined( 'ABSPATH' ) || exit;

define( 'REZERVACIE_VERSION', '0.6.0' );
define( 'REZERVACIE_DB_VERSION', 7 );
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

// Jadro bez WordPressu (PSR-4): v zipe je v core/, pri vývoji sa core/src pripojí na rovnaké miesto.
spl_autoload_register(
	function ( $class_name ) {
		if ( strpos( $class_name, 'Prenota\\Core\\' ) !== 0 ) {
			return;
		}
		$path = REZERVACIE_DIR . 'core/' . str_replace( '\\', '/', substr( $class_name, 13 ) ) . '.php';
		if ( is_readable( $path ) ) {
			require $path;
		}
	}
);
require_once REZERVACIE_DIR . 'core/functions.php';

add_filter(
	'cron_schedules',
	function ( $s ) {
		$s['rzv_quarter'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 15 minutes', 'rezervacie' ),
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
// Preklady: languages/rezervacie-<jazyk>.mo (aj .l10n.php), texty v kóde sú po anglicky.
add_action(
	'init',
	function () {
		load_plugin_textdomain( 'rezervacie', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	},
	0
);
// Upgrade až na init – vytváranie stránok potrebuje inicializovaný $wp_rewrite.
add_action( 'init', array( 'Rezervacie\\Install', 'maybe_upgrade' ), 1 );
