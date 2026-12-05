<?php
/**
 * Vloženie rezervačného formulára na iný web.
 *
 * - Spôsob A (skript): na cudzom webe je <div data-prenota> a assets/embed.js.
 * - Skript stiahne konfiguráciu z REST /embed/config a načíta widget.js priamo z tohto webu.
 * - Formulár volá REST rozhranie cez CORS. Hlavičky CORS posiela jadro WordPressu.
 * - Spôsob B (iframe): <iframe src="https://tento-web/?prenota_frame=1"> zobrazí len formulár.
 * - Stránka v iframe posiela výšku rodičovi cez postMessage a embed.js podľa nej zmení výšku iframe.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * REST konfigurácia pre embed.js a samostatná stránka formulára pre iframe.
 */
class Embed {

	/**
	 * Pripojí hooky.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_action( 'template_redirect', array( self::class, 'frame' ), 1 );
	}

	/**
	 * Zaregistruje verejnú cestu GET /embed/config.
	 */
	public static function routes(): void {
		register_rest_route(
			Rest::NS,
			'/embed/config',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'config' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Parametre vloženia z adresy.
	 *
	 * @param array<string,mixed> $q Parametre adresy.
	 * @return array{0:array<string,mixed>,1:string} Atribúty (ID a vzhľad) a režim.
	 */
	private static function params( array $q ): array {
		$atts = array();
		foreach ( array( 'category', 'service', 'worker' ) as $k ) {
			$atts[ $k ] = isset( $q[ $k ] ) ? absint( $q[ $k ] ) : '';
		}
		// Vzhľad ako pri shortcode; data-color z embed.js je to isté ako accent.
		$atts['accent'] = isset( $q['accent'] ) ? (string) sanitize_hex_color( wp_unslash( (string) $q['accent'] ) ) : '';
		foreach ( array( 'preset', 'buttons' ) as $k ) {
			$atts[ $k ] = isset( $q[ $k ] ) ? sanitize_key( wp_unslash( (string) $q[ $k ] ) ) : '';
		}
		$atts['radius'] = isset( $q['radius'] ) && '' !== $q['radius'] ? (string) absint( $q['radius'] ) : '';
		$mode           = ( isset( $q['mode'] ) && 'vouchers' === $q['mode'] ) ? 'vouchers' : 'booking';
		return array( $atts, $mode );
	}

	/**
	 * Adresy štýlu a skriptov widgetu.
	 *
	 * @return array<string,string>
	 */
	private static function assets(): array {
		return array(
			'css'    => REZERVACIE_URL . 'assets/widget.css?ver=' . REZERVACIE_VERSION,
			'qrcode' => REZERVACIE_URL . 'assets/vendor/qrcode.js?ver=1.4.4',
			'widget' => REZERVACIE_URL . 'assets/widget.js?ver=' . REZERVACIE_VERSION,
		);
	}

	/**
	 * Vlastné CSS z nastavení (rovnaké ako wp_add_inline_style pri shortcode).
	 */
	private static function custom_css(): string {
		return trim( wp_strip_all_tags( (string) Settings::get( 'look_css' ) ) );
	}

	/**
	 * GET /embed/config – konfigurácia formulára pre embed.js.
	 *
	 * @param \WP_REST_Request $r Požiadavka.
	 * @return \WP_REST_Response
	 */
	public static function config( \WP_REST_Request $r ) {
		$q                 = $r->get_query_params();
		[ $atts, $mode ]   = self::params( $q );
		[ $class, $style ] = Frontend::look( $atts );
		$cfg               = Frontend::config( $atts, $mode, $q );
		$cfg['nonce']      = ''; // Cudzí web: vždy ako neprihlásený návštevník.
		$res               = rest_ensure_response(
			array(
				'version' => REZERVACIE_VERSION,
				'class'   => $class . ( 'vouchers' === $mode ? ' rzv-shop' : '' ),
				'style'   => $style,
				'css'     => self::custom_css(),
				'config'  => $cfg,
				'assets'  => self::assets(),
			)
		);
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	/**
	 * Stránka ?prenota_frame=1 – samostatná stránka s formulárom pre iframe.
	 */
	public static function frame(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verejná stránka formulára, iba čítanie parametrov.
		if ( empty( $_GET['prenota_frame'] ) ) {
			return;
		}
		[ $atts, $mode ] = self::params( $_GET );
		// phpcs:enable
		[ $class, $style ] = Frontend::look( $atts );
		$cfg               = Frontend::config( $atts, $mode );
		$a                 = self::assets();
		$css               = self::custom_css();
		if ( 'vouchers' === $mode ) {
			$class .= ' rzv-shop';
		}

		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header_remove( 'X-Frame-Options' );
		header( 'Content-Security-Policy: frame-ancestors *' );
		header( 'X-Robots-Tag: noindex' );
		// phpcs:disable WordPress.WP.EnqueuedResources -- samostatná stránka bez témy a bez wp_head().
		?><!doctype html>
<html lang="<?php echo esc_attr( str_replace( '_', '-', get_locale() ) ); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?php echo esc_html( Settings::get( 'business_name' ) ? Settings::get( 'business_name' ) : get_bloginfo( 'name' ) ); ?></title>
<link rel="stylesheet" href="<?php echo esc_url( $a['css'] ); ?>">
<style>html,body{margin:0;padding:0;background:transparent;font-family:system-ui,-apple-system,"Segoe UI",sans-serif}body{padding:8px}</style>
		<?php if ( '' !== $css ) : ?>
<style><?php echo $css; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSS správcu bez značiek (wp_strip_all_tags). ?></style>
		<?php endif; ?>
</head>
<body>
<div class="<?php echo esc_attr( $class ); ?>" style="<?php echo esc_attr( $style ); ?>" data-config="<?php echo esc_attr( wp_json_encode( $cfg ) ); ?>"><div class="rzv-loading">Načítavam…</div></div>
<script>
(function () {
  // Stripe sa nedá otvoriť v iframe. Automatické presmerovanie na platbu preto vypne
  // a formulár ukáže tlačidlo „Zaplatiť kartou online“, ktoré otvorí bránu v celom okne.
  var f = window.fetch.bind(window);
  window.fetch = function (url, opts) {
    return f(url, opts).then(function (res) {
      if (!/\/(bookings|vouchers\/order)$/.test(String(url).split('?')[0])) return res;
      return res.clone().json().then(function (j) {
        if (j && j.payment && j.payment.redirect) delete j.payment.redirect;
        if (j && j.redirect) delete j.redirect;
        return new Response(JSON.stringify(j), { status: res.status, headers: { 'Content-Type': 'application/json' } });
      }, function () { return res; });
    });
  };
})();
</script>
<script src="<?php echo esc_url( $a['qrcode'] ); ?>"></script>
<script src="<?php echo esc_url( $a['widget'] ); ?>"></script>
<script>
(function () {
  // Výška pre rodičovskú stránku (embed.js podľa nej zmení výšku iframe).
  var last = 0;
  function send() {
    var h = Math.ceil(document.body.getBoundingClientRect().height); // obsah, nie výška okna
    if (h !== last && window.parent !== window) { last = h; window.parent.postMessage({ type: 'prenota:height', height: h }, '*'); }
  }
  if (window.ResizeObserver) new ResizeObserver(send).observe(document.body);
  window.addEventListener('load', send);
  setInterval(send, 1000);
  // Po rezervácii posunie rodič stránku na začiatok formulára.
  document.addEventListener('rzv:booked', function () { window.parent.postMessage({ type: 'prenota:scroll' }, '*'); });
  // Platobná brána sa nesmie otvoriť v iframe – odkazy na platbu otvorí v celom okne.
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[href]');
    if (a && a.target !== '_blank' && /\/pay\/|stripe|checkout/.test(a.href)) a.target = '_top';
  });
})();
</script>
</body>
</html>
		<?php
		// phpcs:enable
		exit;
	}
}
