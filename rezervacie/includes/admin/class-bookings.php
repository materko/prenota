<?php
/**
 * Administračný zoznam rezervácií a čakacia listina – kontajnery obrazoviek admin-ui.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Stránky Rezervácie a Čakacia listina; obsah vykreslí admin-ui/lists.js z REST jadra.
 */
class Bookings {

	/**
	 * Vypíše kontajner zoznamu rezervácií (GET /admin/bookings).
	 */
	public static function render(): void {
		echo '<div class="wrap rzv-admin" id="rzv-bookings"></div>';
	}

	/**
	 * Vypíše kontajner čakacej listiny (GET /admin/waitlist).
	 */
	public static function render_waitlist(): void {
		echo '<div class="wrap rzv-admin" id="rzv-waitlist"></div>';
	}
}
