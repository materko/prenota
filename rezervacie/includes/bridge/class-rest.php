<?php
/**
 * Trasy API jadra v REST API WordPressu.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

use Prenota\Core\Api\Request;
use Prenota\Core\Api\Route;
use Prenota\Core\Api\Router;
use Prenota\Core\DomainError;

defined( 'ABSPATH' ) || exit;

/**
 * Zaregistruje trasy z Prenota\Core\Api\Routes a prevedie požiadavku a odpoveď medzi WordPressom a jadrom.
 */
final class Rest {

	/**
	 * Zaregistruje všetky trasy jadra pod menným priestorom $ns.
	 *
	 * @param string $ns Menný priestor, napr. rzv/v1.
	 */
	public static function register( string $ns ): void {
		foreach ( Wp::kernel()->get( Router::class )->routes() as $route ) {
			register_rest_route(
				$ns,
				$route->path(),
				array(
					'methods'             => $route->method(),
					'callback'            => fn( \WP_REST_Request $r ) => self::call( $route, $r ),
					'permission_callback' => fn() => $route->allows( Wp::kernel()->actor() ),
				)
			);
		}
	}

	/**
	 * Zavolá obsluhu trasy v jadre.
	 *
	 * @param Route            $route Trasa.
	 * @param \WP_REST_Request $r     Požiadavka WordPressu.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function call( Route $route, \WP_REST_Request $r ) {
		try {
			$res = Wp::kernel()->get( Router::class )->handle( $route, self::request( $r ) );
		} catch ( DomainError $e ) {
			return Errors::wp( $e );
		}
		if ( $res->isPage() ) {
			Page::send( $res );
		}
		if ( '' !== $res->redirectUrl() ) {
			// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- cieľom je aj externá Stripe Checkout URL, preto wp_safe_redirect nie je použiteľný.
			wp_redirect( $res->redirectUrl(), $res->status() );
			exit;
		}
		$out = new \WP_REST_Response( $res->data(), $res->status() );
		foreach ( $res->headers() as $name => $value ) {
			$out->header( $name, $value );
		}
		return $out;
	}

	/**
	 * Požiadavka jadra z požiadavky WordPressu.
	 *
	 * @param \WP_REST_Request $r Požiadavka WordPressu.
	 */
	public static function request( \WP_REST_Request $r ): Request {
		$headers = array();
		foreach ( array_keys( $r->get_headers() ) as $name ) {
			$headers[ (string) $name ] = (string) $r->get_header( (string) $name );
		}
		$json  = $r->get_json_params();
		$route = (string) preg_replace( '#^/' . preg_quote( \Rezervacie\Rest::NS, '#' ) . '#', '', $r->get_route() );
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return new Request( $r->get_method(), $route, $r->get_params(), is_array( $json ) ? $json : null, $headers, (string) $r->get_body(), $ip );
	}
}
