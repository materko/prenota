<?php
/**
 * Verejná časť pluginu – shortcody a stránka poukážky.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Registrácia shortcodov a štýlov/skriptov rezervačného widgetu.
 */
class Frontend {

	/**
	 * Zaregistruje shortcody a hooky pre assety a stránku poukážky.
	 */
	public static function init(): void {
		add_shortcode( 'rezervacie', array( self::class, 'shortcode' ) );
		add_shortcode( 'rezervacie_poukazky', array( self::class, 'shortcode_vouchers' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'register_assets' ) );
		add_action( 'template_redirect', array( self::class, 'voucher_page' ) );
	}

	/**
	 * Zaregistruje štýl a skripty widgetu (bez zaradenia do fronty).
	 */
	public static function register_assets(): void {
		wp_register_style( 'rzv-widget', REZERVACIE_URL . 'assets/widget.css', array(), REZERVACIE_VERSION );
		// Vlastné CSS z nastavení a voliteľný súbor rezervacie/widget.css v (detskej) téme.
		$css = trim( wp_strip_all_tags( (string) Settings::get( 'look_css' ) ) );
		if ( '' !== $css ) {
			wp_add_inline_style( 'rzv-widget', $css );
		}
		$theme_css = locate_template( 'rezervacie/widget.css' );
		if ( $theme_css ) {
			wp_register_style( 'rzv-widget-theme', get_theme_file_uri( 'rezervacie/widget.css' ), array( 'rzv-widget' ), (string) filemtime( $theme_css ) );
		}
		wp_register_script( 'rzv-qrcode', REZERVACIE_URL . 'assets/vendor/qrcode.js', array(), '1.4.4', true );
		wp_register_script( 'rzv-widget', REZERVACIE_URL . 'assets/widget.js', array( 'rzv-qrcode' ), REZERVACIE_VERSION, true );
	}

	/**
	 * Zaradí štýly a skripty widgetu do stránky.
	 */
	private static function enqueue(): void {
		if ( ! wp_script_is( 'rzv-widget', 'registered' ) ) {
			self::register_assets();
		}
		wp_enqueue_style( 'rzv-widget' );
		if ( wp_style_is( 'rzv-widget-theme', 'registered' ) ) {
			wp_enqueue_style( 'rzv-widget-theme' );
		}
		wp_enqueue_script( 'rzv-widget' );
	}

	/**
	 * Triedy a CSS premenné widgetu podľa nastavení a atribútov shortcodu.
	 *
	 * Štýl „theme“ nič nevnucuje – farby a písma si formulár berie z témy (pozri assets/widget.css).
	 *
	 * @param array<string,mixed> $atts Atribúty shortcodu (preset, accent, radius, buttons, class).
	 * @return array{0:string,1:string} Triedy a hodnota atribútu style.
	 */
	public static function look( array $atts = array() ): array {
		return self::core()->look( $atts );
	}

	/**
	 * Shortcode [rezervacie category="ID" service="ID" worker="ID"] – vykreslí rezervačný widget.
	 *
	 * Vzhľad pre jednu stránku: preset="theme|light|dark|custom" accent="#hex" radius="px" buttons="pill|round|square" class="…".
	 *
	 * @param array<string,mixed>|string $atts Atribúty shortcodu.
	 * @return string HTML kontajner widgetu s konfiguráciou v data-config.
	 */
	public static function shortcode( $atts ): string {
		$atts = shortcode_atts(
			array(
				'category' => '',
				'service'  => '',
				'worker'   => '',
				'preset'   => '',
				'accent'   => '',
				'radius'   => '',
				'buttons'  => '',
				'class'    => '',
			),
			$atts,
			'rezervacie'
		);
		self::enqueue();
		[$class, $style] = self::look( $atts );

		$cfg = self::config( $atts );
		$id  = 'rzv-' . wp_generate_password( 6, false, false );
		return sprintf(
			'<div id="%1$s" class="%4$s" style="%2$s" data-config="%3$s"><noscript>%5$s</noscript><div class="rzv-loading">%6$s</div></div>',
			esc_attr( $id ),
			esc_attr( $style ),
			esc_attr( wp_json_encode( $cfg ) ),
			esc_attr( $class ),
			esc_html__( 'Booking requires JavaScript.', 'rezervacie' ),
			esc_html__( 'Loading…', 'rezervacie' )
		);
	}

	/**
	 * Konfigurácia widgetu pre shortcode, vloženie na iný web (Embed) aj iframe.
	 *
	 * @param array<string,mixed>      $atts    Atribúty category, service, worker (ID).
	 * @param string                   $mode    'booking' alebo 'vouchers'.
	 * @param array<string,mixed>|null $request Parametre adresy (rzv_manage, rzv_paid, rzv_pay); predvolene $_GET.
	 * @return array<string,mixed> Hodnota atribútu data-config.
	 */
	public static function config( array $atts, string $mode = 'booking', ?array $request = null ): array {
		$q = wp_unslash( $request ?? $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verejný odkaz so správou rezervácie (vlastný token) a návrat z platobnej brány, iba čítanie.
		return self::core()->config( $atts, $mode, is_array( $q ) ? $q : array(), esc_url_raw( rest_url( Rest::NS ) ), is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '' );
	}

	/**
	 * Shortcode [rezervacie_poukazky] – predaj darčekových poukážok a permanentiek.
	 *
	 * @param array<string,mixed>|string $atts Atribúty shortcodu (vzhľad: preset, accent, radius, buttons, class).
	 * @return string HTML kontajner widgetu s konfiguráciou v data-config.
	 */
	public static function shortcode_vouchers( $atts ): string {
		self::enqueue();
		[$class, $style] = self::look( is_array( $atts ) ? $atts : array() );
		$cfg             = self::config( array(), 'vouchers' );
		return sprintf(
			'<div class="%3$s rzv-shop" style="%1$s" data-config="%2$s"><div class="rzv-loading">%4$s</div></div>',
			esc_attr( $style ),
			esc_attr( wp_json_encode( $cfg ) ),
			esc_attr( $class ),
			esc_html__( 'Loading…', 'rezervacie' )
		);
	}

	/**
	 * Odkaz ?rzv_voucher=token – samostatná stránka s poukážkou na tlač.
	 */
	public static function voucher_page(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verejný odkaz na poukážku s vlastným tokenom, iba čítanie.
		if ( empty( $_GET['rzv_voucher'] ) ) {
			return;
		}
		$token = sanitize_text_field( wp_unslash( $_GET['rzv_voucher'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- viď vyššie.
		$res   = Bridge\Wp::kernel()->get( \Prenota\Core\Page\VoucherPage::class )->render( $token );
		if ( null === $res ) {
			return;
		}
		Bridge\Page::send( $res );
	}

	/**
	 * Formulár v jadre (vzhľad, konfigurácia a texty).
	 */
	private static function core(): \Prenota\Core\Page\Widget {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Page\Widget::class );
	}
}
