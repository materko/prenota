<?php
/**
 * Doplnky editora katalógu pre WordPress: cenník (plugin Listino) a nálezy kontroly.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

use Rezervacie\Cennik;
use Rezervacie\Health;

defined( 'ABSPATH' ) || exit;

/**
 * Napojí strom katalógu jadra na triedy Cennik a Health.
 */
class CatalogExtras extends \Prenota\Core\Catalog\CatalogExtras {

	/**
	 * Stav napojenia na cenník pre editor.
	 *
	 * @return array{enabled:bool,two_way:bool,url:string,settings:string}
	 */
	public function priceList(): array {
		return array(
			'enabled'  => Cennik::enabled(),
			'two_way'  => Cennik::two_way(),
			'url'      => Cennik::available() ? admin_url( 'admin.php?page=bs-cennik' ) : '',
			'settings' => admin_url( 'admin.php?page=rzv-cennik' ),
		);
	}

	/**
	 * Čerstvé nálezy kontroly pre služby podľa ID.
	 *
	 * @return array<int,array<int,array{level:string,msg:string}>>
	 */
	public function issuesByService(): array {
		Health::issues( true );
		return Health::by_service();
	}

	/**
	 * Počty nálezov kontroly podľa úrovne.
	 *
	 * @return array<string,int>
	 */
	public function counts(): array {
		return Health::counts();
	}

	/**
	 * Riadky cenníka, ktoré sa už nemajú preberať.
	 *
	 * @param int[] $cennik_ids ID riadkov cenníka.
	 */
	public function skip( array $cennik_ids ): void {
		Cennik::set_skip( array_merge( Cennik::config()['skip'], $cennik_ids ) );
	}

	/**
	 * Zapíše zmeny prepojených záznamov späť do cenníka.
	 *
	 * @param list<array{0:string,1:int}> $refs Dvojice tabuľka, ID.
	 * @return int Počet zmenených riadkov cenníka.
	 */
	public function push( array $refs ): int {
		return Cennik::push_many( $refs );
	}
}
