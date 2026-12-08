<?php
/**
 * Administrácia: hodnotenia.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Admin;

use Prenota\Core\Storage\Repository\RatingsAdminRepository;
use Rezervacie\Mailer;
use Rezervacie\Ratings;
use Rezervacie\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Admin F3: hodnotenia (prenájmy sú obrazovka CRUD jadra).
 */
class Extras {

	/* ---------- hodnotenia ---------- */

	/**
	 * Spracuje akcie nad hodnoteniami: zverejniť, skryť, zmazať a uloženie odpovede.
	 *
	 * @return void
	 */
	public static function handle_ratings(): void {
		if ( ! current_user_can( 'rzv_manage' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce sa overuje check_admin_referer() v tej istej podmienke.
		if ( isset( $_GET['rate_do'], $_GET['id'] ) && check_admin_referer( 'rzv_rating_' . absint( wp_unslash( $_GET['id'] ) ) ) ) {
			$id = absint( wp_unslash( $_GET['id'] ) );
			$op = sanitize_key( wp_unslash( $_GET['rate_do'] ) );
			if ( 'delete' === $op ) {
				self::repo()->delete( $id );
			} elseif ( isset( Ratings::statuses()[ $op ] ) ) {
				self::repo()->setStatus( $id, $op );
			}
			wp_safe_redirect( remove_query_arg( array( 'rate_do', 'id', '_wpnonce' ) ) );
			exit;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce sa overuje check_admin_referer() hneď v nasledujúcom riadku bloku.
		if ( 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) && isset( $_POST['reply_id'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- ID slúži na zostavenie nonce, ten sa overuje hneď nižšie.
			$id = absint( wp_unslash( $_POST['reply_id'] ) );
			check_admin_referer( 'rzv_reply_' . $id );
			self::repo()->setReply( $id, sanitize_textarea_field( wp_unslash( $_POST['reply'] ?? '' ) ) );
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
		// Filtre sú čisto čítajúce parametre URL.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- čisto čítajúce filtre zoznamu, nemenia dáta.
		$status = sanitize_key( wp_unslash( $_GET['status'] ?? '' ) );
		$worker = absint( wp_unslash( $_GET['worker_id'] ?? 0 ) );
		$msg    = sanitize_key( wp_unslash( $_GET['msg'] ?? '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		// Neplatný stav sa ignoruje (bez filtra), nulový pracovník = všetci.
		$status_filter = isset( Ratings::statuses()[ $status ] ) ? $status : '';
		$rows          = self::repo()->list( $status_filter, $worker );
		$all           = self::repo()->summary();
		$per_worker    = self::repo()->perWorker();

		echo '<div class="wrap rzv-admin"><h1>' . esc_html__( 'Reviews', 'rezervacie' ) . '</h1>';
		if ( ! Settings::get( 'ratings_enabled' ) ) {
			echo '<div class="notice notice-warning"><p>';
			printf(
				/* translators: %s: link to the Settings page */
				esc_html__( 'Collecting reviews is turned off. Turn it on in %s.', 'rezervacie' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=rzv-settings&tab=ratings' ) ) . '">' . esc_html_x( 'Settings', 'settings link', 'rezervacie' ) . '</a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- link built from esc_url()/esc_html__().
			);
			echo '</p></div>';
		}
		if ( 'saved' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Reply saved.', 'rezervacie' ) . '</p></div>';
		}
		echo '<div class="rzv-kpis">';
		echo '<div class="rzv-kpi"><span>' . esc_html__( 'Average', 'rezervacie' ) . '</span><strong>' . ( $all['n'] ? esc_html( number_format_i18n( (float) $all['a'], 1 ) ) . ' ★' : '—' ) . '</strong><small>' .
			/* translators: %d: number of reviews */
			esc_html( sprintf( _n( '%d review', '%d reviews', (int) $all['n'], 'rezervacie' ), (int) $all['n'] ) ) . '</small></div>';
		foreach ( $per_worker as $p ) {
			echo '<div class="rzv-kpi"><span>' . esc_html( $p['name'] ) . '</span><strong>' . esc_html( number_format_i18n( (float) $p['a'], 1 ) ) . ' ★</strong><small>' .
				/* translators: %d: number of reviews */
				esc_html( sprintf( _n( '%d review', '%d reviews', (int) $p['n'], 'rezervacie' ), (int) $p['n'] ) ) . '</small></div>';
		}
		echo '</div><p class="description">';
		printf(
			/* translators: 1: shortcode, 2: example attributes */
			esc_html__( 'Add it to the website with the shortcode %1$s (optionally %2$s).', 'rezervacie' ),
			'<code>[rezervacie_hodnotenia]</code>',
			'<code>limit="10" min="4" worker="ID"</code>'
		);
		echo '</p>';

		echo '<ul class="subsubsub">';
		$links       = array( '' => __( 'All', 'rezervacie' ) ) + Ratings::statuses();
		$i           = 0;
		$links_count = count( $links );
		foreach ( $links as $k => $l ) {
			echo '<li><a href="' . esc_url( admin_url( 'admin.php?page=rzv-ratings' . ( $k ? '&status=' . $k : '' ) ) ) . '"' . ( $status === $k ? ' class="current"' : '' ) . '>' . esc_html( $l ) . '</a>' . ( ++$i < $links_count ? ' | ' : '' ) . '</li>';
		}
		echo '</ul><table class="widefat striped rzv-table"><thead><tr><th>' . esc_html__( 'Review', 'rezervacie' ) . '</th><th>' . esc_html__( 'Customer', 'rezervacie' ) . '</th><th>' . esc_html__( 'Visit', 'rezervacie' ) . '</th><th>' . esc_html__( 'Status', 'rezervacie' ) . '</th><th></th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="5">' . esc_html__( 'No reviews yet.', 'rezervacie' ) . '</td></tr>';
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
			$actions = ( 'published' !== $r['status'] ? $act( 'published', __( 'Publish', 'rezervacie' ) ) : '' ) . ( 'hidden' !== $r['status'] ? $act( 'hidden', __( 'Hide', 'rezervacie' ) ) : '' ) . $act( 'delete', __( 'Delete', 'rezervacie' ), __( 'Delete this review?', 'rezervacie' ) );
			$reply   = '<details><summary>' . ( $r['reply'] ? esc_html__( 'Edit reply', 'rezervacie' ) : esc_html__( 'Reply', 'rezervacie' ) ) . '</summary><form method="post">' . wp_nonce_field( 'rzv_reply_' . $r['id'], '_wpnonce', true, false )
				. '<input type="hidden" name="reply_id" value="' . (int) $r['id'] . '"><textarea name="reply" rows="2" class="large-text">' . esc_textarea( (string) $r['reply'] ) . '</textarea><button class="button button-small">' . esc_html__( 'Save', 'rezervacie' ) . '</button></form></details>';
			printf(
				'<tr><td><span class="rzv-stars-admin">%s</span>%s%s</td><td>%s<br><small>%s</small></td><td>%s<br><small>%s %s</small></td><td><span class="rzv-badge rzv-badge--r-%s">%s</span></td><td class="rzv-actions-col">%s</td></tr>',
				esc_html( str_repeat( '★', (int) $r['stars'] ) . str_repeat( '☆', 5 - (int) $r['stars'] ) ),
				$r['comment'] ? '<p>' . nl2br( esc_html( $r['comment'] ) ) . '</p>' : '',
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $reply je formulár zložený z wp_nonce_field/(int)/esc_textarea, odpoveď cez esc_html.
				$reply . ( $r['reply'] ? '<p class="rzv-muted"><em>' .
					/* translators: %s: reply text */
					sprintf( esc_html__( 'Reply: %s', 'rezervacie' ), esc_html( $r['reply'] ) ) . '</em></p>' : '' ),
				esc_html( trim( $r['first_name'] . ' ' . $r['last_name'] ) ),
				esc_html( (string) $r['email'] ),
				esc_html( (string) $r['service_name'] ),
				esc_html( (string) $r['worker_name'] ),
				esc_html( $r['start_at'] ? Mailer::date( $r['start_at'] ) : '' ),
				esc_attr( $r['status'] ),
				esc_html( Ratings::statuses()[ $r['status'] ] ?? $r['status'] ),
				$actions // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- zostavené len z esc_url/wp_nonce_url/esc_html/esc_js.
			);
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Repozitár administrácie hodnotení.
	 */
	private static function repo(): RatingsAdminRepository {
		return \Rezervacie\Bridge\Wp::repo( RatingsAdminRepository::class );
	}
}
