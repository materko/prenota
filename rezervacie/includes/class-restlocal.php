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
 * Strom katalógu a rýchla oprava (napojenie na Listino) a jazyk verejných požiadaviek.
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
}
