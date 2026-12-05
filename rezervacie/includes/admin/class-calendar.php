<?php
/**
 * Administračná stránka s kalendárom rezervácií.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Kontajner kalendára, ktorý napĺňa JavaScript aplikácia.
 */
class Calendar {

	/**
	 * Vypíše stránku kalendára (kontajner pre JS aplikáciu).
	 */
	public static function render(): void {
		echo '<div class="wrap rzv-admin">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Calendar', 'rezervacie' ) . '</h1> <a href="#" class="page-title-action" data-rzv-new>' . esc_html__( 'New booking', 'rezervacie' ) . '</a>';
		echo '<hr class="wp-header-end">';
		echo '<div id="rzv-calendar" class="rzv-cal-app"></div>';
		echo '<p class="description">' . esc_html__( 'Click an empty slot to create a booking or blocked time; click a booking to edit it.', 'rezervacie' ) . '</p>';
		echo '</div>';
	}
}
