<?php
/**
 * Doplnky obrazoviek služieb, pracovníkov a zákazníkov pre WordPress: používatelia, odkazy admin-post a cenník.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

use Rezervacie\Cennik;

defined( 'ABSPATH' ) || exit;

/**
 * Dodá jadru používateľov WordPressu, odkazy admin-post s nonce a trvanie položiek pluginu Listino.
 */
class RecordExtras extends \Prenota\Core\Admin\Records\RecordExtras {

	/**
	 * Používatelia WordPressu (max. 300) na priradenie k pracovníkovi.
	 *
	 * @return array<int,string> ID používateľa => „meno (e-mail)“.
	 */
	public function users(): array {
		$out = array();
		foreach ( get_users(
			array(
				'fields' => array( 'ID', 'display_name', 'user_email' ),
				'number' => 300,
			)
		) as $u ) {
			$out[ (int) $u->ID ] = $u->display_name . ' (' . $u->user_email . ')';
		}
		return $out;
	}

	/**
	 * Adresa admin-post s nonce, ktorá odpojí službu alebo doplnok od cenníka.
	 *
	 * @param string $table Tabuľka: services alebo addons.
	 * @param int    $id    ID záznamu.
	 */
	public function unlinkUrl( string $table, int $id ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=rzv_unlink&table=' . $table . '&id=' . $id ), 'rzv_unlink' );
	}

	/**
	 * Či má položka cenníka vyplnené trvanie.
	 *
	 * @param int $cennik_id ID položky cenníka.
	 */
	public function priceListDuration( int $cennik_id ): bool {
		$items = Cennik::items();
		return ! empty( $items[ $cennik_id ]['trvanie'] );
	}

	/**
	 * Adresa admin-post s nonce na export zákazníkov do CSV.
	 */
	public function customersExportUrl(): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=rzv_export&what=customers' ), 'rzv_export' );
	}
}
