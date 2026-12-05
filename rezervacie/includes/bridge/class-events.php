<?php
/**
 * Udalosti jadra cez akcie a filtre WordPressu.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

defined( 'ABSPATH' ) || exit;

/**
 * Udalosti s rovnakým menom ako akcie WordPressu (rezervacie_*).
 */
final class Events implements \Prenota\Core\Port\Events {

	/**
	 * Vyšle udalosť (do_action).
	 *
	 * @param string $name    Meno udalosti.
	 * @param mixed  ...$args Argumenty.
	 */
	public function dispatch( string $name, mixed ...$args ): void {
		do_action( $name, ...$args ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Meno určuje jadro.
	}

	/**
	 * Pošle hodnotu cez filtre (apply_filters).
	 *
	 * @param string $name    Meno filtra.
	 * @param mixed  $value   Hodnota.
	 * @param mixed  ...$args Ďalšie argumenty.
	 * @return mixed
	 */
	public function filter( string $name, mixed $value, mixed ...$args ): mixed {
		return apply_filters( $name, $value, ...$args ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Meno určuje jadro.
	}

	/**
	 * Pridá poslucháča (add_filter so všetkými argumentmi).
	 *
	 * @param string   $name     Meno udalosti.
	 * @param callable $listener Poslucháč.
	 * @param int      $priority Priorita.
	 */
	public function listen( string $name, callable $listener, int $priority = 10 ): void {
		add_filter( $name, $listener, $priority, 99 );
	}
}
