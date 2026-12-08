<?php
/**
 * Doplnky obrazovky Nastavenia pre WordPress: stránky webu a poznámka o vložení formulára.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

defined( 'ABSPATH' ) || exit;

/**
 * Dodá jadru zoznam stránok z get_pages a poznámku so skratkami pod záložkou general.
 */
class SettingsExtras extends \Prenota\Core\Settings\SettingsExtras {

	/**
	 * Stránky webu pre výber stránky: prvá „žiadna“, potom publikované a súkromné stránky.
	 *
	 * @return array<int|string,string>
	 */
	public function pages(): array {
		$pages = array( '0' => __( '— None —', 'rezervacie' ) );
		foreach ( get_pages( array( 'post_status' => 'publish,private' ) ) as $p ) {
			$pages[ $p->ID ] = $p->post_title;
		}
		return $pages;
	}

	/**
	 * Poznámka pod záložkou general: ako vložiť formulár skratkou.
	 *
	 * @return array<string,array{title:string,html:string}>
	 */
	public function notes(): array {
		return array(
			'general' => array(
				'title' => __( 'Embedding on the site', 'rezervacie' ),
				'html'  => '<p>' . sprintf(
					/* translators: 1: base shortcode, 2: category shortcode, 3: service shortcode, 4: staff member shortcode */
					esc_html__( 'Shortcode: %1$s, category only: %2$s, service only: %3$s, specific staff member: %4$s.', 'rezervacie' ),
					'<code>[rezervacie]</code>',
					'<code>[rezervacie category="ID"]</code>',
					'<code>[rezervacie service="ID"]</code>',
					'<code>[rezervacie worker="ID"]</code>'
				) . '</p>',
			),
		);
	}
}
