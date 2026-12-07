<?php
/**
 * REST API pluginu: zoznam trás.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Trasy jadra (Prenota\Core\Api\Routes) a trasy, ktoré zatiaľ obsluhuje WordPress (RestLocal).
 */
class Rest {

	/**
	 * Menný priestor REST trás.
	 */
	const NS = 'rzv/v1';

	/**
	 * Zaregistruje všetky REST trasy pluginu (verejné aj administračné).
	 */
	public static function register(): void {
		add_filter( 'rest_request_before_callbacks', array( RestLocal::class, 'request_locale' ), 10, 3 );
		Bridge\Rest::register( self::NS );

		$pub    = '__return_true';
		$adm    = fn() => current_user_can( 'rzv_manage' );
		$routes = array(
			array( '/qr/(?P<id>\d+)', 'GET', 'qr_page', $pub ),
			array( '/admin/tree', 'GET', 'tree_get', $adm ),
			array( '/admin/tree', 'POST', 'tree_save', $adm ),
			array( '/admin/quickfix', 'POST', 'quickfix', $adm ),
		);
		foreach ( $routes as [$path, $method, $cb, $perm] ) {
			register_rest_route(
				self::NS,
				$path,
				array(
					'methods'             => $method,
					'callback'            => array( RestLocal::class, $cb ),
					'permission_callback' => $perm,
				)
			);
		}
	}
}
