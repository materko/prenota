<?php
/**
 * Nastavenia jadra z voľby rzv_settings.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

use Rezervacie\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Nastavenia firmy cez triedu Settings (s predvolenými hodnotami a medzipamäťou).
 */
final class Config implements \Prenota\Core\Port\Config {

	/**
	 * Hodnota jedného nastavenia.
	 *
	 * @param string $key      Kľúč.
	 * @param mixed  $fallback Hodnota, ak kľúč neexistuje.
	 * @return mixed
	 */
	public function get( string $key, mixed $fallback = null ): mixed {
		return Settings::get( $key, $fallback );
	}

	/**
	 * Všetky nastavenia.
	 *
	 * @return array<string,mixed>
	 */
	public function all(): array {
		return Settings::all();
	}

	/**
	 * Uloží všetky nastavenia (Settings::save vynechá predvolené texty).
	 *
	 * @param array<string,mixed> $all Kompletné nastavenia.
	 */
	public function save( array $all ): void {
		Settings::save( $all );
	}
}
