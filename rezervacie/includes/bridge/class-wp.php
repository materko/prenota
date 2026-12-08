<?php
/**
 * Zostavenie jadra Prenota pre WordPress.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

use Prenota\Core\Kernel;

defined( 'ABSPATH' ) || exit;

/**
 * Zostaví jadro s implementáciami portov pre WordPress pri prvom použití.
 */
final class Wp {

	/**
	 * Jadro pluginu.
	 */
	public static function kernel(): Kernel {
		if ( ! Kernel::booted() ) {
			$kernel = Kernel::boot(
				new Kernel(
					new Clock(),
					new Config(),
					new Translator(),
					new Mail(),
					new Http(),
					new Events(),
					new Urls(),
					new Actors(),
					new Cache(),
					new Db(),
					new Lock(),
					new Formatter(),
					new Options(),
					new Scheduler(),
					wp_salt( 'auth' )
				)
			);
			$kernel->bind( \Prenota\Core\Catalog\CatalogExtras::class, new CatalogExtras() );
			$kernel->bind( \Prenota\Core\Settings\SettingsExtras::class, new SettingsExtras() );
			$kernel->bind( \Prenota\Core\Settings\Sanitizer::class, new Sanitizer() );
			$kernel->bind( \Prenota\Core\Admin\Commerce\CommerceExtras::class, new CommerceExtras() );
			$kernel->bind( \Prenota\Core\Admin\Records\RecordExtras::class, new RecordExtras() );
			$kernel->bind( \Prenota\Core\Admin\Health\HealthExtras::class, new HealthExtras() );
			$kernel->bind( \Prenota\Core\Admin\Lists\ListsExtras::class, new ListsExtras() );
			$kernel->bind( \Prenota\Core\Admin\Sync\SyncExtras::class, new SyncExtras() );
		}
		return Kernel::instance();
	}

	/**
	 * Repozitár jadra nad databázou WordPressu (jeden objekt na triedu).
	 *
	 * @template T of \Prenota\Core\Storage\Repository\Repository
	 * @param string $class_name Trieda repozitára.
	 * @phpstan-param class-string<T> $class_name
	 * @return T
	 */
	public static function repo( string $class_name ) {
		return self::kernel()->repo( $class_name );
	}
}
