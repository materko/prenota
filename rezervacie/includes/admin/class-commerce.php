<?php
/**
 * Administrácia: obrazovky CRUD jadra (služby, pracovníci, zákazníci, zľavové kódy, poukážky…) a platby nad REST jadra.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Admin;

use Prenota\Core\Admin\Crud\Registry;
use Rezervacie\Bridge\Wp;

defined( 'ABSPATH' ) || exit;

/**
 * Menu a kontajnery obrazoviek CRUD jadra a platieb, ktoré vykreslí admin-ui nad REST jadra.
 */
class Commerce {

	/**
	 * Texty položiek menu podľa slugu obrazovky (nadpis stránky je názov obrazovky z jadra).
	 *
	 * @return array<string,string>
	 */
	private static function labels(): array {
		return array(
			'rzv-customers'     => __( 'Customers', 'rezervacie' ),
			'rzv-tags'          => __( 'Customer tags', 'rezervacie' ),
			'rzv-services'      => __( 'Services – details', 'rezervacie' ),
			'rzv-categories'    => __( 'Categories – details', 'rezervacie' ),
			'rzv-addons'        => __( 'Add-ons', 'rezervacie' ),
			'rzv-workers'       => __( 'Staff', 'rezervacie' ),
			'rzv-blocked'       => __( 'Blocked times', 'rezervacie' ),
			'rzv-resources'     => __( 'Rooms, equipment, items', 'rezervacie' ),
			'rzv-fields'        => __( 'Form questions', 'rezervacie' ),
			'rzv-rentals'       => __( 'Rentals', 'rezervacie' ),
			'rzv-coupons'       => __( 'Discount codes', 'rezervacie' ),
			'rzv-voucher-types' => __( 'Vouchers – offering', 'rezervacie' ),
			'rzv-vouchers'      => __( 'Sold vouchers', 'rezervacie' ),
		);
	}

	/**
	 * Zaregistruje podstránky obrazoviek CRUD jadra v poradí Admin\Crud\Registry.
	 */
	public static function menu(): void {
		$labels = self::labels();
		foreach ( Wp::kernel()->get( Registry::class )->all() as $slug => $screen ) {
			$hook = add_submenu_page(
				'rzv-calendar',
				$screen->title,
				$labels[ $slug ] ?? $screen->title,
				'rzv_manage',
				$slug,
				function () use ( $slug ) {
					self::render_crud( $slug );
				}
			);
			add_action(
				'load-' . $hook,
				function () use ( $slug ) {
					self::assets( $slug );
				}
			);
		}
	}

	/**
	 * Zaregistruje podstránku Platby.
	 */
	public static function menu_payments(): void {
		$hook = add_submenu_page( 'rzv-calendar', __( 'Payments', 'rezervacie' ), __( 'Payments', 'rezervacie' ), 'rzv_manage', 'rzv-payments', array( self::class, 'render_payments' ) );
		add_action(
			'load-' . $hook,
			function () {
				self::assets( 'rzv-payments' );
			}
		);
	}

	/**
	 * Vypíše kontajner obrazovky CRUD; zoznam a formulár doplní admin-ui/crud.js.
	 *
	 * @param string $slug Slug obrazovky.
	 */
	public static function render_crud( string $slug ): void {
		echo '<div class="wrap rzv-admin" id="rzv-crud" data-slug="' . esc_attr( $slug ) . '"></div>';
	}

	/**
	 * Vypíše kontajner stránky Platby; zoznam doplní admin-ui/payments.js.
	 */
	public static function render_payments(): void {
		echo '<div class="wrap rzv-admin" id="rzv-payments"></div>';
	}

	/**
	 * Zaradí skript obrazovky a odovzdá mu adresu REST, nonce a adresu stránky (hook load-{stránka}).
	 *
	 * @param string $page Slug stránky (obrazovka CRUD alebo rzv-payments).
	 */
	public static function assets( string $page ): void {
		$host = array(
			'api'   => esc_url_raw( rest_url( 'rzv/v1' ) ),
			'nonce' => wp_create_nonce( 'wp_rest' ),
			// Ako wp.apiFetch: texty a chyby z REST v jazyku používateľa.
			'query' => '?_locale=user',
			'page'  => admin_url( 'admin.php?page=' . $page ),
		);
		if ( 'rzv-payments' === $page ) {
			wp_enqueue_script( 'rzv-payments', REZERVACIE_URL . 'admin-ui/payments.js', array( 'wp-i18n' ), REZERVACIE_VERSION, true );
			wp_set_script_translations( 'rzv-payments', 'rezervacie', REZERVACIE_DIR . 'languages' );
			wp_add_inline_script( 'rzv-payments', 'window.rzvPaymentsHost = ' . wp_json_encode( $host ) . ';', 'before' );
			return;
		}
		$host['slug'] = $page;
		wp_enqueue_script( 'rzv-crud', REZERVACIE_URL . 'admin-ui/crud.js', array( 'wp-i18n' ), REZERVACIE_VERSION, true );
		wp_set_script_translations( 'rzv-crud', 'rezervacie', REZERVACIE_DIR . 'languages' );
		wp_add_inline_script( 'rzv-crud', 'window.rzvCrudHost = ' . wp_json_encode( $host ) . ';', 'before' );
	}
}
