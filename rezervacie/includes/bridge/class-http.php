<?php
/**
 * Požiadavky HTTP jadra cez WordPress HTTP API.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

use Prenota\Core\Http\HttpError;
use Prenota\Core\Http\HttpResponse;

defined( 'ABSPATH' ) || exit;

/**
 * Požiadavky cez wp_remote_request (proxy a filtre WordPressu ostávajú funkčné).
 */
final class Http implements \Prenota\Core\Port\HttpClient {

	/**
	 * Pošle požiadavku.
	 *
	 * @param string              $method  Metóda HTTP.
	 * @param string              $url     Adresa.
	 * @param array<string,mixed> $options Argumenty pre wp_remote_request (headers, body, timeout…).
	 * @throws HttpError Ak spojenie zlyhá.
	 */
	public function request( string $method, string $url, array $options = array() ): HttpResponse {
		$res = wp_remote_request( $url, array( 'method' => strtoupper( $method ) ) + $options );
		if ( is_wp_error( $res ) ) {
			// Správu vypíše až volajúci a ten ju escapuje (rovnako ako predtým WP_Error).
			throw new HttpError( $res->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		$headers = array();
		foreach ( wp_remote_retrieve_headers( $res ) as $k => $v ) {
			$headers[ (string) $k ] = is_array( $v ) ? (string) end( $v ) : (string) $v;
		}
		return new HttpResponse( (int) wp_remote_retrieve_response_code( $res ), (string) wp_remote_retrieve_body( $res ), $headers );
	}
}
