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
	 * Trasa REST relatívne k rzv/v1.
	 *
	 * @param string $path Cesta, napr. pay/5.
	 */
	public function rest( string $path = '' ): string {
		return rest_url( Rest::NS . ( '' === $path ? '' : '/' . ltrim( $path, '/' ) ) );
	}
}
