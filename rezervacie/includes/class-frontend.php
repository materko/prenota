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
		$s      = Settings::all();
		$preset = in_array( $atts['preset'] ?? '', array( 'theme', 'light', 'dark', 'custom' ), true ) ? $atts['preset'] : (string) $s['look_preset'];
		$btn    = in_array( $atts['buttons'] ?? '', array( 'pill', 'round', 'square' ), true ) ? $atts['buttons'] : (string) $s['look_buttons'];
		$vars   = array( '--rzv-fallback' => (string) $s['color_primary'] );
		$accent = sanitize_hex_color( (string) ( $atts['accent'] ?? '' ) );
		if ( ! $accent && ( 'custom' === $preset || ! empty( $s['look_custom_color'] ) ) ) {
			$accent = sanitize_hex_color( (string) $s['color_primary'] );
		}
		if ( $accent ) {
			$vars['--rzv-user-accent'] = $accent;
		}
		if ( 'custom' === $preset ) {
			$vars['--rzv-user-bg']   = sanitize_hex_color( (string) $s['look_color_bg'] ) ?: '#ffffff';
			$vars['--rzv-user-text'] = sanitize_hex_color( (string) $s['look_color_text'] ) ?: '#222222';
		}
		$radius               = isset( $atts['radius'] ) && '' !== $atts['radius'] ? (int) $atts['radius'] : (int) $s['look_radius'];
		$vars['--rzv-radius'] = max( 0, min( 40, $radius ) ) . 'px';
		$vars['--rzv-width']  = max( 320, min( 1600, (int) $s['look_width'] ) ) . 'px';
		$vars                 = (array) apply_filters( 'rezervacie_widget_style', $vars, $atts );
		$style                = '';
		foreach ( $vars as $k => $v ) {
			if ( preg_match( '/^--[a-z0-9-]+$/', (string) $k ) && ! preg_match( '/[;{}<>]/', (string) $v ) ) {
				$style .= $k . ':' . $v . ';';
			}
		}
		$class = 'rzv-widget rzv-preset--' . $preset . ' rzv-buttons--' . $btn;
		foreach ( preg_split( '/\s+/', (string) ( $atts['class'] ?? '' ) ) as $c ) {
			$class .= '' !== $c ? ' ' . sanitize_html_class( $c ) : '';
		}
		return array( $class, $style );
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
		$q = $request ?? $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verejný odkaz so správou rezervácie (vlastný token) a návrat z platobnej brány, iba čítanie.
		if ( 'vouchers' === $mode ) {
			return array(
				'api'   => esc_url_raw( rest_url( Rest::NS ) ),
				'nonce' => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
				'mode'  => 'vouchers',
				'i18n'  => self::i18n(),
			);
		}
		$ids = array_merge(
			array(
				'category' => '',
				'service'  => '',
				'worker'   => '',
			),
			array_intersect_key( $atts, array_flip( array( 'category', 'service', 'worker' ) ) )
		);
		return array(
			'api'     => esc_url_raw( rest_url( Rest::NS ) ),
			'nonce'   => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
			'color'   => Settings::get( 'color_primary' ),
			'preset'  => array_map( 'intval', $ids ),
			'manage'  => isset( $q['rzv_manage'] ) ? sanitize_text_field( wp_unslash( $q['rzv_manage'] ) ) : '',
			'paid'    => isset( $q['rzv_paid'] ) ? sanitize_key( wp_unslash( $q['rzv_paid'] ) ) : ( isset( $q['rzv_pay'] ) ? 'cancel' : '' ),
			'locale'  => I18n::current(),
			'i18n'    => self::i18n(),
			'modules' => apply_filters( 'rezervacie_widget_modules', array() ),
		);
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
	 * Preklady a texty pre JavaScript widget.
	 *
	 * @return array<string,string|string[]> Kľúč textu => text (mesiace a dni ako pole).
	 */
	private static function i18n(): array {
		return array(
			'category'         => __( 'Select a category', 'rezervacie' ),
			'categoryDone'     => __( 'Category', 'rezervacie' ),
			'noServices'       => __( 'Online booking is coming soon. Please call us to book.', 'rezervacie' ),
			'serviceDone'      => __( 'Service', 'rezervacie' ),
			'change'           => __( 'Change', 'rezervacie' ),
			'other'            => __( 'Other', 'rezervacie' ),
			'services1'        => _nx( 'service', 'services', 1, 'service count', 'rezervacie' ),
			'services2'        => _nx( 'service', 'services', 2, 'service count', 'rezervacie' ),
			'services5'        => _nx( 'service', 'services', 5, 'service count', 'rezervacie' ),
			'stage1'           => __( 'Service', 'rezervacie' ),
			'stage2'           => __( 'Appointment', 'rezervacie' ),
			'stage3'           => __( 'Your details', 'rezervacie' ),
			'from'             => __( 'from', 'rezervacie' ),
			'duration'         => __( 'Duration', 'rezervacie' ),
			'workerLabel'      => __( 'Staff member', 'rezervacie' ),
			'service'          => __( 'Select a service', 'rezervacie' ),
			'addons'           => __( 'Add-ons', 'rezervacie' ),
			'worker'           => __( 'Select a staff member', 'rezervacie' ),
			'anyWorker'        => __( 'Anyone available', 'rezervacie' ),
			'date'             => __( 'Select a date', 'rezervacie' ),
			'time'             => __( 'Select a time', 'rezervacie' ),
			'details'          => __( 'Enter your details', 'rezervacie' ),
			'firstName'        => __( 'First name', 'rezervacie' ),
			'lastName'         => __( 'Last name', 'rezervacie' ),
			'email'            => __( 'Email', 'rezervacie' ),
			'phone'            => __( 'Phone', 'rezervacie' ),
			'note'             => __( 'Note', 'rezervacie' ),
			'terms'            => __( 'I agree to the terms and conditions', 'rezervacie' ),
			'privacy'          => __( 'Privacy policy', 'rezervacie' ),
			'marketing'        => __( 'I want to receive news and offers', 'rezervacie' ),
			'termsPre'         => __( 'I agree to the', 'rezervacie' ),
			'termsLink'        => __( 'terms and conditions', 'rezervacie' ),
			'termsDocTitle'    => __( 'Terms and Conditions', 'rezervacie' ),
			'selectAll'        => __( 'Select all options', 'rezervacie' ),
			'consentMore'      => __( 'Details', 'rezervacie' ),
			'close'            => __( 'Close', 'rezervacie' ),
			'required'         => __( 'required', 'rezervacie' ),
			'understood'       => __( 'Got it', 'rezervacie' ),
			'termsTitle'       => __( 'Consent to the terms is missing', 'rezervacie' ),
			'termsMissing'     => __( 'You can submit the booking only after agreeing to the terms and conditions. Please check the box.', 'rezervacie' ),
			'book'             => __( 'Book', 'rezervacie' ),
			'noTimes'          => __( 'There are no available times on this day.', 'rezervacie' ),
			'waitlist'         => __( 'Join the waitlist for this day', 'rezervacie' ),
			'waitlistOk'       => __( "You're on the waitlist. We'll email you if a time slot opens up.", 'rezervacie' ),
			'confirmed'        => __( 'Your booking is confirmed', 'rezervacie' ),
			'pending'          => __( 'Your booking was received and is awaiting confirmation', 'rezervacie' ),
			'emailSent'        => __( "We've sent a confirmation to your email.", 'rezervacie' ),
			'newBooking'       => __( 'New booking', 'rezervacie' ),
			'cancel'           => __( 'Cancel booking', 'rezervacie' ),
			'cancelAsk'        => __( 'Are you sure you want to cancel this booking?', 'rezervacie' ),
			'cancelled'        => __( 'Your booking has been cancelled.', 'rezervacie' ),
			'yourBooking'      => __( 'Your booking', 'rezervacie' ),
			'months'           => array(
				_x( 'January', 'month name', 'rezervacie' ),
				_x( 'February', 'month name', 'rezervacie' ),
				_x( 'March', 'month name', 'rezervacie' ),
				_x( 'April', 'month name', 'rezervacie' ),
				_x( 'May', 'month name', 'rezervacie' ),
				_x( 'June', 'month name', 'rezervacie' ),
				_x( 'July', 'month name', 'rezervacie' ),
				_x( 'August', 'month name', 'rezervacie' ),
				_x( 'September', 'month name', 'rezervacie' ),
				_x( 'October', 'month name', 'rezervacie' ),
				_x( 'November', 'month name', 'rezervacie' ),
				_x( 'December', 'month name', 'rezervacie' ),
			),
			'days'             => array(
				_x( 'Mon', 'short weekday', 'rezervacie' ),
				_x( 'Tue', 'short weekday', 'rezervacie' ),
				_x( 'Wed', 'short weekday', 'rezervacie' ),
				_x( 'Thu', 'short weekday', 'rezervacie' ),
				_x( 'Fri', 'short weekday', 'rezervacie' ),
				_x( 'Sat', 'short weekday', 'rezervacie' ),
				_x( 'Sun', 'short weekday', 'rezervacie' ),
			),
			'morning'          => __( 'Morning', 'rezervacie' ),
			'afternoon'        => __( 'Afternoon', 'rezervacie' ),
			'summary'          => __( 'Summary', 'rezervacie' ),
			'total'            => __( 'Total', 'rezervacie' ),
			'min'              => __( 'min.', 'rezervacie' ),
			'error'            => __( 'Something went wrong. Please try again.', 'rezervacie' ),
			'yes'              => __( 'Yes', 'rezervacie' ),
			'no'               => __( 'No', 'rezervacie' ),
			'choose'           => __( '— select —', 'rezervacie' ),
			'codeLabel'        => __( 'Discount code or gift voucher', 'rezervacie' ),
			'codeApply'        => __( 'Apply', 'rezervacie' ),
			'codeRemove'       => __( 'remove', 'rezervacie' ),
			'payTitle'         => __( 'Payment', 'rezervacie' ),
			'payOnline'        => __( 'Pay online by card', 'rezervacie' ),
			'payQr'            => __( 'Pay by bank transfer / QR code', 'rezervacie' ),
			'payQrHint'        => __( 'Scan the QR code in your banking app.', 'rezervacie' ),
			'payRequired'      => __( 'Payment is required to complete the booking', 'rezervacie' ),
			'payUntil'         => __( 'We hold your time slot until', 'rezervacie' ),
			'paidOk'           => __( 'Payment was successful. Thank you!', 'rezervacie' ),
			'paidFail'         => __( 'Payment was not completed.', 'rezervacie' ),
			'payOnlineNow'     => __( 'Pay online now', 'rezervacie' ),
			'redirecting'      => __( 'Redirecting to the payment gateway…', 'rezervacie' ),
			'vouchersTitle'    => __( 'Gift vouchers', 'rezervacie' ),
			'voucherBuy'       => __( 'Order a voucher', 'rezervacie' ),
			'recipient'        => __( 'Who is this voucher for (name on the voucher)', 'rezervacie' ),
			'message'          => __( 'Personal message', 'rezervacie' ),
			'buyer'            => __( 'Your details', 'rezervacie' ),
			'buyerName'        => __( 'First and last name', 'rezervacie' ),
			'validity'         => __( 'Validity', 'rezervacie' ),
			'daysUnit'         => __( 'days', 'rezervacie' ),
			'voucherOk'        => __( 'Thank you for your order!', 'rezervacie' ),
			'voucherPaid'      => __( 'Your voucher is active — we sent it to your email.', 'rezervacie' ),
			'voucherWait'      => __( "We'll email you the voucher as soon as payment is received.", 'rezervacie' ),
			'voucherOpen'      => __( 'View voucher', 'rezervacie' ),
			'couponLabel'      => __( 'Discount code', 'rezervacie' ),
			'price'            => __( 'Price', 'rezervacie' ),
			'paidLabel'        => __( 'Paid', 'rezervacie' ),
			/* translators: %s: remaining amount due */
			'dueRemaining'     => __( '(%s remaining)', 'rezervacie' ),
			'status'           => __( 'Status', 'rezervacie' ),
			'rateVisit'        => __( 'Rate your visit', 'rezervacie' ),
			'amountLabel'      => __( 'Amount', 'rezervacie' ),
			'refLabel'         => __( 'Reference', 'rezervacie' ),
			'beneficiaryLabel' => __( 'Recipient', 'rezervacie' ),
		);
	}
}
