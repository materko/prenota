<?php
/**
 * Odosielanie e-mailov (rezervácie, poukážky, čakacia listina, pripomienky).
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * E-maily zákazníkom, pracovníkom a administrátorovi.
 */
class Mailer {

	/**
	 * Zástupné symboly šablón e-mailov a ich popis v jazyku používateľa.
	 * Názvy symbolov ostávajú rovnaké vo všetkých jazykoch (uložené šablóny ich používajú).
	 *
	 * @return array<string,string>
	 */
	public static function placeholders(): array {
		return array(
			'{meno}'       => __( 'Customer\'s first name', 'rezervacie' ),
			'{priezvisko}' => __( 'Customer\'s last name', 'rezervacie' ),
			'{sluzba}'     => __( 'Service name', 'rezervacie' ),
			'{pracovnik}'  => __( 'Staff member', 'rezervacie' ),
			'{datum}'      => __( 'Date', 'rezervacie' ),
			'{cas}'        => __( 'Start time', 'rezervacie' ),
			'{trvanie}'    => __( 'Duration in minutes', 'rezervacie' ),
			'{cena}'       => __( 'Price', 'rezervacie' ),
			'{detail}'     => __( 'Booking summary', 'rezervacie' ),
			'{odkaz}'      => __( 'Link to manage / cancel', 'rezervacie' ),
			'{prevadzka}'  => __( 'Business name and contact', 'rezervacie' ),
			'{rezervacia}' => __( 'Link to the booking form', 'rezervacie' ),
			'{platba}'     => __( 'Payment details (QR / online), if anything is due', 'rezervacie' ),
			'{kod}'        => __( 'Voucher code (voucher e-mails)', 'rezervacie' ),
			'{poukazka}'   => __( 'Voucher name', 'rezervacie' ),
			'{platnost}'   => __( 'Voucher validity', 'rezervacie' ),
		);
	}

	/**
	 * Odošle zákazníkovi e-mail o rezervácii podľa šablóny (typy: pending, confirmed, cancelled, changed, reminder).
	 *
	 * @param array<string,mixed> $b    Riadok rezervácie.
	 * @param string              $type Typ e-mailu.
	 * @return bool True, ak bol e-mail odoslaný.
	 */
	public static function booking( array $b, string $type ): bool {
		if ( ! $b['email'] ) {
			return false;
		}
		$ok = I18n::with( $b['locale'] ?? '', fn() => self::booking_mail( $b, $type ) );
		if ( in_array( $type, array( 'confirmed', 'pending', 'changed', 'cancelled' ), true ) ) {
			self::worker_notice( $b, $type );
		}
		return $ok;
	}

	/**
	 * Zostaví a odošle e-mail o rezervácii v aktuálnom jazyku textov pluginu.
	 *
	 * @param array<string,mixed> $b    Riadok rezervácie.
	 * @param string              $type Typ e-mailu.
	 * @return bool True, ak bol e-mail odoslaný.
	 */
	private static function booking_mail( array $b, string $type ): bool {
		$subject = Settings::get( "tpl_{$type}_subject", '' );
		$body    = Settings::get( "tpl_{$type}_body", '' );
		if ( ! $subject || ! $body ) {
			return false;
		}
		$vars = self::vars( $b );
		if ( '' !== $vars['{platba}'] && false === strpos( $body, '{platba}' ) && in_array( $type, array( 'confirmed', 'pending', 'reminder' ), true ) ) {
			$body = rtrim( $body ) . "\n\n{platba}";
		}
		$attach = array();
		if ( in_array( $type, array( 'confirmed', 'changed' ), true ) ) {
			$attach[] = self::ics( $b );
		}
		$ok = self::send( $b['email'], strtr( $subject, $vars ), strtr( $body, $vars ), $attach );
		foreach ( $attach as $f ) {
			wp_delete_file( $f );
		}
		return $ok;
	}

	/**
	 * Oznámi administrátorovi novú rezerváciu.
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 */
	public static function admin_new( array $b ): void {
		$label = 'pending' === $b['status'] ? __( 'New booking (awaiting confirmation)', 'rezervacie' ) : __( 'New booking', 'rezervacie' );
		$body  = self::detail( $b );
		// translators: %s: customer name.
		$body .= "\n\n" . sprintf( __( 'Customer: %s', 'rezervacie' ), $b['customer_name'] );
		// translators: %s: e-mail address.
		$body .= "\n" . sprintf( __( 'E-mail: %s', 'rezervacie' ), $b['email'] );
		// translators: %s: phone number.
		$body .= "\n" . sprintf( __( 'Phone: %s', 'rezervacie' ), $b['phone'] );
		if ( $b['note'] ) {
			// translators: %s: note text.
			$body .= "\n" . sprintf( __( 'Note: %s', 'rezervacie' ), $b['note'] );
		}
		// translators: %s: admin URL.
		$body .= "\n\n" . sprintf( __( 'Administration: %s', 'rezervacie' ), admin_url( 'admin.php?page=rzv-bookings&edit=' . $b['id'] ) );
		self::admin_text( $label . ' – ' . $b['service_name'] . ' ' . self::date( $b['start_at'] ), $body );
	}

	/**
	 * Oznámi administrátorovi zrušenie rezervácie zákazníkom.
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 */
	public static function admin_cancelled( array $b ): void {
		self::admin_text(
			/* translators: 1: service name, 2: date and time. */
			sprintf( __( 'Customer cancelled the booking – %1$s %2$s', 'rezervacie' ), $b['service_name'], self::date( $b['start_at'] ) ),
			// translators: 1: customer name, 2: phone number.
			self::detail( $b ) . "\n\n" . sprintf( __( 'Customer: %1$s %2$s', 'rezervacie' ), $b['customer_name'], $b['phone'] )
		);
	}

	/**
	 * Odošle administrátorovi textový e-mail, ak sú upozornenia zapnuté.
	 *
	 * @param string $subject Predmet e-mailu.
	 * @param string $body    Telo e-mailu.
	 */
	public static function admin_text( string $subject, string $body ): void {
		if ( ! Settings::get( 'notify_admin' ) ) {
			return;
		}
		$to = array_filter( array_map( 'trim', explode( ',', Settings::get( 'notify_emails' ) ?: Settings::get( 'business_email' ) ) ) );
		if ( $to ) {
			self::send( $to, $subject, $body );
		}
	}

	/**
	 * Upozorní zákazníka z čakacej listiny na uvoľnené termíny.
	 *
	 * @param array<string,mixed> $c     Riadok zákazníka.
	 * @param array<string,mixed> $svc   Riadok služby.
	 * @param string              $date  Dátum (Y-m-d).
	 * @param string[]            $times Zoznam voľných časov.
	 */
	public static function waitlist( array $c, array $svc, string $date, array $times ): void {
		I18n::with( $c['locale'] ?? '', fn() => self::waitlist_mail( $c, $svc, $date, $times ) );
	}

	/**
	 * Zostaví a odošle e-mail čakacej listiny v aktuálnom jazyku textov pluginu.
	 *
	 * @param array<string,mixed> $c     Riadok zákazníka.
	 * @param array<string,mixed> $svc   Riadok služby.
	 * @param string              $date  Dátum (Y-m-d).
	 * @param string[]            $times Zoznam voľných časov.
	 */
	private static function waitlist_mail( array $c, array $svc, string $date, array $times ): void {
		$vars = array(
			'{meno}'       => $c['first_name'],
			'{priezvisko}' => $c['last_name'],
			'{sluzba}'     => $svc['name'],
			'{datum}'      => wp_date( _x( 'n/j/Y', 'date format', 'rezervacie' ), Db::ts( $date . ' 12:00:00' ), Db::tz() ),
			'{cas}'        => implode( ', ', array_slice( $times, 0, 8 ) ),
			'{rezervacia}' => Settings::booking_url(),
			'{prevadzka}'  => self::business(),
		);
		self::send( $c['email'], strtr( Settings::get( 'tpl_waitlist_subject' ), $vars ), strtr( Settings::get( 'tpl_waitlist_body' ), $vars ) );
	}

	/**
	 * Upozorní pracovníka na zmenu rezervácie, ak má zapnuté upozornenia.
	 *
	 * @param array<string,mixed> $b    Riadok rezervácie.
	 * @param string              $type Typ e-mailu.
	 */
	private static function worker_notice( array $b, string $type ): void {
		$w = Db::row( 'workers', (int) $b['worker_id'] );
		if ( ! $w || ! $w['notify'] || ! is_email( $w['email'] ) ) {
			return;
		}
		$labels = array(
			'pending'   => __( 'New booking', 'rezervacie' ),
			'confirmed' => __( 'Confirmed booking', 'rezervacie' ),
			'changed'   => __( 'Changed booking', 'rezervacie' ),
			'cancelled' => __( 'Cancelled booking', 'rezervacie' ),
		);
		// translators: 1: customer name, 2: phone number.
		$body = self::detail( $b ) . "\n\n" . sprintf( __( 'Customer: %1$s %2$s', 'rezervacie' ), $b['customer_name'], $b['phone'] );
		if ( $b['note'] ) {
			// translators: %s: note text.
			$body .= "\n" . sprintf( __( 'Note: %s', 'rezervacie' ), $b['note'] );
		}
		self::send(
			$w['email'],
			( $labels[ $type ] ?? __( 'Booking', 'rezervacie' ) ) . ' – ' . $b['service_name'] . ' ' . self::date( $b['start_at'] ),
			$body
		);
	}

	/**
	 * Zostaví hodnoty zástupných symbolov pre rezerváciu.
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 * @return array<string,string> Mapa symbol => hodnota.
	 */
	public static function vars( array $b ): array {
		$ts = Db::ts( $b['start_at'] );
		return array(
			'{meno}'       => $b['first_name'],
			'{priezvisko}' => $b['last_name'],
			'{sluzba}'     => $b['service_name'],
			'{pracovnik}'  => $b['worker_name'],
			'{datum}'      => wp_date( _x( 'n/j/Y', 'date format', 'rezervacie' ), $ts, Db::tz() ),
			'{cas}'        => wp_date( 'H:i', $ts, Db::tz() ),
			'{trvanie}'    => (string) round( ( Db::ts( $b['end_at'] ) - $ts ) / 60 ),
			'{cena}'       => Settings::money( Pricing::total( $b ) ),
			'{detail}'     => self::detail( $b ),
			'{odkaz}'      => Booking::manage_url( $b ),
			'{prevadzka}'  => self::business(),
			'{rezervacia}' => Settings::booking_url(),
			'{platba}'     => in_array( $b['status'], array( 'confirmed', 'pending' ), true ) && Settings::get( 'qr_enabled' ) ? Payments::email_text( Payments::for_booking_due( $b ) ) : '',
		);
	}

	/**
	 * Odošle kupujúcemu e-mail s objednávkou poukážky a platobnými údajmi.
	 *
	 * @param array<string,mixed> $v Riadok poukážky.
	 */
	public static function voucher_order( array $v ): void {
		$ins = Payments::pending_for_voucher( (int) $v['id'] );
		// translators: %s: voucher URL.
		self::voucher_mail(
			$v,
			'tpl_voucher_order',
			array(
				/* translators: %s: link to the voucher and payment. */
				'{platba}' => Payments::email_text( $ins ) . "\n\n" . sprintf( __( 'Voucher and payment: %s', 'rezervacie' ), Vouchers::url( $v ) ),
			)
		);
	}

	/**
	 * Odošle kupujúcemu e-mail s uhradenou poukážkou.
	 *
	 * @param array<string,mixed> $v Riadok poukážky.
	 */
	public static function voucher( array $v ): void {
		self::voucher_mail( $v, 'tpl_voucher', array() );
	}

	/**
	 * Odošle e-mail poukážky podľa šablóny.
	 *
	 * @param array<string,mixed>  $v     Riadok poukážky.
	 * @param string               $tpl   Predpona kľúčov šablóny.
	 * @param array<string,string> $extra Doplnkové hodnoty symbolov.
	 */
	private static function voucher_mail( array $v, string $tpl, array $extra ): void {
		if ( ! is_email( $v['buyer_email'] ) ) {
			return;
		}
		I18n::with( $v['locale'] ?? '', fn() => self::voucher_send( $v, $tpl, $extra ) );
	}

	/**
	 * Odošle e-mail poukážky v aktuálnom jazyku textov pluginu.
	 *
	 * @param array<string,mixed>  $v     Riadok poukážky.
	 * @param string               $tpl   Predpona kľúčov šablóny.
	 * @param array<string,string> $extra Doplnkové hodnoty symbolov.
	 */
	private static function voucher_send( array $v, string $tpl, array $extra ): void {
		$first = explode( ' ', trim( (string) $v['buyer_name'] ) )[0] ?? '';
		$vars  = $extra + array(
			'{meno}'      => $first,
			'{kod}'       => $v['code'],
			'{poukazka}'  => $v['name'],
			'{cena}'      => Settings::money( (float) $v['price'] - (float) $v['discount'] ),
			'{platnost}'  => Vouchers::date( $v['valid_to'] ),
			'{odkaz}'     => Vouchers::url( $v ),
			'{prevadzka}' => self::business(),
			'{platba}'    => '',
		);
		self::send( $v['buyer_email'], strtr( Settings::get( $tpl . '_subject' ), $vars ), strtr( Settings::get( $tpl . '_body' ), $vars ) );
	}

	/**
	 * Zostaví textové zhrnutie rezervácie.
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 * @return string Viacriadkový text.
	 */
	public static function detail( array $b ): string {
		$ts    = Db::ts( $b['start_at'] );
		$lines = array(
			/* translators: 1: service name. */
			sprintf( __( 'Service: %s', 'rezervacie' ), $b['service_name'] ),
			// translators: 1: start date and time, 2: end time.
			sprintf( __( 'Appointment: %1$s – %2$s', 'rezervacie' ), wp_date( _x( 'l n/j/Y, H:i', 'day name and date and time format', 'rezervacie' ), $ts, Db::tz() ), wp_date( 'H:i', Db::ts( $b['end_at'] ), Db::tz() ) ),
		);
		if ( $b['worker_name'] ) {
			// translators: %s: staff member name.
			$lines[] = sprintf( __( 'Staff member: %s', 'rezervacie' ), $b['worker_name'] );
		}
		foreach ( $b['addons_list'] as $a ) {
			$lines[] = '+ ' . $a['name'];
		}
		if ( (float) $b['price'] > 0 ) {
			if ( (float) $b['discount'] > 0 ) {
				// translators: %s: loyalty level name.
				$why = implode( ', ', array_filter( array( $b['coupon_code'], $b['loyalty_level'] ? sprintf( __( 'loyalty %s', 'rezervacie' ), $b['loyalty_level'] ) : '' ) ) );
				// translators: 1: discount reason, 2: discount amount.
				$lines[] = $why ? sprintf( __( 'Discount (%1$s): −%2$s', 'rezervacie' ), $why, Settings::money( $b['discount'] ) ) : sprintf( __( 'Discount: −%s', 'rezervacie' ), Settings::money( $b['discount'] ) );
			}
			if ( (float) $b['voucher_amount'] > 0 ) {
				// translators: %s: paid amount.
				$lines[] = sprintf( __( 'Paid with voucher: −%s', 'rezervacie' ), Settings::money( $b['voucher_amount'] ) );
			}
			// translators: %s: total price.
			$lines[] = sprintf( __( 'Price: %s', 'rezervacie' ), Settings::money( Pricing::total( $b ) ) );
			if ( (float) $b['paid'] > 0 ) {
				// translators: 1: amount paid, 2: amount still due.
				$lines[] = sprintf( __( 'Paid: %1$s, remaining: %2$s', 'rezervacie' ), Settings::money( $b['paid'] ), Settings::money( Pricing::due( $b ) ) );
			}
		}
		foreach ( $b['answers_list'] as $a ) {
			$lines[] = $a['label'] . ': ' . $a['value'];
		}
		return implode( "\n", $lines );
	}

	/**
	 * Vráti názov a kontakt prevádzky ako viacriadkový text.
	 *
	 * @return string Text prevádzky.
	 */
	public static function business(): string {
		return trim(
			implode(
				"\n",
				array_filter(
					array(
						Settings::get( 'business_name' ),
						Settings::get( 'business_address' ),
						Settings::get( 'business_phone' ),
						Settings::get( 'business_email' ),
						Settings::get( 'email_footer' ),
					)
				)
			)
		);
	}

	/**
	 * Naformátuje dátum a čas v časovej zóne webu.
	 *
	 * @param string $dt Dátum a čas (Y-m-d H:i:s).
	 * @return string Formátovaný dátum a čas.
	 */
	public static function date( string $dt ): string {
		return wp_date( _x( 'n/j/Y H:i', 'date and time format', 'rezervacie' ), Db::ts( $dt ), Db::tz() );
	}

	/**
	 * Odošle e-mail cez wp_mail s hlavičkami odosielateľa a odpovede.
	 *
	 * @param string|string[] $to          Príjemca alebo príjemcovia.
	 * @param string          $subject     Predmet.
	 * @param string          $body        Telo správy.
	 * @param string[]        $attachments Cesty príloh.
	 * @return bool True, ak wp_mail prijal správu.
	 */
	public static function send( $to, string $subject, string $body, array $attachments = array() ): bool {
		$headers = array();
		$from    = Settings::get( 'email_from' );
		if ( is_email( $from ) ) {
			$headers[] = sprintf( 'From: %s <%s>', wp_specialchars_decode( Settings::get( 'email_from_name' ), ENT_QUOTES ), $from );
		}
		$reply = Settings::get( 'business_email' );
		if ( is_email( $reply ) ) {
			$headers[] = 'Reply-To: ' . $reply;
		}
		$body = apply_filters( 'rezervacie_mail_body', $body, $subject, $to );
		return (bool) wp_mail( $to, $subject, $body, $headers, $attachments );
	}

	/**
	 * Či je čas poslať pripomienku: 0 = ešte nie, 1 = prvú, 2 = druhú (alebo jedinú, ak už nastal aj čas druhej).
	 *
	 * @param array<string,mixed> $b   Rezervácia (start_at, reminder_sent).
	 * @param int                 $now Aktuálny čas (timestamp).
	 * @return int Nová hodnota reminder_sent alebo 0.
	 */
	public static function reminder_due( array $b, int $now ): int {
		$start = Db::ts( (string) $b['start_at'] );
		$sent  = (int) $b['reminder_sent'];
		if ( $start <= $now || $sent >= 2 ) {
			return 0;
		}
		if ( 'days' === Settings::get( 'reminder_mode', 'hours' ) ) {
			$time  = preg_match( '/^([01]?\d|2[0-3])[:.]([0-5]\d)$/', trim( (string) Settings::get( 'reminder_time', '08:00' ) ), $m ) ? sprintf( '%02d:%02d', $m[1], $m[2] ) : '08:00';
			$first = Db::dt( substr( (string) $b['start_at'], 0, 10 ) . ' ' . $time . ':00' )->modify( '-' . max( 0, (int) Settings::get( 'reminder_days', 1 ) ) . ' days' )->getTimestamp();
		} else {
			$first = $start - max( 1, (int) Settings::get( 'reminder_hours', 24 ) ) * HOUR_IN_SECONDS;
		}
		$second = Settings::get( 'reminder2' ) ? $start - max( 1, (int) Settings::get( 'reminder2_hours', 2 ) ) * HOUR_IN_SECONDS : null;
		if ( null !== $second && $second > $first && $now >= $second ) {
			return 2;
		}
		return ( 0 === $sent && $now >= $first ) ? 1 : 0;
	}

	/**
	 * Pripomienky a údržba – volá cron každých 15 minút.
	 */
	public static function cron(): void {
		global $wpdb;
		if ( Settings::get( 'reminder' ) ) {
			$now  = time();
			$span = max( (int) Settings::get( 'reminder_hours', 24 ), ( (int) Settings::get( 'reminder_days', 1 ) + 1 ) * 24, (int) Settings::get( 'reminder2_hours', 2 ) );
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, start_at, created_at, reminder_sent FROM %i WHERE status IN ('confirmed','pending') AND reminder_sent < 2 AND start_at > %s AND start_at <= %s ORDER BY start_at ASC LIMIT 200",
					Db::t( 'bookings' ),
					Db::fmt( $now ),
					Db::fmt( $now + $span * HOUR_IN_SECONDS )
				),
				ARRAY_A
			);
			foreach ( $rows as $r ) {
				$step = self::reminder_due( $r, $now );
				if ( ! $step ) {
					continue;
				}
				$wpdb->update( Db::t( 'bookings' ), array( 'reminder_sent' => $step ), array( 'id' => (int) $r['id'] ) );
				$b = Booking::get( (int) $r['id'] );
				// Nepripomínať rezervácie vytvorené tesne pred termínom.
				if ( $b && Db::ts( $b['created_at'] ) < $now - HOUR_IN_SECONDS ) {
					self::booking( $b, 'reminder' );
				}
			}
		}
		Waitlist::cleanup();
		Payments::cron();
		Vouchers::cron();
		Ratings::cron();
		// Rozšírenia sa napájajú priamo na akciu 'rzv_cron' (nevolať ju odtiaľto – rekurzia).
	}

	/**
	 * Vytvorí dočasný súbor .ics s termínom rezervácie.
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 * @return string Cesta k vytvorenému súboru.
	 */
	private static function ics( array $b ): string {
		$fmt  = fn( $s ) => gmdate( 'Ymd\THis\Z', Db::ts( $s ) );
		$esc  = fn( $s ) => str_replace( array( '\\', ';', ',', "\n" ), array( '\\\\', '\\;', '\\,', "\\n" ), (string) $s );
		$ics  = implode(
			"\r\n",
			array(
				'BEGIN:VCALENDAR',
				'VERSION:2.0',
				'PRODID:-//Rezervacie//WP//SK',
				'METHOD:PUBLISH',
				'BEGIN:VEVENT',
				'UID:rzv-' . $b['id'] . '@' . wp_parse_url( home_url(), PHP_URL_HOST ),
				'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ),
				'DTSTART:' . $fmt( $b['start_at'] ),
				'DTEND:' . $fmt( $b['end_at'] ),
				'SUMMARY:' . $esc( $b['service_name'] . ' – ' . Settings::get( 'business_name' ) ),
				'LOCATION:' . $esc( Settings::get( 'business_address' ) ),
				'DESCRIPTION:' . $esc( self::detail( $b ) ),
				'END:VEVENT',
				'END:VCALENDAR',
				'',
			)
		);
		$file = trailingslashit( get_temp_dir() ) . 'rezervacia-' . $b['id'] . '.ics';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- krátkodobý dočasný súbor prílohy v systémovom temp adresári, WP_Filesystem tu nie je vhodný.
		file_put_contents( $file, $ics );
		return $file;
	}
}
