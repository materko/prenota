<?php
/**
 * Doplnky zoznamov administrácie pre WordPress: odkaz na export CSV a texty stránkovania.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

defined( 'ABSPATH' ) || exit;

/**
 * Dodá jadru odkaz admin-post rzv_export s nonce a texty paginate_links z prekladu WordPressu.
 */
class ListsExtras extends \Prenota\Core\Admin\Lists\ListsExtras {

	/**
	 * Odkaz admin-post rzv_export s parametrami a nonce (ako starý zoznam rezervácií).
	 *
	 * @param array<string,string|int> $query Parametre exportu (what a filtre).
	 */
	public function exportUrl( array $query ): string {
		$url = add_query_arg( array( 'action' => 'rzv_export' ) + $query, admin_url( 'admin-post.php' ) );
		return esc_url_raw( add_query_arg( '_wpnonce', wp_create_nonce( 'rzv_export' ), $url ) );
	}

	/**
	 * Texty odkazov paginate_links (preklad WordPressu, entity ako znaky).
	 *
	 * @return array{0:string,1:string}
	 */
	public function pager(): array {
		// phpcs:disable WordPress.WP.I18n.MissingArgDomain -- rovnaké texty ako paginate_links() z jadra WordPressu.
		$prev = __( '&laquo; Previous' );
		$next = __( 'Next &raquo;' );
		// phpcs:enable WordPress.WP.I18n.MissingArgDomain
		return array(
			html_entity_decode( $prev, ENT_QUOTES, 'UTF-8' ),
			html_entity_decode( $next, ENT_QUOTES, 'UTF-8' ),
		);
	}
}
