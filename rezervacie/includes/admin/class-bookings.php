<?php
/**
 * Administračný zoznam rezervácií a čakacia listina.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Admin;

use Rezervacie\Booking;
use Rezervacie\Db;
use Rezervacie\Mailer;
use Rezervacie\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Stránky Rezervácie a Čakacia listina v administrácii.
 */
class Bookings {

	/**
	 * Prečíta filtre zoznamu rezervácií z URL (iba čítanie, bez zmeny údajov).
	 *
	 * @return array<string,mixed> Neprázdne filtre (from, to, status, worker_id, service_id, customer_id, q).
	 */
	public static function filters(): array {
		$g = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- filtre zoznamu sa iba čítajú, nič sa nemení.
		$f = array(
			'from'        => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $g['from'] ?? '' ) ? $g['from'] : wp_date( 'Y-m-d' ),
			'to'          => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $g['to'] ?? '' ) ? $g['to'] : '',
			'status'      => isset( $g['status'] ) && '' !== $g['status'] ? sanitize_key( $g['status'] ) : '',
			'worker_id'   => (int) ( $g['worker_id'] ?? 0 ),
			'service_id'  => (int) ( $g['service_id'] ?? 0 ),
			'customer_id' => (int) ( $g['customer_id'] ?? 0 ),
			'q'           => sanitize_text_field( $g['q'] ?? '' ),
		);
		return array_filter( $f );
	}

	/**
	 * Vypíše stránku so zoznamom rezervácií (filtre, tabuľka, stránkovanie).
	 */
	public static function render(): void {
		$f     = self::filters();
		$page  = max( 1, absint( wp_unslash( $_GET['paged'] ?? 1 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- číslo strany, iba čítanie.
		$per   = 50;
		$rows  = Booking::query(
			$f + array(
				'limit'  => $per,
				'offset' => ( $page - 1 ) * $per,
			)
		);
		$total = Booking::count( $f );

		echo '<div class="wrap rzv-admin">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Bookings', 'rezervacie' ) . '</h1> <a href="#" class="page-title-action" data-rzv-new>' . esc_html__( 'New booking', 'rezervacie' ) . '</a>';
		echo ' <a class="page-title-action" href="' . esc_url(
			wp_nonce_url(
				add_query_arg(
					array(
						'action' => 'rzv_export',
						'what'   => 'bookings',
					) + $f,
					admin_url( 'admin-post.php' )
				),
				'rzv_export'
			)
		) . '">' . esc_html__( 'Export CSV', 'rezervacie' ) . '</a>';
		echo '<hr class="wp-header-end">';

		// Filtre.
		echo '<form method="get" class="rzv-filters"><input type="hidden" name="page" value="rzv-bookings">';
		if ( ! empty( $f['customer_id'] ) ) {
			echo '<input type="hidden" name="customer_id" value="' . (int) $f['customer_id'] . '">';
			$c = Db::row( 'customers', (int) $f['customer_id'] );
			if ( $c ) {
				/* translators: %s: customer name */
				echo '<strong>' . sprintf( esc_html__( 'Customer: %s', 'rezervacie' ), esc_html( trim( $c['first_name'] . ' ' . $c['last_name'] ) ) ) . '</strong> ';
			}
		}
		printf( '<label>' . esc_html__( 'From', 'rezervacie' ) . ' <input type="date" name="from" value="%s"></label> ', esc_attr( $f['from'] ?? '' ) );
		printf( '<label>' . esc_html__( 'To', 'rezervacie' ) . ' <input type="date" name="to" value="%s"></label> ', esc_attr( $f['to'] ?? '' ) );
		echo '<select name="status"><option value="">' . esc_html__( 'All statuses', 'rezervacie' ) . '</option>';
		foreach ( Booking::statuses() as $k => $l ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( $f['status'] ?? '', $k, false ), esc_html( $l ) );
		}
		echo '</select> <select name="worker_id"><option value="">' . esc_html__( 'All staff members', 'rezervacie' ) . '</option>';
		foreach ( Db::all( 'workers' ) as $w ) {
			printf( '<option value="%d"%s>%s</option>', (int) $w['id'], selected( $f['worker_id'] ?? 0, (int) $w['id'], false ), esc_html( $w['name'] ) );
		}
		echo '</select> <select name="service_id"><option value="">' . esc_html__( 'All services', 'rezervacie' ) . '</option>';
		foreach ( Db::all( 'services' ) as $s ) {
			printf( '<option value="%d"%s>%s</option>', (int) $s['id'], selected( $f['service_id'] ?? 0, (int) $s['id'], false ), esc_html( $s['name'] ) );
		}
		echo '</select> ';
		printf( '<input type="search" name="q" value="%s" placeholder="' . esc_attr__( 'Name, email, phone', 'rezervacie' ) . '"> ', esc_attr( $f['q'] ?? '' ) );
		echo '<button class="button">' . esc_html__( 'Filter', 'rezervacie' ) . '</button> <a class="button-link" href="' . esc_url( admin_url( 'admin.php?page=rzv-bookings' ) ) . '">' . esc_html__( 'Clear filter', 'rezervacie' ) . '</a></form>';

		echo '<table class="widefat striped rzv-table"><thead><tr><th>' . esc_html__( 'Date & time', 'rezervacie' ) . '</th><th>' . esc_html__( 'Customer', 'rezervacie' ) . '</th><th>' . esc_html__( 'Service', 'rezervacie' ) . '</th><th>' . esc_html__( 'Staff member', 'rezervacie' ) . '</th><th>' . esc_html__( 'Price', 'rezervacie' ) . '</th><th>' . esc_html__( 'Payment', 'rezervacie' ) . '</th><th>' . esc_html__( 'Status', 'rezervacie' ) . '</th><th>' . esc_html__( 'Created', 'rezervacie' ) . '</th><th></th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="9">' . esc_html__( 'No bookings for the selected filter.', 'rezervacie' ) . '</td></tr>';
		}
		foreach ( $rows as $b ) {
			$actions = array();
			$st      = fn( $s, $l, $notify = 1 ) => '<a class="button button-small" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rzv_status&id=' . $b['id'] . '&status=' . $s . '&notify=' . $notify ), 'rzv_status_' . $b['id'] ) ) . '">' . esc_html( $l ) . '</a>';
			if ( 'pending' === $b['status'] ) {
				$actions[] = $st( 'confirmed', __( 'Confirm', 'rezervacie' ) );
			}
			if ( in_array( $b['status'], array( 'pending', 'confirmed' ), true ) ) {
				if ( Db::ts( $b['start_at'] ) < time() ) {
					$actions[] = $st( 'completed', __( 'Showed up', 'rezervacie' ), 0 );
					$actions[] = $st( 'no_show', __( 'No-show', 'rezervacie' ), 0 );
				}
			}
			$actions[] = '<a href="#" class="button button-small" data-rzv-edit="' . (int) $b['id'] . '">' . esc_html__( 'Edit', 'rezervacie' ) . '</a>';
			$extra     = $b['addons_list'] ? '<br><small>+ ' . esc_html( implode( ', ', array_column( $b['addons_list'], 'name' ) ) ) . '</small>' : '';
			$note      = $b['note'] ? '<br><small class="rzv-note">' . esc_html( $b['note'] ) . '</small>' : '';
			printf(
				'<tr><td><strong>%s</strong><br>%s – %s</td><td><a href="%s">%s</a><br><small>%s %s</small>%s</td><td>%s%s</td><td>%s</td><td>%s</td><td>%s</td><td><span class="rzv-badge rzv-badge--%s">%s</span></td><td><small>%s<br>%s</small></td><td class="rzv-actions-col">%s</td></tr>',
				esc_html( wp_date( 'D j. n. Y', Db::ts( $b['start_at'] ), Db::tz() ) ),
				esc_html( substr( $b['start_at'], 11, 5 ) ),
				esc_html( substr( $b['end_at'], 11, 5 ) ),
				esc_url( admin_url( 'admin.php?page=rzv-customers&edit=' . $b['customer_id'] ) ),
				esc_html( $b['customer_name'] ),
				esc_html( $b['phone'] ),
				esc_html( $b['email'] ),
				$note, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $note je zložený z esc_html() vyššie.
				esc_html( $b['service_name'] ),
				$extra, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $extra je zložený z esc_html() vyššie.
				esc_html( $b['worker_name'] ),
				esc_html( Settings::money( \Rezervacie\Pricing::total( $b ) ) ) . ( $b['coupon_code'] ? '<br><small>' . esc_html( $b['coupon_code'] ) . '</small>' : '' ) . ( (float) $b['voucher_amount'] > 0 ? '<br><small>' .
					/* translators: %s: voucher amount */
					sprintf( esc_html__( 'voucher −%s', 'rezervacie' ), esc_html( Settings::money( $b['voucher_amount'] ) ) ) . '</small>' : '' ),
				self::pay_label( $b ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pay_label() vracia HTML so všetkými dynamickými časťami cez esc_html().
				esc_attr( $b['status'] ),
				esc_html( $b['status_label'] ),
				esc_html( Mailer::date( $b['created_at'] ) ),
				esc_html( 'web' === $b['source'] ? 'online' : 'admin' ),
				implode( ' ', $actions ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tlačidlá akcií sú zložené z esc_url()/esc_html()/(int).
			);
		}
		echo '</tbody></table>';
		$pages = (int) ceil( $total / $per );
		echo '<div class="tablenav"><div class="tablenav-pages"><span class="displaying-num">' .
			/* translators: %d: number of items */
			esc_html( sprintf( _n( '%d item', '%d items', (int) $total, 'rezervacie' ), (int) $total ) ) . '</span> ';
		if ( $pages > 1 ) {
			echo paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- paginate_links() vracia HTML escapovaný vo WordPresse.
				array(
					'base'    => add_query_arg( 'paged', '%#%' ),
					'format'  => '',
					'current' => $page,
					'total'   => $pages,
				)
			);
		}
		echo '</div></div></div>';
	}

	/**
	 * Vráti HTML štítok stavu platby rezervácie (zaplatené / zostáva doplatiť / na mieste).
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 * @return string HTML štítku (dynamické časti sú escapované).
	 */
	private static function pay_label( array $b ): string {
		$total = \Rezervacie\Pricing::total( $b );
		$due   = \Rezervacie\Pricing::due( $b );
		if ( $total <= 0 ) {
			return '<span class="rzv-badge rzv-badge--confirmed">—</span>';
		}
		if ( $due <= 0 ) {
			return '<span class="rzv-badge rzv-badge--confirmed">' . esc_html__( 'paid', 'rezervacie' ) . '</span>';
		}
		if ( (float) $b['paid'] > 0 ) {
			/* translators: %s: remaining amount due */
			return '<span class="rzv-badge rzv-badge--pending">' . sprintf( esc_html__( 'due %s', 'rezervacie' ), esc_html( Settings::money( $due ) ) ) . '</span>';
		}
		return '<small>' . esc_html__( 'on site', 'rezervacie' ) . '</small>';
	}

	/**
	 * Vypíše stránku s čakacou listinou (náhradníci) a spracuje zmazanie záznamu.
	 */
	public static function render_waitlist(): void {
		global $wpdb;
		if ( isset( $_GET['del'] ) && check_admin_referer( 'rzv_wl_' . (int) $_GET['del'] ) ) {
			$wpdb->delete( Db::t( 'waitlist' ), array( 'id' => (int) $_GET['del'] ) );
		}
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT w.*, c.first_name, c.last_name, c.email, c.phone, s.name AS service_name, k.name AS worker_name FROM %i w
             LEFT JOIN %i c ON c.id = w.customer_id
             LEFT JOIN %i s ON s.id = w.service_id
             LEFT JOIN %i k ON k.id = w.worker_id
             WHERE w.date >= CURDATE() - INTERVAL 7 DAY ORDER BY w.date ASC, w.id ASC',
				Db::t( 'waitlist' ),
				Db::t( 'customers' ),
				Db::t( 'services' ),
				Db::t( 'workers' )
			),
			ARRAY_A
		) ?: array();
		$labels = array(
			'waiting'  => __( 'Waiting', 'rezervacie' ),
			'notified' => __( 'Notified', 'rezervacie' ),
			'expired'  => _x( 'Expired', 'waitlist status', 'rezervacie' ),
			'booked'   => __( 'Booked', 'rezervacie' ),
		);
		echo '<div class="wrap rzv-admin"><h1>' . esc_html__( 'Waitlist (substitutes)', 'rezervacie' ) . '</h1>';
		if ( ! Settings::get( 'waitlist' ) ) {
			echo '<div class="notice notice-warning"><p>';
			printf(
				/* translators: %s: link to the Settings page */
				esc_html__( 'The waitlist is turned off. Turn it on in %s.', 'rezervacie' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=rzv-settings&tab=booking' ) ) . '">' . esc_html_x( 'Settings', 'settings link', 'rezervacie' ) . '</a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- link built from esc_url()/esc_html__().
			);
			echo '</p></div>';
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Day', 'rezervacie' ) . '</th><th>' . esc_html__( 'Service', 'rezervacie' ) . '</th><th>' . esc_html__( 'Staff member', 'rezervacie' ) . '</th><th>' . esc_html__( 'Customer', 'rezervacie' ) . '</th><th>' . esc_html__( 'Contact', 'rezervacie' ) . '</th><th>' . esc_html__( 'Status', 'rezervacie' ) . '</th><th>' . esc_html__( 'Signed up', 'rezervacie' ) . '</th><th></th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="8">' . esc_html__( 'No one is waiting.', 'rezervacie' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s<br>%s</td><td>%s</td><td>%s</td><td><a class="button button-small button-link-delete" href="%s">%s</a></td></tr>',
				esc_html( wp_date( 'D j. n. Y', Db::ts( $r['date'] . ' 12:00:00' ), Db::tz() ) ),
				esc_html( $r['service_name'] ),
				esc_html( $r['worker_name'] ?: __( 'anyone', 'rezervacie' ) ),
				esc_html( trim( $r['first_name'] . ' ' . $r['last_name'] ) ),
				esc_html( $r['email'] ),
				esc_html( $r['phone'] ),
				esc_html( $labels[ $r['status'] ] ?? $r['status'] ),
				esc_html( Mailer::date( $r['created_at'] ) ),
				esc_url( wp_nonce_url( admin_url( 'admin.php?page=rzv-waitlist&del=' . $r['id'] ), 'rzv_wl_' . $r['id'] ) ),
				esc_html__( 'Delete', 'rezervacie' )
			);
		}
		echo '</tbody></table></div>';
	}
}
