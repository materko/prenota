<?php
/**
 * Administrácia: prenájmy a hodnotenia.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Admin;

use Rezervacie\Db;
use Rezervacie\Mailer;
use Rezervacie\Ratings;
use Rezervacie\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Admin F3: prenájmy a hodnotenia.
 */
class Extras {

	/**
	 * Vráti zoznam záznamov tabuľky ako voľby pre select (ID => hodnota stĺpca).
	 *
	 * @param string $table Názov tabuľky bez prefixu.
	 * @param string $label Stĺpec použitý ako text voľby.
	 * @param string $where Podmienka WHERE (pevný reťazec z kódu).
	 * @return array<int|string,mixed> Voľby zoradené podľa stĺpca vzostupne.
	 */
	private static function opts( string $table, string $label = 'name', string $where = '1=1' ): array {
		$out = array();
		foreach ( Db::all( $table, $where, $label . ' ASC' ) as $r ) {
			$out[ $r['id'] ] = $r[ $label ];
		}
		return $out;
	}

	/**
	 * Definícia CRUD obrazovky prenájmov (služby druhu rental).
	 *
	 * @param callable $yes   Generátor bunky áno/nie pre stĺpec.
	 * @param callable $money Generátor bunky so sumou pre stĺpec.
	 * @return array<string,array<string,mixed>> Definície podľa slugu stránky.
	 */
	public static function cruds( callable $yes, callable $money ): array {
		return array(
			'rzv-rentals' => array(
				'table'       => 'services',
				'title'       => 'Prenájmy',
				'singular'    => 'prenájom',
				'order'       => 'priority DESC, name ASC',
				'search'      => array( 'name' ),
				'where'       => "kind = 'rental'",
				'intro'       => 'Prenájom miestnosti alebo predmetu bez pracovníka. Koľko prenájmov môže prebiehať naraz, určuje počet kusov predmetu (Miestnosti, prístroje a predmety). Dostupný je v pracovnom čase prevádzky.',
				'columns'     => array(
					'name'         => 'Názov',
					'duration'     => array( 'Trvanie', fn( $r ) => ( (int) $r['buffer_before'] ? (int) $r['buffer_before'] . ' + ' : '' ) . (int) $r['duration'] . ( (int) $r['buffer_after'] ? ' + ' . (int) $r['buffer_after'] : '' ) . ' min' ),
					'price'        => array( 'Cena', $money( 'price' ) ),
					'items'        => array( 'Predmety', fn( $r ) => esc_html( implode( ', ', array_intersect_key( self::opts( 'resources' ), array_flip( Db::pivot( 'service_resource', 'service_id', (int) $r['id'], 'resource_id' ) ) ) ) ) ?: '<span style="color:#b32d2e">žiadny – nedá sa rezervovať</span>' ),
					'auto_confirm' => array( 'Autom. potvrdenie', $yes( 'auto_confirm' ) ),
					'active'       => array( 'Aktívny', $yes( 'active' ) ),
				),
				'fields'      => array(
					array(
						'key'      => 'name',
						'label'    => 'Názov',
						'required' => true,
					),
					array(
						'key'      => 'category_id',
						'label'    => 'Kategória',
						'type'     => 'select',
						'nullable' => true,
						'options'  => fn() => self::opts( 'categories' ),
					),
					array(
						'key'   => 'description',
						'label' => 'Popis',
						'type'  => 'textarea',
						'rows'  => 3,
					),
					array(
						'key'     => 'duration',
						'label'   => 'Trvanie',
						'type'    => 'number',
						'default' => 60,
						'min'     => 5,
						'step'    => 5,
						'suffix'  => 'min',
					),
					array(
						'key'     => 'buffer_before',
						'label'   => 'Príprava pred',
						'type'    => 'number',
						'default' => 0,
						'min'     => 0,
						'step'    => 5,
						'suffix'  => 'min',
					),
					array(
						'key'     => 'buffer_after',
						'label'   => 'Upratanie po',
						'type'    => 'number',
						'default' => 0,
						'min'     => 0,
						'step'    => 5,
						'suffix'  => 'min',
					),
					array(
						'key'     => 'price',
						'label'   => 'Cena',
						'type'    => 'money',
						'default' => 0,
					),
					array(
						'key'     => 'deposit',
						'label'   => 'Platba vopred',
						'type'    => 'money',
						'default' => 0,
					),
					array(
						'key'     => 'resources',
						'label'   => 'Predmety prenájmu',
						'type'    => 'multi',
						'options' => fn() => self::opts( 'resources' ),
						'pivot'   => array( 'service_resource', 'service_id', 'resource_id' ),
						'help'    => 'Povinné. Napr. „Salónik“ s počtom kusov 1 = jeden prenájom naraz.',
					),
					array(
						'key'     => 'addons',
						'label'   => 'Doplnkové služby',
						'type'    => 'multi',
						'options' => fn() => self::opts( 'addons' ),
						'pivot'   => array( 'service_addon', 'service_id', 'addon_id' ),
						'help'    => 'Doplnky s rozsahom „pri všetkých prenájmoch“ sa ponúknu aj bez zaškrtnutia.',
					),
					array(
						'key'     => 'fields',
						'label'   => 'Otázky vo formulári',
						'type'    => 'multi',
						'options' => fn() => self::opts( 'fields', 'label', "applies = 'selected'" ),
						'pivot'   => array( 'service_field', 'service_id', 'field_id' ),
						'help'    => 'Otázky s rozsahom „pri všetkých prenájmoch“ sa zobrazia vždy.',
					),
					array(
						'key'     => 'auto_confirm',
						'label'   => 'Automatické potvrdenie',
						'type'    => 'checkbox',
						'default' => 1,
					),
					array(
						'key'   => 'color',
						'label' => 'Farba v kalendári',
						'type'  => 'color',
					),
					array(
						'key'     => 'priority',
						'label'   => 'Priorita',
						'type'    => 'number',
						'default' => 0,
					),
					array(
						'key'     => 'visible',
						'label'   => 'Zobraziť v online formulári',
						'type'    => 'checkbox',
						'default' => 1,
					),
					array(
						'key'     => 'active',
						'label'   => 'Aktívny',
						'type'    => 'checkbox',
						'default' => 1,
					),
				),
				'before_save' => function ( $data, $id, $in ) {
					if ( empty( array_filter( (array) ( $in['resources'] ?? array() ) ) ) ) {
						return new \WP_Error( 'rzv', 'Vyberte aspoň jeden predmet prenájmu (najprv ho pridajte v Miestnosti, prístroje a predmety).' );
					}
					$data['kind']     = 'rental';
					$data['capacity'] = 1;
					return Catalog::guard_linked( 'services', $data, (int) $id );
				},
				'after_save'  => fn( $id ) => Catalog::saved( 'services', (int) $id ),
			),
		);
	}

	/* ---------- hodnotenia ---------- */

	/**
	 * Spracuje akcie nad hodnoteniami: zverejniť, skryť, zmazať a uloženie odpovede.
	 *
	 * @return void
	 */
	public static function handle_ratings(): void {
		global $wpdb;
		if ( ! current_user_can( 'rzv_manage' ) ) {
			return;
		}
		$t = Db::t( 'ratings' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce sa overuje check_admin_referer() v tej istej podmienke.
		if ( isset( $_GET['rate_do'], $_GET['id'] ) && check_admin_referer( 'rzv_rating_' . absint( wp_unslash( $_GET['id'] ) ) ) ) {
			$id = absint( wp_unslash( $_GET['id'] ) );
			$op = sanitize_key( wp_unslash( $_GET['rate_do'] ) );
			if ( 'delete' === $op ) {
				$wpdb->delete( $t, array( 'id' => $id ) );
			} elseif ( isset( Ratings::STATUSES[ $op ] ) ) {
				$wpdb->update( $t, array( 'status' => $op ), array( 'id' => $id ) );
			}
			wp_safe_redirect( remove_query_arg( array( 'rate_do', 'id', '_wpnonce' ) ) );
			exit;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce sa overuje check_admin_referer() hneď v nasledujúcom riadku bloku.
		if ( 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) && isset( $_POST['reply_id'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- ID slúži na zostavenie nonce, ten sa overuje hneď nižšie.
			$id = absint( wp_unslash( $_POST['reply_id'] ) );
			check_admin_referer( 'rzv_reply_' . $id );
			$wpdb->update( $t, array( 'reply' => sanitize_textarea_field( wp_unslash( $_POST['reply'] ?? '' ) ) ), array( 'id' => $id ) );
			wp_safe_redirect( add_query_arg( 'msg', 'saved' ) );
			exit;
		}
	}

	/**
	 * Vykreslí zoznam hodnotení s filtrom podľa stavu a pracovníka, priemery a akcie.
	 *
	 * @return void
	 */
	public static function render_ratings(): void {
		global $wpdb;
		// Filtre sú čisto čítajúce parametre URL.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- čisto čítajúce filtre zoznamu, nemenia dáta.
		$status = sanitize_key( wp_unslash( $_GET['status'] ?? '' ) );
		$worker = absint( wp_unslash( $_GET['worker_id'] ?? 0 ) );
		$msg    = sanitize_key( wp_unslash( $_GET['msg'] ?? '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		// Neplatný stav sa ignoruje (bez filtra), nulový pracovník = všetci.
		$status_filter = isset( Ratings::STATUSES[ $status ] ) ? $status : '';
		$rows          = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT r.*, c.first_name, c.last_name, c.email, s.name AS service_name, w.name AS worker_name, b.start_at FROM %i r
				LEFT JOIN %i c ON c.id = r.customer_id
				LEFT JOIN %i s ON s.id = r.service_id
				LEFT JOIN %i w ON w.id = r.worker_id
				LEFT JOIN %i b ON b.id = r.booking_id
				WHERE ( %s = \'\' OR r.status = %s ) AND ( %d = 0 OR r.worker_id = %d ) ORDER BY r.id DESC LIMIT 200',
				Db::t( 'ratings' ),
				Db::t( 'customers' ),
				Db::t( 'services' ),
				Db::t( 'workers' ),
				Db::t( 'bookings' ),
				$status_filter,
				$status_filter,
				$worker,
				$worker
			),
			ARRAY_A
		) ?: array();
		$all           = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) n, AVG(stars) a FROM %i', Db::t( 'ratings' ) ), ARRAY_A );
		$per_worker    = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT w.name, COUNT(*) n, AVG(r.stars) a FROM %i r JOIN %i w ON w.id = r.worker_id GROUP BY r.worker_id ORDER BY a DESC',
				Db::t( 'ratings' ),
				Db::t( 'workers' )
			),
			ARRAY_A
		) ?: array();

		echo '<div class="wrap rzv-admin"><h1>Hodnotenia</h1>';
		if ( ! Settings::get( 'ratings_enabled' ) ) {
			echo '<div class="notice notice-warning"><p>Zber hodnotení je vypnutý. Zapnete ho v <a href="' . esc_url( admin_url( 'admin.php?page=rzv-settings&tab=ratings' ) ) . '">Nastaveniach</a>.</p></div>';
		}
		if ( 'saved' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p>Odpoveď uložená.</p></div>';
		}
		echo '<div class="rzv-kpis">';
		echo '<div class="rzv-kpi"><span>Priemer</span><strong>' . ( $all['n'] ? esc_html( number_format_i18n( (float) $all['a'], 1 ) ) . ' ★' : '—' ) . '</strong><small>' . (int) $all['n'] . ' hodnotení</small></div>';
		foreach ( $per_worker as $p ) {
			echo '<div class="rzv-kpi"><span>' . esc_html( $p['name'] ) . '</span><strong>' . esc_html( number_format_i18n( (float) $p['a'], 1 ) ) . ' ★</strong><small>' . (int) $p['n'] . ' hodnotení</small></div>';
		}
		echo '</div><p class="description">Na web ich vložíte shortcode <code>[rezervacie_hodnotenia]</code> (voliteľne <code>limit="10" min="4" worker="ID"</code>).</p>';

		echo '<ul class="subsubsub">';
		$links       = array( '' => 'Všetky' ) + Ratings::STATUSES;
		$i           = 0;
		$links_count = count( $links );
		foreach ( $links as $k => $l ) {
			echo '<li><a href="' . esc_url( admin_url( 'admin.php?page=rzv-ratings' . ( $k ? '&status=' . $k : '' ) ) ) . '"' . ( $status === $k ? ' class="current"' : '' ) . '>' . esc_html( $l ) . '</a>' . ( ++$i < $links_count ? ' | ' : '' ) . '</li>';
		}
		echo '</ul><table class="widefat striped rzv-table"><thead><tr><th>Hodnotenie</th><th>Zákazník</th><th>Návšteva</th><th>Stav</th><th></th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="5">Zatiaľ žiadne hodnotenia.</td></tr>';
		}
		foreach ( $rows as $r ) {
			$act     = function ( $op, $label, $confirm = '' ) use ( $r ) {
				return '<a class="button button-small"' . ( $confirm ? ' onclick="return confirm(\'' . esc_js( $confirm ) . '\')"' : '' ) . ' href="'
					. esc_url(
						wp_nonce_url(
							add_query_arg(
								array(
									'rate_do' => $op,
									'id'      => $r['id'],
								)
							),
							'rzv_rating_' . $r['id']
						)
					) . '">' . esc_html( $label ) . '</a> ';
			};
			$actions = ( 'published' !== $r['status'] ? $act( 'published', 'Zverejniť' ) : '' ) . ( 'hidden' !== $r['status'] ? $act( 'hidden', 'Skryť' ) : '' ) . $act( 'delete', 'Zmazať', 'Zmazať hodnotenie?' );
			$reply   = '<details><summary>' . ( $r['reply'] ? 'Upraviť odpoveď' : 'Odpovedať' ) . '</summary><form method="post">' . wp_nonce_field( 'rzv_reply_' . $r['id'], '_wpnonce', true, false )
				. '<input type="hidden" name="reply_id" value="' . (int) $r['id'] . '"><textarea name="reply" rows="2" class="large-text">' . esc_textarea( (string) $r['reply'] ) . '</textarea><button class="button button-small">Uložiť</button></form></details>';
			printf(
				'<tr><td><span class="rzv-stars-admin">%s</span>%s%s</td><td>%s<br><small>%s</small></td><td>%s<br><small>%s %s</small></td><td><span class="rzv-badge rzv-badge--r-%s">%s</span></td><td class="rzv-actions-col">%s</td></tr>',
				esc_html( str_repeat( '★', (int) $r['stars'] ) . str_repeat( '☆', 5 - (int) $r['stars'] ) ),
				$r['comment'] ? '<p>' . nl2br( esc_html( $r['comment'] ) ) . '</p>' : '',
				$reply . ( $r['reply'] ? '<p class="rzv-muted"><em>Odpoveď: ' . esc_html( $r['reply'] ) . '</em></p>' : '' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $reply je formulár zložený z wp_nonce_field/(int)/esc_textarea, odpoveď cez esc_html.
				esc_html( trim( $r['first_name'] . ' ' . $r['last_name'] ) ),
				esc_html( (string) $r['email'] ),
				esc_html( (string) $r['service_name'] ),
				esc_html( (string) $r['worker_name'] ),
				esc_html( $r['start_at'] ? Mailer::date( $r['start_at'] ) : '' ),
				esc_attr( $r['status'] ),
				esc_html( Ratings::STATUSES[ $r['status'] ] ?? $r['status'] ),
				$actions // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- zostavené len z esc_url/wp_nonce_url/esc_html/esc_js.
			);
		}
		echo '</tbody></table></div>';
	}
}
