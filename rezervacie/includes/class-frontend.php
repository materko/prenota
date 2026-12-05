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
			'<div id="%1$s" class="%4$s" style="%2$s" data-config="%3$s"><noscript>Rezervácia vyžaduje JavaScript.</noscript><div class="rzv-loading">Načítavam…</div></div>',
			esc_attr( $id ),
			esc_attr( $style ),
			esc_attr( wp_json_encode( $cfg ) ),
			esc_attr( $class )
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
		$ids = array_merge( array( 'category' => '', 'service' => '', 'worker' => '' ), array_intersect_key( $atts, array_flip( array( 'category', 'service', 'worker' ) ) ) );
		return array(
			'api'     => esc_url_raw( rest_url( Rest::NS ) ),
			'nonce'   => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
			'color'   => Settings::get( 'color_primary' ),
			'preset'  => array_map( 'intval', $ids ),
			'manage'  => isset( $q['rzv_manage'] ) ? sanitize_text_field( wp_unslash( $q['rzv_manage'] ) ) : '',
			'paid'    => isset( $q['rzv_paid'] ) ? sanitize_key( wp_unslash( $q['rzv_paid'] ) ) : ( isset( $q['rzv_pay'] ) ? 'cancel' : '' ),
			'locale'  => get_locale(),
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
			'<div class="%3$s rzv-shop" style="%1$s" data-config="%2$s"><div class="rzv-loading">Načítavam…</div></div>',
			esc_attr( $style ),
			esc_attr( wp_json_encode( $cfg ) ),
			esc_attr( $class )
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
		$v = Vouchers::by_token( sanitize_text_field( wp_unslash( $_GET['rzv_voucher'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- viď vyššie.
		if ( ! $v ) {
			return;
		}
		Vouchers::render_print( $v );
		exit;
	}

	/**
	 * Preklady a texty pre JavaScript widget.
	 *
	 * @return array<string,string|string[]> Kľúč textu => text (mesiace a dni ako pole).
	 */
	private static function i18n(): array {
		return array(
			'category'      => 'Vyberte kategóriu',
			'categoryDone'  => 'Kategória',
			'noServices'    => 'Online rezervácia sa pripravuje. Objednajte sa prosím telefonicky.',
			'serviceDone'   => 'Služba',
			'change'        => 'Zmeniť',
			'other'         => 'Ostatné',
			'services1'     => 'služba',
			'services2'     => 'služby',
			'services5'     => 'služieb',
			'stage1'        => 'Služba',
			'stage2'        => 'Termín',
			'stage3'        => 'Vaše údaje',
			'from'          => 'od',
			'duration'      => 'Trvanie',
			'workerLabel'   => 'Pracovník',
			'service'       => 'Vyberte službu',
			'addons'        => 'Doplnkové služby',
			'worker'        => 'Vyberte pracovníka',
			'anyWorker'     => 'Ktokoľvek voľný',
			'date'          => 'Vyberte dátum',
			'time'          => 'Vyberte čas',
			'details'       => 'Vyplňte vaše údaje',
			'firstName'     => 'Meno',
			'lastName'      => 'Priezvisko',
			'email'         => 'E-mail',
			'phone'         => 'Telefón',
			'note'          => 'Poznámka',
			'terms'         => 'Súhlasím so všeobecnými obchodnými podmienkami',
			'privacy'       => 'Zásady ochrany osobných údajov',
			'marketing'     => 'Chcem dostávať novinky a ponuky',
			'termsPre'      => 'Súhlasím so',
			'termsLink'     => 'všeobecnými obchodnými podmienkami',
			'selectAll'     => 'Označiť všetky možnosti',
			'consentMore'   => 'Podrobnosti',
			'close'         => 'Zavrieť',
			'required'      => 'povinné',
			'understood'    => 'Rozumiem',
			'termsTitle'    => 'Chýba súhlas s podmienkami',
			'termsMissing'  => 'Rezerváciu možno odoslať len so súhlasom so všeobecnými obchodnými podmienkami. Zaškrtnite ho, prosím.',
			'book'          => 'Rezervovať',
			'noTimes'       => 'V tento deň nie sú voľné termíny.',
			'waitlist'      => 'Prihlásiť sa ako náhradník na tento deň',
			'waitlistOk'    => 'Ste na zozname náhradníkov. Ak sa termín uvoľní, pošleme vám e-mail.',
			'confirmed'     => 'Rezervácia je potvrdená',
			'pending'       => 'Rezervácia bola prijatá a čaká na potvrdenie',
			'emailSent'     => 'Potvrdenie sme vám poslali na e-mail.',
			'newBooking'    => 'Nová rezervácia',
			'cancel'        => 'Zrušiť rezerváciu',
			'cancelAsk'     => 'Naozaj chcete zrušiť túto rezerváciu?',
			'cancelled'     => 'Rezervácia bola zrušená.',
			'yourBooking'   => 'Vaša rezervácia',
			'months'        => array( 'január', 'február', 'marec', 'apríl', 'máj', 'jún', 'júl', 'august', 'september', 'október', 'november', 'december' ),
			'days'          => array( 'PO', 'UT', 'ST', 'ŠT', 'PI', 'SO', 'NE' ),
			'morning'       => 'Dopoludnia',
			'afternoon'     => 'Popoludní',
			'summary'       => 'Zhrnutie',
			'total'         => 'Spolu',
			'min'           => 'min.',
			'error'         => 'Nastala chyba. Skúste to prosím znova.',
			'yes'           => 'Áno',
			'no'            => 'Nie',
			'choose'        => '— vyberte —',
			'codeLabel'     => 'Zľavový kód alebo poukážka',
			'codeApply'     => 'Uplatniť',
			'codeRemove'    => 'odstrániť',
			'payTitle'      => 'Platba',
			'payOnline'     => 'Zaplatiť kartou online',
			'payQr'         => 'Zaplatiť prevodom / QR kódom',
			'payQrHint'     => 'Naskenujte QR kód v aplikácii banky.',
			'payRequired'   => 'Na dokončenie rezervácie je potrebná platba',
			'payUntil'      => 'Termín držíme do',
			'paidOk'        => 'Platba prebehla úspešne. Ďakujeme!',
			'paidFail'      => 'Platba nebola dokončená.',
			'payOnlineNow'  => 'Zaplatiť online teraz',
			'redirecting'   => 'Presmerovávam na platobnú bránu…',
			'vouchersTitle' => 'Darčekové poukážky',
			'voucherBuy'    => 'Objednať poukážku',
			'recipient'     => 'Pre koho je poukážka (meno na poukážke)',
			'message'       => 'Venovanie',
			'buyer'         => 'Vaše údaje',
			'validity'      => 'Platnosť',
			'daysUnit'      => 'dní',
			'voucherOk'     => 'Ďakujeme za objednávku!',
			'voucherPaid'   => 'Poukážka je aktívna – poslali sme ju na váš e-mail.',
			'voucherWait'   => 'Poukážku vám pošleme e-mailom hneď po prijatí platby.',
			'voucherOpen'   => 'Zobraziť poukážku',
		);
	}
}
