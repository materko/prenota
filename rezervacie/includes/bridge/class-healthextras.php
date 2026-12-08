<?php
/**
 * Doplnky kontroly katalógu pre WordPress: plugin Listino (Cennik) a stav stránky s formulárom.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

use Rezervacie\Cennik;

defined( 'ABSPATH' ) || exit;

/**
 * Dodá jadru stav cenníka, jeho riadky, odkazy admin-post s nonce a stav stránky z nastavenia booking_page.
 */
class HealthExtras extends \Prenota\Core\Admin\Health\HealthExtras {

	/**
	 * Stav napojenia na cenník (funkcie pluginu Listino a nastavenie prepojenia).
	 *
	 * @return array{available:bool,enabled:bool,writable:bool,two_way:bool}
	 */
	public function priceList(): array {
		return array(
			'available' => Cennik::available(),
			'enabled'   => Cennik::enabled(),
			'writable'  => Cennik::writable(),
			'two_way'   => Cennik::two_way(),
		);
	}

	/**
	 * Riadky cenníka podľa ID.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function priceListItems(): array {
		return Cennik::items();
	}

	/**
	 * Odkaz admin-post rzv_cennik_add s nonce, ak cenník vie pridať riadok.
	 *
	 * @param int $service_id ID služby.
	 */
	public function priceListAddUrl( int $service_id ): string {
		if ( ! function_exists( 'bs_cennik_add_item' ) ) {
			return '';
		}
		return wp_nonce_url( admin_url( 'admin-post.php?action=rzv_cennik_add&id=' . $service_id ), 'rzv_cennik_add' );
	}

	/**
	 * Zoznam pluginov, kde správca aktualizuje Listino.
	 */
	public function priceListUpdateUrl(): string {
		return admin_url( 'plugins.php' );
	}

	/**
	 * Stav stránky s formulárom: zverejnená a odkaz na úpravu.
	 *
	 * @param int $page_id ID stránky z nastavenia booking_page.
	 * @return array{published:bool,edit:string}
	 */
	public function bookingPage( int $page_id ): ?array {
		return array(
			'published' => $page_id && 'publish' === get_post_status( $page_id ),
			'edit'      => $page_id ? (string) get_edit_post_link( $page_id, 'raw' ) : '',
		);
	}
}
