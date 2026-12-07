<?php
/**
 * Hodnotenia po návšteve.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

use Prenota\Core\Api\Request;

defined( 'ABSPATH' ) || exit;

/**
 * Hodnotenia po návšteve – e-mail so žiadosťou, formulár (?rzv_rate=token), zverejnenie, shortcode.
 * Logika (url, cron, send_request, for_booking, save, summary, statuses) je v Prenota\Core\Domain\Ratings.
 */
class Ratings {

	/**
	 * Popisy hodnôt (STATUSES) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function statuses(): array {
		return self::core()->statuses();
	}

	/**
	 * Zaregistruje hooky verejnej stránky hodnotenia a shortcodu.
	 */
	public static function init(): void {
		add_action( 'template_redirect', array( self::class, 'page' ) );
		add_shortcode( 'rezervacie_hodnotenia', array( self::class, 'shortcode' ) );
	}

	/**
	 * Vráti verejnú URL formulára hodnotenia rezervácie.
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 * @return string URL s tokenom rezervácie.
	 */
	public static function url( array $b ): string {
		return self::core()->url( $b );
	}

	/**
	 * Cron: dokončenie prebehnutých rezervácií a rozoslanie žiadostí o hodnotenie.
	 */
	public static function cron(): void {
		self::core()->cron();
	}

	/**
	 * Odošle zákazníkovi e-mail so žiadosťou o hodnotenie (interný formulár alebo externý odkaz).
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 */
	public static function send_request( array $b ): void {
		self::core()->sendRequest( $b );
	}

	/**
	 * Nájde hodnotenie rezervácie.
	 *
	 * @param int $booking_id ID rezervácie.
	 * @return array<string,mixed>|null Riadok hodnotenia alebo null.
	 */
	public static function for_booking( int $booking_id ): ?array {
		return self::core()->forBooking( $booking_id );
	}

	/**
	 * Uloží hodnotenie návštevy a upozorní administrátora.
	 *
	 * @param array<string,mixed> $b       Riadok rezervácie.
	 * @param int                 $stars   Počet hviezdičiek (1–5).
	 * @param string              $comment Komentár zákazníka.
	 * @return array<string,mixed>|\WP_Error|null Uložené hodnotenie alebo chyba.
	 */
	public static function save( array $b, int $stars, string $comment ) {
		return Bridge\Errors::call( fn() => self::core()->save( $b, $stars, $comment ) );
	}

	/**
	 * Priemer a počet zverejnených hodnotení.
	 *
	 * @param array<string,mixed> $where Voliteľný filter: worker_id, service_id.
	 * @return array<string,mixed> Pole s kľúčmi count (int) a avg (float).
	 */
	public static function summary( array $where = array() ): array {
		return self::core()->summary( $where );
	}

	/**
	 * Verejná stránka hodnotenia (?rzv_rate=token): zobrazí formulár a uloží hodnotenie.
	 */
	public static function page(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verejný odkaz z e-mailu, prístup chráni náhodný token v URL.
		$token  = isset( $_GET['rzv_rate'] ) ? sanitize_text_field( wp_unslash( $_GET['rzv_rate'] ) ) : '';
		$params = array( 'rzv_rate' => $token );
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'POST' === $method ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- formulár hosťa (bez prihlásenia), pravosť zaručuje neuhádnuteľný token rezervácie v URL.
			$params['stars'] = intval( wp_unslash( $_POST['stars'] ?? 0 ) );
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- formulár hosťa (bez prihlásenia), pravosť zaručuje neuhádnuteľný token rezervácie v URL.
			$params['comment'] = sanitize_textarea_field( wp_unslash( $_POST['comment'] ?? '' ) );
		}
		$res = self::page_core()->render( new Request( $method, '', $params ) );
		if ( null === $res ) {
			return;
		}
		Bridge\Page::send( $res );
	}

	/**
	 * Shortcode [rezervacie_hodnotenia limit="10" min="4" worker="ID" service="ID"] – zoznam zverejnených hodnotení.
	 *
	 * @param array<string,mixed> $atts Atribúty shortcodu.
	 * @return string HTML zoznamu hodnotení.
	 */
	public static function shortcode( $atts ): string {
		$a = shortcode_atts(
			array(
				'limit'   => 10,
				'min'     => 1,
				'worker'  => 0,
				'service' => 0,
			),
			$atts,
			'rezervacie_hodnotenia'
		);
		wp_enqueue_style( 'rzv-widget', REZERVACIE_URL . 'assets/widget.css', array(), REZERVACIE_VERSION );
		return self::page_core()->list( (int) $a['limit'], (int) $a['min'], (int) $a['worker'], (int) $a['service'] );
	}

	/**
	 * Vráti HTML hviezdičiek (plné a vyblednuté).
	 *
	 * @param int $n Počet plných hviezdičiek (0–5).
	 * @return string HTML hviezdičiek.
	 */
	public static function stars_html( int $n ): string {
		return self::page_core()->stars( $n );
	}

	/**
	 * Doména hodnotení v jadre.
	 */
	private static function core(): \Prenota\Core\Domain\Ratings {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Domain\Ratings::class );
	}

	/**
	 * Stránka hodnotenia, zoznam a hviezdičky v jadre.
	 */
	private static function page_core(): \Prenota\Core\Page\RatingPage {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Page\RatingPage::class );
	}
}
