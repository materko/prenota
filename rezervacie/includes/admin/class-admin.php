<?php
/**
 * Administrácia pluginu – menu, CRUD stránky z filtra, assety a export CSV.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Admin;

use Prenota\Core\Admin\Crud\Registry;
use Prenota\Core\Api\AdminApi;
use Prenota\Core\Api\Request;
use Rezervacie\Access;
use Rezervacie\Booking;
use Rezervacie\Bridge\Wp;
use Rezervacie\Db;
use Rezervacie\Tags;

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
	 * Pripojí hooky administrácie (menu, assety, akcie admin-post).
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'admin_post_rzv_status', array( self::class, 'post_status' ) );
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
		add_submenu_page( 'rzv-calendar', __( 'Bookings', 'rezervacie' ), __( 'All bookings', 'rezervacie' ), $cap, 'rzv-bookings', array( Bookings::class, 'render' ) );
		Catalog::menu( 'top' );
		// Obrazovky CRUD jadra v poradí Registry (služby … štítky, zľavové kódy, poukážky, prenájmy).
		Commerce::menu();
		// Obrazovky z filtra rezervacie_admin_cruds idú za ne, ako predtým za prenájmy.
		foreach ( self::cruds() as $slug => $crud ) {
			$hook = add_submenu_page( 'rzv-calendar', $crud->d['title'], $crud->d['title'], $crud->d['cap'], $slug, array( $crud, 'render' ) );
			add_action( 'load-' . $hook, array( $crud, 'handle' ) );
		}
		add_submenu_page( 'rzv-calendar', __( 'Waitlist', 'rezervacie' ), __( 'Waitlist', 'rezervacie' ), $cap, 'rzv-waitlist', array( Bookings::class, 'render_waitlist' ) );
		Commerce::menu_payments();
		$hook = add_submenu_page( 'rzv-calendar', __( 'Ratings', 'rezervacie' ), __( 'Ratings', 'rezervacie' ), $cap, 'rzv-ratings', array( Extras::class, 'render_ratings' ) );
		add_action( 'load-' . $hook, array( Extras::class, 'handle_ratings' ) );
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
	 * Zmení stav rezervácie (admin-post, overený nonce) a presmeruje späť.
	 */
	public static function post_status(): void {
		$id = absint( wp_unslash( $_GET['id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce sa overuje hneď nižšie cez check_admin_referer().
		check_admin_referer( 'rzv_status_' . $id );
		if ( ! current_user_can( 'rzv_manage' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'rezervacie' ) );
		}
		Booking::set_status( $id, sanitize_key( wp_unslash( $_GET['status'] ?? '' ) ), ! empty( $_GET['notify'] ) );
		wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=rzv-bookings' ) );
		exit;
	}

	/**
	 * Exportuje rezervácie alebo zákazníkov do CSV (admin-post, overený nonce).
	 */
	public static function export_csv(): void {
		check_admin_referer( 'rzv_export' );
		if ( ! current_user_can( 'rzv_manage' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'rezervacie' ) );
		}
		$what = sanitize_key( wp_unslash( $_GET['what'] ?? 'bookings' ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=rezervacie-' . $what . '-' . wp_date( 'Y-m-d' ) . '.csv' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CSV export sa zapisuje priamo do výstupného prúdu php://output, nie do súboru.
		if ( 'customers' === $what ) {
			fputcsv( $out, array( __( 'ID', 'rezervacie' ), __( 'First name', 'rezervacie' ), __( 'Last name', 'rezervacie' ), __( 'Email', 'rezervacie' ), __( 'Phone', 'rezervacie' ), __( 'Tags', 'rezervacie' ), __( 'Marketing', 'rezervacie' ), __( 'Created', 'rezervacie' ) ), ';' );
			foreach ( Db::all( 'customers', '1=1', 'id ASC' ) as $c ) {
				fputcsv( $out, array( $c['id'], $c['first_name'], $c['last_name'], $c['email'], $c['phone'], implode( ', ', array_column( Tags::for_customer( (int) $c['id'] ), 'name' ) ), $c['marketing'] ? __( 'yes', 'rezervacie' ) : __( 'no', 'rezervacie' ), $c['created_at'] ), ';' );
			}
		} else {
			$f = Bookings::filters();
			fputcsv( $out, array( __( 'ID', 'rezervacie' ), __( 'Start', 'rezervacie' ), __( 'End', 'rezervacie' ), __( 'Service', 'rezervacie' ), __( 'Add-ons', 'rezervacie' ), __( 'Staff member', 'rezervacie' ), __( 'Customer', 'rezervacie' ), __( 'Email', 'rezervacie' ), __( 'Phone', 'rezervacie' ), __( 'Status', 'rezervacie' ), __( 'Price', 'rezervacie' ), __( 'Discount', 'rezervacie' ), __( 'Paid', 'rezervacie' ), __( 'Note', 'rezervacie' ), __( 'Answers', 'rezervacie' ), __( 'Source', 'rezervacie' ), __( 'Created', 'rezervacie' ) ), ';' );
			foreach ( Booking::query( $f ) as $b ) {
				fputcsv(
					$out,
					array(
						$b['id'],
						$b['start_at'],
						$b['end_at'],
						$b['service_name'],
						implode( ', ', array_column( $b['addons_list'], 'name' ) ),
						$b['worker_name'],
						$b['customer_name'],
						$b['email'],
						$b['phone'],
						$b['status_label'],
						number_format( (float) $b['price'], 2, ',', '' ),
						number_format( (float) $b['discount'], 2, ',', '' ),
						number_format( (float) $b['paid'], 2, ',', '' ),
						$b['note'],
						implode( ' | ', array_map( fn( $a ) => $a['label'] . ': ' . $a['value'], $b['answers_list'] ) ),
						$b['source'],
						$b['created_at'],
					),
					';'
				);
			}
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- uzatvorenie výstupného prúdu php://output.
		exit;
	}
}
