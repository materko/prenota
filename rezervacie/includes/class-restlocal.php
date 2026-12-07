<?php
/**
 * REST trasy, ktoré zatiaľ obsluhuje WordPress.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

use Prenota\Core\Storage\Repository\RestRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Strom katalógu a rýchla oprava (napojenie na Listino), stránka QR platby (F6) a jazyk verejných požiadaviek.
 */
class RestLocal {

	/**
	 * Verejné požiadavky formulára: texty odpovede v jazyku stránky (parameter lang).
	 *
	 * @param mixed            $response Odpoveď (nemení sa).
	 * @param array<mixed>     $handler  Obsluha cesty.
	 * @param \WP_REST_Request $request  Požiadavka.
	 * @return mixed
	 */
	public static function request_locale( $response, $handler, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- podpis filtra.
		$route = (string) $request->get_route();
		if ( 0 === strpos( $route, '/' . Rest::NS . '/' ) && 0 !== strpos( $route, '/' . Rest::NS . '/admin/' ) && $request['lang'] ) {
			I18n::apply( I18n::sanitize( $request['lang'] ) );
		}
		return $response;
	}

	/**
	 * Administrácia: strom kategórií a služieb pre editor „Služby a kategórie“.
	 *
	 * @return array<string,mixed> Strom s revíziou.
	 */
	public static function tree_get() {
		return Tree::get();
	}

	/**
	 * Administrácia: uloženie celého stromu kategórií a služieb.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error Nový strom alebo chyba.
	 */
	public static function tree_save( \WP_REST_Request $r ) {
		$res = Tree::save( $r->get_json_params() ?: array() );
		if ( is_wp_error( $res ) ) {
			$res->add_data( array( 'status' => 'rzv_conflict' === $res->get_error_code() ? 409 : 400 ) );
		}
		return $res;
	}

	/**
	 * Administrácia: rýchle doplnenie chýbajúceho údaja (trvanie, cena) z obrazovky Kontrola.
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return array<string,mixed>|\WP_Error Potvrdenie alebo chyba.
	 */
	public static function quickfix( \WP_REST_Request $r ) {
		$d     = $r->get_json_params() ?: array();
		$table = 'addon' === ( $d['type'] ?? '' ) ? 'addons' : 'services';
		$row   = Db::row( $table, (int) ( $d['id'] ?? 0 ) );
		$field = (string) ( $d['field'] ?? '' );
		if ( ! $row || ! in_array( $field, array( 'duration', 'price' ), true ) ) {
			return new \WP_Error( 'rzv_input', __( 'Invalid request.', 'rezervacie' ), array( 'status' => 400 ) );
		}
		$val = 'duration' === $field ? max( 0, (int) ( $d['value'] ?? 0 ) ) : round( max( 0, (float) str_replace( ',', '.', (string) ( $d['value'] ?? 0 ) ) ), 2 );
		Bridge\Wp::repo( RestRepository::class )->updateField( $table, (int) $row['id'], $field, $val );
		Cennik::push( $table, (int) $row['id'] );
		return array(
			'ok'     => true,
			'issues' => Health::counts(),
		);
	}

	/**
	 * Jednoduchá stránka s QR kódom (odkaz z e-mailu).
	 *
	 * @param \WP_REST_Request $r Požiadavka REST.
	 * @return \WP_Error|void Chyba; pri úspechu vypíše stránku a ukončí skript.
	 */
	public static function qr_page( \WP_REST_Request $r ) {
		$id = (int) $r['id'];
		$p  = Payments::get( $id );
		if ( ! $p || ! hash_equals( Payments::sign( $id ), (string) $r['k'] ) || ! Settings::get( 'qr_enabled' ) ) {
			return new \WP_Error( 'rzv_404', __( 'Payment does not exist.', 'rezervacie' ), array( 'status' => 404 ) );
		}
		/* translators: %d: booking ID. Bank payment note - keep short and ASCII-safe. */
		$note = $p['booking_id'] ? sprintf( _x( 'Booking %d', 'payment note', 'rezervacie' ), $p['booking_id'] ) : sprintf( /* translators: %d: voucher ID. Bank payment note - keep short and ASCII-safe. */ _x( 'Voucher %d', 'payment note', 'rezervacie' ), $p['voucher_id'] );
		$ins  = Payments::instructions( $p, $note, null );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		echo '<!doctype html><html lang="' . esc_attr( str_replace( '_', '-', I18n::current() ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html__( 'QR payment', 'rezervacie' ) . '</title>'
			. '<style>body{font-family:system-ui,sans-serif;max-width:420px;margin:30px auto;padding:0 16px;color:#222;text-align:center}#qr svg{width:260px;height:260px}'
			. 'dl{text-align:left;display:grid;grid-template-columns:auto 1fr;gap:4px 12px}dt{color:#777}dd{margin:0;font-weight:600}</style></head><body>';
		echo '<h1>' . esc_html( Settings::get( 'business_name' ) ) . '</h1>';
		if ( 'paid' === $p['status'] ) {
			echo '<p>&#10003; ' . esc_html__( 'This payment is already settled. Thank you.', 'rezervacie' ) . '</p>';
		} elseif ( 'pending' !== $p['status'] ) {
			echo '<p>' . esc_html__( 'This payment is no longer valid.', 'rezervacie' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Scan the QR code in your banking app.', 'rezervacie' ) . '</p><div id="qr" data-qr="' . esc_attr( $ins['qr'] ?? '' ) . '"></div>';
			echo '<dl><dt>' . esc_html__( 'Amount', 'rezervacie' ) . '</dt><dd>' . esc_html( Settings::money( $p['amount'] ) ) . '</dd><dt>IBAN</dt><dd>' . esc_html( $ins['iban'] ?? '' )
				. '</dd><dt>' . esc_html__( 'Reference', 'rezervacie' ) . '</dt><dd>' . esc_html( $p['reference'] ) . '</dd><dt>' . esc_html__( 'Beneficiary', 'rezervacie' ) . '</dt><dd>' . esc_html( $ins['beneficiary'] ?? '' ) . '</dd></dl>';
			// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- samostatná stránka mimo šablóny témy, wp_enqueue_script tu nie je k dispozícii.
			echo '<script src="' . esc_url( REZERVACIE_URL . 'assets/vendor/qrcode.js?ver=' . REZERVACIE_VERSION ) . '"></script>';
			echo '<script>var e=document.getElementById("qr"),q=qrcode(0,"M");q.addData(e.getAttribute("data-qr"));q.make();e.innerHTML=q.createSvgTag({cellSize:4,margin:2,scalable:true});</script>';
		}
		echo '</body></html>';
		exit;
	}
}
