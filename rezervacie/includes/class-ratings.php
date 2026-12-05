<?php
/**
 * Hodnotenia po návšteve.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Hodnotenia po návšteve – e-mail so žiadosťou, formulár (?rzv_rate=token), zverejnenie, shortcode.
 */
class Ratings {

	/**
	 * Popisy hodnôt (STATUSES) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function statuses(): array {
		return array(
			'pending'   => __( 'Awaiting approval', 'rezervacie' ),
			'published' => __( 'Published', 'rezervacie' ),
			'hidden'    => __( 'Hidden', 'rezervacie' ),
		);
	}

	/**
	 * Zaregistruje hooky verejnej stránky hodnotenia a shortcodu.
	 */
	public static function init(): void {
		add_action( 'template_redirect', array( self::class, 'page' ) );
		add_shortcode( 'rezervacie_hodnotenia', array( self::class, 'shortcode' ) );
	}

	/**
	 * Vráti verejnú URL formulára hodnotenia rezervácie.
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 * @return string URL s tokenom rezervácie.
	 */
	public static function url( array $b ): string {
		return add_query_arg( 'rzv_rate', $b['token'], home_url( '/' ) );
	}

	/**
	 * Cron: dokončenie prebehnutých rezervácií a rozoslanie žiadostí o hodnotenie.
	 */
	public static function cron(): void {
		global $wpdb;
		$t = Db::t( 'bookings' );
		if ( Settings::get( 'auto_complete' ) ) {
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'completed', updated_at = %s WHERE status = 'confirmed' AND end_at < %s", $t, Db::now(), Db::fmt( time() - HOUR_IN_SECONDS ) ) );
		}
		if ( ! Settings::get( 'ratings_enabled' ) ) {
			return;
		}
		$mode = Settings::get( 'ratings_mode', 'internal' );
		if ( 'external' === $mode && ! Settings::get( 'ratings_external_url' ) ) {
			return;
		}
		$delay = max( 0, (float) Settings::get( 'ratings_delay_hours', 2 ) ) * HOUR_IN_SECONDS;
		$ids   = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT b.id FROM %i b WHERE b.rating_sent = 0 AND b.status IN ('completed','confirmed')
             AND b.end_at <= %s AND b.end_at >= %s ORDER BY b.end_at LIMIT 30",
				$t,
				Db::fmt( time() - (int) $delay ),
				Db::fmt( time() - 7 * DAY_IN_SECONDS )
			)
		);
		foreach ( $ids as $id ) {
			$wpdb->update( $t, array( 'rating_sent' => 1 ), array( 'id' => (int) $id ) );
			$b = Booking::get( (int) $id );
			if ( ! $b || ! $b['email'] ) {
				continue;
			}
			// Jeden zákazník max. jedna žiadosť za 14 dní.
			$recent = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE customer_id = %d AND rating_sent = 2 AND end_at > %s',
					$t,
					(int) $b['customer_id'],
					Db::fmt( time() - 14 * DAY_IN_SECONDS )
				)
			);
			if ( $recent ) {
				continue;
			}
			$wpdb->update( $t, array( 'rating_sent' => 2 ), array( 'id' => (int) $id ) ); // 2 = e-mail odoslaný.
			self::send_request( $b );
		}
	}

	/**
	 * Odošle zákazníkovi e-mail so žiadosťou o hodnotenie (interný formulár alebo externý odkaz).
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 */
	public static function send_request( array $b ): void {
		$mode                 = Settings::get( 'ratings_mode', 'internal' );
		$link                 = 'external' === $mode ? (string) Settings::get( 'ratings_external_url' ) : self::url( $b );
		$vars                 = Mailer::vars( $b );
		$vars['{hodnotenie}'] = $link;
		$vars['{platba}']     = '';
		I18n::with( $b['locale'] ?? '', fn() => Mailer::send( $b['email'], strtr( Settings::get( 'tpl_rating_subject' ), $vars ), strtr( Settings::get( 'tpl_rating_body' ), $vars ) ) );
	}

	/**
	 * Nájde hodnotenie rezervácie.
	 *
	 * @param int $booking_id ID rezervácie.
	 * @return array<string,mixed>|null Riadok hodnotenia alebo null.
	 */
	public static function for_booking( int $booking_id ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE booking_id = %d', Db::t( 'ratings' ), $booking_id ), ARRAY_A );
		return $r ?: null;
	}

	/**
	 * Uloží hodnotenie návštevy a upozorní administrátora.
	 *
	 * @param array<string,mixed> $b       Riadok rezervácie.
	 * @param int                 $stars   Počet hviezdičiek (1–5).
	 * @param string              $comment Komentár zákazníka.
	 * @return array<string,mixed>|\WP_Error|null Uložené hodnotenie alebo chyba.
	 */
	public static function save( array $b, int $stars, string $comment ) {
		global $wpdb;
		if ( $stars < 1 || $stars > 5 ) {
			return new \WP_Error( 'rzv_input', __( 'Please select a star rating.', 'rezervacie' ) );
		}
		if ( self::for_booking( (int) $b['id'] ) ) {
			return new \WP_Error( 'rzv_input', __( 'You have already rated this visit. Thank you!', 'rezervacie' ) );
		}
		if ( ! in_array( $b['status'], array( 'completed', 'confirmed' ), true ) || Db::ts( $b['start_at'] ) > time() ) {
			return new \WP_Error( 'rzv_input', __( 'You can only rate after the visit.', 'rezervacie' ) );
		}
		$positive = $stars >= (int) Settings::get( 'ratings_threshold', 4 );
		$wpdb->insert(
			Db::t( 'ratings' ),
			array(
				'booking_id'  => (int) $b['id'],
				'customer_id' => (int) $b['customer_id'],
				'service_id'  => (int) $b['service_id'],
				'worker_id'   => (int) $b['worker_id'] ?: null,
				'stars'       => $stars,
				'comment'     => mb_substr( sanitize_textarea_field( $comment ), 0, 2000 ),
				'status'      => $positive && Settings::get( 'ratings_autopublish' ) ? 'published' : 'pending',
				'created_at'  => Db::now(),
			)
		);
		$r = self::for_booking( (int) $b['id'] );
		Mailer::admin_text(
			/* translators: 1: stars as ★/☆ characters, 2: service name. */
			sprintf( __( 'New rating %1$s – %2$s', 'rezervacie' ), str_repeat( '★', $stars ) . str_repeat( '☆', 5 - $stars ), $b['service_name'] ),
			$b['customer_name'] . ' · ' . $b['service_name'] . ' · ' . $b['worker_name'] . "\n\n" . ( $comment ?: __( '(no comment)', 'rezervacie' ) ) . "\n\n" . admin_url( 'admin.php?page=rzv-ratings' )
		);
		do_action( 'rezervacie_rating_saved', $r, $b );
		return $r;
	}

	/**
	 * Priemer a počet zverejnených hodnotení.
	 *
	 * @param array<string,mixed> $where Voliteľný filter: worker_id, service_id.
	 * @return array<string,mixed> Pole s kľúčmi count (int) a avg (float).
	 */
	public static function summary( array $where = array() ): array {
		global $wpdb;
		$sql  = "SELECT COUNT(*) AS n, AVG(stars) AS avg FROM %i WHERE status = 'published'";
		$args = array( Db::t( 'ratings' ) );
		if ( ! empty( $where['worker_id'] ) ) {
			$sql   .= ' AND worker_id = %d';
			$args[] = (int) $where['worker_id'];
		}
		if ( ! empty( $where['service_id'] ) ) {
			$sql   .= ' AND service_id = %d';
			$args[] = (int) $where['service_id'];
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql sa skladá len z textových konštánt a zástupných znakov, hodnoty idú cez prepare().
		$r = $wpdb->get_row( $wpdb->prepare( $sql, $args ), ARRAY_A );
		return array(
			'count' => (int) $r['n'],
			'avg'   => $r['n'] ? round( (float) $r['avg'], 1 ) : 0.0,
		);
	}

	/**
	 * Verejná stránka hodnotenia (?rzv_rate=token): zobrazí formulár a uloží hodnotenie.
	 */
	public static function page(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verejný odkaz z e-mailu, prístup chráni náhodný token v URL.
		if ( empty( $_GET['rzv_rate'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verejný odkaz z e-mailu, prístup chráni náhodný token v URL.
		$b = Booking::by_token( sanitize_text_field( wp_unslash( $_GET['rzv_rate'] ) ) );
		if ( ! $b ) {
			return;
		}
		$msg    = '';
		$err    = '';
		$done   = self::for_booking( (int) $b['id'] );
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'POST' === $method && ! $done ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- formulár hosťa (bez prihlásenia), pravosť zaručuje neuhádnuteľný token rezervácie v URL.
			$res = self::save( $b, intval( wp_unslash( $_POST['stars'] ?? 0 ) ), sanitize_textarea_field( wp_unslash( $_POST['comment'] ?? '' ) ) );
			if ( is_wp_error( $res ) ) {
				$err = $res->get_error_message();
			} else {
				$done = $res;
				$msg  = __( 'Thank you for your rating!', 'rezervacie' );
			}
		}
		$s   = Settings::all();
		$ext = $s['ratings_external_url'] && in_array( $s['ratings_mode'], array( 'both', 'external' ), true )
			&& $done && (int) $done['stars'] >= (int) $s['ratings_threshold'];
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		?><!doctype html>
<html lang="<?php echo esc_attr( str_replace( '_', '-', I18n::current() ) ); ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
		<?php /* translators: %s: business name. */ ?>
<title><?php echo esc_html( sprintf( __( 'Rating – %s', 'rezervacie' ), $s['business_name'] ) ); ?></title>
<style>
:root{--c:<?php echo esc_attr( $s['color_primary'] ); ?>}
*{box-sizing:border-box}body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#f5f5f5;color:#222;padding:32px 16px}
.box{max-width:520px;margin:0 auto;background:#fff;border-radius:14px;padding:28px 24px;box-shadow:0 6px 24px rgba(0,0,0,.08);text-align:center}
h1{font-size:22px;margin:0 0 6px}p{color:#555}
.stars{display:flex;flex-direction:row-reverse;justify-content:center;gap:6px;margin:18px 0}
.stars input{position:absolute;opacity:0;width:1px;height:1px}
.stars label{font-size:44px;line-height:1;color:#d0d0d0;cursor:pointer;transition:transform .1s}
.stars label:hover,.stars label:hover~label,.stars input:checked~label{color:#f5a623}
.stars input:focus-visible+label{outline:2px solid var(--c);border-radius:4px}
textarea{width:100%;min-height:110px;font:inherit;font-size:16px;padding:10px 12px;border:1px solid #ddd;border-radius:8px}
.btn{display:inline-block;margin-top:14px;padding:12px 22px;border-radius:8px;border:0;background:var(--c);color:#fff;font-size:16px;cursor:pointer;text-decoration:none}
.err{background:#fdecea;color:#b71c1c;padding:10px;border-radius:8px}.ok{font-size:40px}
.given{font-size:30px;color:#f5a623;letter-spacing:4px}
</style></head><body><div class="box">
<h1><?php echo esc_html( $s['business_name'] ); ?></h1>
<p><?php echo esc_html( $b['service_name'] . ' · ' . wp_date( _x( 'n/j/Y', 'date format', 'rezervacie' ), Db::ts( $b['start_at'] ), Db::tz() ) . ( $b['worker_name'] ? ' · ' . $b['worker_name'] : '' ) ); ?></p>
		<?php if ( $done ) : ?>
	<div class="ok">✓</div>
	<p><strong><?php echo esc_html( $msg ?: __( 'You have already rated this visit. Thank you!', 'rezervacie' ) ); ?></strong></p>
	<div class="given"><?php echo esc_html( str_repeat( '★', (int) $done['stars'] ) . str_repeat( '☆', 5 - (int) $done['stars'] ) ); ?></div>
			<?php if ( $ext ) : ?>
	<p><?php esc_html_e( 'Would you also help us with a public review? We really appreciate it.', 'rezervacie' ); ?></p>
				<?php /* translators: %s: name of the external review site. */ ?>
	<a class="btn" href="<?php echo esc_url( $s['ratings_external_url'] ); ?>" rel="noopener" target="_blank"><?php echo esc_html( sprintf( __( 'Rate us on %s', 'rezervacie' ), $s['ratings_external_name'] ) ); ?></a>
	<?php endif; ?>
	<p><a href="<?php echo esc_url( Settings::booking_url() ); ?>"><?php esc_html_e( 'New booking', 'rezervacie' ); ?></a></p>
		<?php else : ?>
	<p><?php esc_html_e( 'How satisfied were you?', 'rezervacie' ); ?></p>
			<?php
			if ( $err ) :
				?>
				<div class="err"><?php echo esc_html( $err ); ?></div><?php endif; ?>
	<form method="post">
	<div class="stars" role="radiogroup" aria-label="<?php esc_attr_e( 'Number of stars', 'rezervacie' ); ?>">
				<?php for ( $i = 5; $i >= 1; $i-- ) : ?>
		<input type="radio" id="s<?php echo absint( $i ); ?>" name="stars" value="<?php echo absint( $i ); ?>" required>
					<?php /* translators: %d: number of stars (1-5). */ ?>
		<label for="s<?php echo absint( $i ); ?>" title="<?php echo esc_attr( sprintf( __( '%d out of 5', 'rezervacie' ), $i ) ); ?>">★</label>
		<?php endfor; ?>
	</div>
	<textarea name="comment" maxlength="2000" placeholder="<?php esc_attr_e( 'What did you like, what could we improve? (optional)', 'rezervacie' ); ?>"></textarea>
	<button class="btn" type="submit"><?php esc_html_e( 'Submit rating', 'rezervacie' ); ?></button>
	</form>
		<?php endif; ?>
</div></body></html>
		<?php
		exit;
	}

	/**
	 * Shortcode [rezervacie_hodnotenia limit="10" min="4" worker="ID" service="ID"] – zoznam zverejnených hodnotení.
	 *
	 * @param array<string,mixed> $atts Atribúty shortcodu.
	 * @return string HTML zoznamu hodnotení.
	 */
	public static function shortcode( $atts ): string {
		global $wpdb;
		$a    = shortcode_atts(
			array(
				'limit'   => 10,
				'min'     => 1,
				'worker'  => 0,
				'service' => 0,
			),
			$atts,
			'rezervacie_hodnotenia'
		);
		$sql  = "SELECT r.*, c.first_name, c.last_name, s.name AS service_name FROM %i r
             LEFT JOIN %i c ON c.id = r.customer_id LEFT JOIN %i s ON s.id = r.service_id
             WHERE r.status = 'published' AND r.stars >= %d";
		$args = array( Db::t( 'ratings' ), Db::t( 'customers' ), Db::t( 'services' ), (int) $a['min'] );
		if ( (int) $a['worker'] ) {
			$sql   .= ' AND r.worker_id = %d';
			$args[] = (int) $a['worker'];
		}
		if ( (int) $a['service'] ) {
			$sql   .= ' AND r.service_id = %d';
			$args[] = (int) $a['service'];
		}
		$sql   .= ' ORDER BY r.created_at DESC LIMIT %d';
		$args[] = max( 1, min( 100, (int) $a['limit'] ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql sa skladá len z textových konštánt a zástupných znakov, hodnoty idú cez prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) ?: array();
		$sum  = self::summary(
			array(
				'worker_id'  => (int) $a['worker'],
				'service_id' => (int) $a['service'],
			)
		);
		if ( ! $sum['count'] ) {
			return '';
		}
		wp_enqueue_style( 'rzv-widget', REZERVACIE_URL . 'assets/widget.css', array(), REZERVACIE_VERSION );
		$h  = '<div class="rzv-ratings" style="--rzv-primary:' . esc_attr( Settings::get( 'color_primary' ) ) . '">';
		$h .= '<div class="rzv-ratings__sum"><span class="rzv-ratings__avg">' . esc_html( number_format_i18n( $sum['avg'], 1 ) ) . '</span> '
			/* translators: %d: number of reviews. */
			. self::stars_html( (int) round( $sum['avg'] ) ) . ' <span class="rzv-muted">(' . esc_html( sprintf( _n( '%d review', '%d reviews', $sum['count'], 'rezervacie' ), $sum['count'] ) ) . ')</span></div>';
		foreach ( $rows as $r ) {
			$name = trim( $r['first_name'] . ' ' . mb_substr( (string) $r['last_name'], 0, 1 ) . ( $r['last_name'] ? '.' : '' ) );
			$h   .= '<div class="rzv-rating">' . self::stars_html( (int) $r['stars'] )
				. ( $r['comment'] ? '<p>' . nl2br( esc_html( $r['comment'] ) ) . '</p>' : '' )
				. '<small class="rzv-muted">' . esc_html( $name . ' · ' . $r['service_name'] . ' · ' . wp_date( _x( 'n/j/Y', 'date format', 'rezervacie' ), Db::ts( $r['created_at'] ), Db::tz() ) ) . '</small>'
				. ( $r['reply'] ? '<div class="rzv-rating__reply"><strong>' . esc_html( Settings::get( 'business_name' ) ) . ':</strong> ' . nl2br( esc_html( $r['reply'] ) ) . '</div>' : '' )
				. '</div>';
		}
		// Štruktúrované dáta pre vyhľadávače.
		$ld = array(
			'@context'        => 'https://schema.org',
			'@type'           => 'LocalBusiness',
			'name'            => Settings::get( 'business_name' ),
			'aggregateRating' => array(
				'@type'       => 'AggregateRating',
				'ratingValue' => $sum['avg'],
				'reviewCount' => $sum['count'],
				'bestRating'  => 5,
			),
		);
		$h .= '<script type="application/ld+json">' . wp_json_encode( $ld ) . '</script>';
		return $h . '</div>';
	}

	/**
	 * Vráti HTML hviezdičiek (plné a vyblednuté).
	 *
	 * @param int $n Počet plných hviezdičiek (0–5).
	 * @return string HTML hviezdičiek.
	 */
	public static function stars_html( int $n ): string {
		// translators: %d: number of stars (0-5).
		return '<span class="rzv-stars" aria-label="' . esc_attr( sprintf( __( '%d out of 5', 'rezervacie' ), $n ) ) . '">' . str_repeat( '★', $n ) . '<span class="rzv-stars__off">' . str_repeat( '★', 5 - $n ) . '</span></span>';
	}
}
