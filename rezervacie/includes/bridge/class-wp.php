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
			Kernel::boot(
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
					wp_salt( 'auth' )
				)
			);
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
		static $cache = array();
		if ( ! isset( $cache[ $class_name ] ) ) {
			$cache[ $class_name ] = new $class_name( self::kernel()->db() );
		}
		return $cache[ $class_name ];
	}
}
