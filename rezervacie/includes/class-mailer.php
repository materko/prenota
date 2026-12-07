<?php
/**
 * Odosielanie e-mailov (rezervácie, poukážky, čakacia listina, pripomienky) – fasáda nad Prenota\Core\Domain\Mailer.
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
		return self::core()->placeholders();
	}

	/**
	 * Odošle zákazníkovi e-mail o rezervácii podľa šablóny (typy: pending, confirmed, cancelled, changed, reminder).
	 *
	 * @param array<string,mixed> $b    Riadok rezervácie.
	 * @param string              $type Typ e-mailu.
	 * @return bool True, ak bol e-mail odoslaný.
	 */
	public static function booking( array $b, string $type ): bool {
		return self::core()->booking( $b, $type );
	}

	/**
	 * Oznámi administrátorovi novú rezerváciu.
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 */
	public static function admin_new( array $b ): void {
		self::core()->adminNew( $b );
	}

	/**
	 * Oznámi administrátorovi zrušenie rezervácie zákazníkom.
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 */
	public static function admin_cancelled( array $b ): void {
		self::core()->adminCancelled( $b );
	}

	/**
	 * Odošle administrátorovi textový e-mail, ak sú upozornenia zapnuté.
	 *
	 * @param string $subject Predmet e-mailu.
	 * @param string $body    Telo e-mailu.
	 */
	public static function admin_text( string $subject, string $body ): void {
		self::core()->adminText( $subject, $body );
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
		self::core()->waitlist( $c, $svc, $date, $times );
	}

	/**
	 * Zostaví hodnoty zástupných symbolov pre rezerváciu.
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 * @return array<string,string> Mapa symbol => hodnota.
	 */
	public static function vars( array $b ): array {
		return self::core()->vars( $b );
	}

	/**
	 * Odošle kupujúcemu e-mail s objednávkou poukážky a platobnými údajmi.
	 *
	 * @param array<string,mixed> $v Riadok poukážky.
	 */
	public static function voucher_order( array $v ): void {
		self::core()->voucherOrder( $v );
	}

	/**
	 * Odošle kupujúcemu e-mail s uhradenou poukážkou.
	 *
	 * @param array<string,mixed> $v Riadok poukážky.
	 */
	public static function voucher( array $v ): void {
		self::core()->voucher( $v );
	}

	/**
	 * Zostaví textové zhrnutie rezervácie.
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 * @return string Viacriadkový text.
	 */
	public static function detail( array $b ): string {
		return self::core()->detail( $b );
	}

	/**
	 * Vráti názov a kontakt prevádzky ako viacriadkový text.
	 *
	 * @return string Text prevádzky.
	 */
	public static function business(): string {
		return self::core()->business();
	}

	/**
	 * Naformátuje dátum a čas v časovej zóne webu.
	 *
	 * @param string $dt Dátum a čas (Y-m-d H:i:s).
	 * @return string Formátovaný dátum a čas.
	 */
	public static function date( string $dt ): string {
		return self::core()->date( $dt );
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
		return self::core()->send( $to, $subject, $body, $attachments );
	}

	/**
	 * Či je čas poslať pripomienku: 0 = ešte nie, 1 = prvú, 2 = druhú (alebo jedinú, ak už nastal aj čas druhej).
	 *
	 * @param array<string,mixed> $b   Rezervácia (start_at, reminder_sent).
	 * @param int                 $now Aktuálny čas (timestamp).
	 * @return int Nová hodnota reminder_sent alebo 0.
	 */
	public static function reminder_due( array $b, int $now ): int {
		return self::core()->reminderDue( $b, $now );
	}

	/**
	 * Pripomienky a údržba – volá cron každých 15 minút.
	 */
	public static function cron(): void {
		self::core()->cron();
	}

	/**
	 * Doména e-mailov v jadre.
	 */
	private static function core(): \Prenota\Core\Domain\Mailer {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Domain\Mailer::class );
	}
}
