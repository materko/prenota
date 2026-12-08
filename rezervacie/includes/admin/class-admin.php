<?php
/**
 * Administrácia pluginu – menu, CRUD stránky z filtra, assety a export CSV.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Admin;

use Prenota\Core\Admin\Crud\Registry;
use Prenota\Core\Admin\Lists\BookingsExport;
use Prenota\Core\Api\AdminApi;
use Prenota\Core\Api\Request;
use Rezervacie\Access;
use Rezervacie\Bridge\Wp;

defined( 'ABSPATH' ) || exit;

/**
 * Registrácia administrácie rezervačného systému.
 */
class Admin {

	/**
	 * Vytvorené CRUD stránky z filtra podľa slugu (cache; null = ešte nezostavené).
	 *
	 * @var array<string,Crud>|null
	 */
	private static ?array $cruds = null;

	/**
	 * Pripojí hooky administrácie (menu, assety, export CSV cez admin-post).
	 *
	 * Zmenu stavu rezervácie (predtým admin-post rzv_status) robí trasa REST POST /admin/bookings/{id}/status.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'admin_post_rzv_export', array( self::class, 'export_csv' ) );
	}

	/**
	 * Vráti (a pri prvom volaní zostaví) CRUD stránky z filtra rezervacie_admin_cruds.
	 *
	 * Vstavané obrazovky (služby, kategórie, pracovníci, doplnky, miestnosti, otázky, blokované časy, zákazníci,
	 * štítky, zľavové kódy, poukážky a prenájmy) sú v jadre (Admin\Crud\Registry) a filter ich neobsahuje.
	 * Filter dostane prázdne pole; obrazovky, ktoré pridá, obsluhuje starý Crud. Slug obrazovky jadra sa preskočí.
	 *
	 * @return array<string,Crud> CRUD stránky podľa slugu.
	 */
	public static function cruds(): array {
		if ( null !== self::$cruds ) {
			return self::$cruds;
		}
		$core        = Wp::kernel()->get( Registry::class )->all();
		self::$cruds = array();
		foreach ( (array) apply_filters( 'rezervacie_admin_cruds', array() ) as $slug => $def ) {
			if ( is_array( $def ) && ! isset( $core[ $slug ] ) ) {
				self::$cruds[ $slug ] = new Crud( $def + array( 'slug' => $slug ) );
			}
		}
		return self::$cruds;
	}

	/**
	 * Zaregistruje hlavné menu a podstránky administrácie.
	 */
	public static function menu(): void {
		if ( ! Access::manager() ) {
			if ( Access::is_worker() ) {
				// Pracovník: len vlastný kalendár, bez ostatných stránok.
				add_menu_page( __( 'My calendar', 'rezervacie' ), __( 'My calendar', 'rezervacie' ), 'rzv_worker', 'rzv-calendar', array( Calendar::class, 'render' ), 'dashicons-calendar-alt', 26 );
			}
			return;
		}
		$cap = 'rzv_manage';
		add_menu_page( __( 'Bookings', 'rezervacie' ), __( 'Bookings', 'rezervacie' ), $cap, 'rzv-calendar', array( Calendar::class, 'render' ), 'dashicons-calendar-alt', 26 );
		add_submenu_page( 'rzv-calendar', __( 'Calendar', 'rezervacie' ), __( 'Calendar', 'rezervacie' ), $cap, 'rzv-calendar', array( Calendar::class, 'render' ) );
		$hook = add_submenu_page( 'rzv-calendar', __( 'Bookings', 'rezervacie' ), __( 'All bookings', 'rezervacie' ), $cap, 'rzv-bookings', array( Bookings::class, 'render' ) );
		add_action( 'load-' . $hook, Lists::loader( 'rzv-bookings' ) );
		Catalog::menu( 'top' );
		// Obrazovky CRUD jadra v poradí Registry (služby … štítky, zľavové kódy, poukážky, prenájmy).
		Commerce::menu();
		// Obrazovky z filtra rezervacie_admin_cruds idú za ne, ako predtým za prenájmy.
		foreach ( self::cruds() as $slug => $crud ) {
			$hook = add_submenu_page( 'rzv-calendar', $crud->d['title'], $crud->d['title'], $crud->d['cap'], $slug, array( $crud, 'render' ) );
			add_action( 'load-' . $hook, array( $crud, 'handle' ) );
		}
		$hook = add_submenu_page( 'rzv-calendar', __( 'Waitlist', 'rezervacie' ), __( 'Waitlist', 'rezervacie' ), $cap, 'rzv-waitlist', array( Bookings::class, 'render_waitlist' ) );
		add_action( 'load-' . $hook, Lists::loader( 'rzv-waitlist' ) );
		Commerce::menu_payments();
		$hook = add_submenu_page( 'rzv-calendar', __( 'Ratings', 'rezervacie' ), __( 'Ratings', 'rezervacie' ), $cap, 'rzv-ratings', array( Extras::class, 'render_ratings' ) );
		add_action( 'load-' . $hook, Lists::loader( 'rzv-ratings' ) );
		$hook = add_submenu_page( 'rzv-calendar', __( 'Statistics', 'rezervacie' ), __( 'Statistics', 'rezervacie' ), $cap, 'rzv-stats', array( Stats::class, 'render' ) );
		add_action( 'load-' . $hook, array( Stats::class, 'assets' ) );
		Catalog::menu( 'bottom' );
		do_action( 'rezervacie_admin_menu', 'rzv-calendar' );
		$hook = add_submenu_page( 'rzv-calendar', __( 'Settings', 'rezervacie' ), __( 'Settings', 'rezervacie' ), 'manage_options', 'rzv-settings', array( SettingsPage::class, 'render' ) );
		add_action( 'load-' . $hook, array( SettingsPage::class, 'assets' ) );
	}

	/**
	 * Zaradí štýly a skripty administrácie a odovzdá JS dáta (RZV) na stránkach pluginu.
	 *
	 * @param string $hook Hook aktuálnej stránky (nepoužitý, vyžaduje ho podpis hooku admin_enqueue_scripts).
	 */
	public static function assets( $hook ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- podpis hooku admin_enqueue_scripts.
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- iba zistenie aktuálnej stránky administrácie.
		if ( 0 !== strpos( $page, 'rzv-' ) ) {
			return;
		}
		wp_enqueue_style( 'rzv-calendar', REZERVACIE_URL . 'admin-ui/calendar.css', array(), REZERVACIE_VERSION );
		wp_enqueue_style( 'rzv-admin', REZERVACIE_URL . 'assets/admin.css', array( 'rzv-calendar' ), REZERVACIE_VERSION );
		wp_enqueue_media();
		wp_enqueue_script( 'rzv-calendar', REZERVACIE_URL . 'admin-ui/calendar.js', array( 'wp-i18n' ), REZERVACIE_VERSION, true );
		wp_set_script_translations( 'rzv-calendar', 'rezervacie', REZERVACIE_DIR . 'languages' );
		wp_enqueue_script( 'rzv-admin', REZERVACIE_URL . 'assets/admin.js', array( 'rzv-calendar', 'wp-i18n' ), REZERVACIE_VERSION, true );
		wp_set_script_translations( 'rzv-admin', 'rezervacie', REZERVACIE_DIR . 'languages' );
		// Dáta kalendára zostaví jadro (rovnaké ako GET /admin/bootstrap); WordPress pridá adresu API a nonce.
		$data = Wp::kernel()->get( AdminApi::class )->bootstrap( new Request( 'GET', '/admin/bootstrap' ) );
		wp_localize_script(
			'rzv-calendar',
			'RZV',
			array_merge(
				array(
					'api'   => esc_url_raw( rest_url( 'rzv/v1' ) ),
					'nonce' => wp_create_nonce( 'wp_rest' ),
				),
				$data
			)
		);
	}

	/**
	 * Exportuje rezervácie alebo zákazníkov do CSV (admin-post, overený nonce).
	 *
	 * Obsah a názov súboru zostaví jadro (BookingsExport, rovnako ako GET /admin/export); tu sa len pošlú hlavičky.
	 */
	public static function export_csv(): void {
		check_admin_referer( 'rzv_export' );
		if ( ! current_user_can( 'rzv_manage' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'rezervacie' ) );
		}
		$file = Wp::kernel()->get( BookingsExport::class )->csv( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- jadro čistí what a filtre rovnako ako zoznam rezervácií.
		nocache_headers();
		header( 'Content-Type: ' . $file['content_type'] );
		header( 'Content-Disposition: attachment; filename=' . $file['filename'] );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, $file['csv'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CSV export sa zapisuje priamo do výstupného prúdu php://output, nie do súboru.
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- uzatvorenie výstupného prúdu php://output.
		exit;
	}
}
