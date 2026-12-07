<?php
/**
 * Adresy webu pre jadro.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

use Rezervacie\Rest;
use Rezervacie\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Adresy podľa WordPressu: home_url, stránka rezervácie z nastavení, rest_url.
 */
final class Urls implements \Prenota\Core\Port\Urls {

	/**
	 * Adresa na webe.
	 *
	 * @param string $path Cesta.
	 */
	public function home( string $path = '/' ): string {
		return home_url( $path );
	}

	/**
	 * Stránka rezervácie s parametrami.
	 *
	 * @param array<string,string> $query Parametre.
	 */
	public function booking( array $query = array() ): string {
		return Settings::booking_url( $query );
	}

	/**
	 * Obrazovka administrácie (admin.php?page=…).
	 *
	 * @param string                   $page  Stránka, napr. rzv-bookings.
	 * @param array<string,string|int> $query Ďalšie parametre.
	 */
	public function admin( string $page, array $query = array() ): string {
		return add_query_arg( array( 'page' => $page ) + $query, admin_url( 'admin.php' ) );
	}

	/**
	 * Verejný súbor pluginu.
	 *
	 * @param string $path Cesta v plugine, napr. assets/vendor/qrcode.js.
	 */
	public function asset( string $path ): string {
		return REZERVACIE_URL . ltrim( $path, '/' );
	}

	/**
	 * Trasa REST relatívne k rzv/v1.
	 *
	 * @param string $path Cesta, napr. pay/5.
	 */
	public function rest( string $path = '' ): string {
		return rest_url( Rest::NS . ( '' === $path ? '' : '/' . ltrim( $path, '/' ) ) );
	}
}
