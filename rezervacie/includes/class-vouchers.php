<?php
/**
 * Darčekové poukážky a permanentky.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Darčekové poukážky a permanentky.
 *  value   – hodnotová poukážka (zostatok v €, dá sa čerpať po častiach)
 *  service – poukážka na konkrétnu službu (1 vstup)
 *  pass    – permanentka (N vstupov na službu)
 */
class Vouchers {

	/**
	 * Popisy hodnôt (KINDS) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function kinds(): array {
		return self::core()->kinds();
	}
	/**
	 * Popisy hodnôt (STATUSES) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function statuses(): array {
		return self::core()->statuses();
	}

	/**
	 * Nájde poukážku podľa kódu.
	 *
	 * @param string $code Kód poukážky (aj neformátovaný).
	 * @return array<string,mixed>|null Riadok poukážky alebo null.
	 */
	public static function find( string $code ): ?array {
		return self::core()->find( $code );
	}

	/**
	 * Nájde poukážku podľa verejného tokenu.
	 *
	 * @param string $token Token poukážky.
	 * @return array<string,mixed>|null Riadok poukážky alebo null.
	 */
	public static function by_token( string $token ): ?array {
		return self::core()->byToken( $token );
	}

	/**
	 * Koľko pokryje poukážka z rezervácie.
	 *
	 * @param array<string,mixed> $v             Riadok poukážky.
	 * @param int                 $service_id    ID služby rezervácie.
	 * @param float               $service_price Cena služby.
	 * @param float               $remaining     Zostávajúca suma na úhradu.
	 * @return array<string,mixed>|\WP_Error Pole ['amount' => float, 'entries' => int] alebo chyba.
	 */
	public static function check_for_booking( array $v, int $service_id, float $service_price, float $remaining ) {
		return Bridge\Errors::call( fn() => self::core()->checkForBooking( $v, $service_id, $service_price, $remaining ) );
	}

	/**
	 * Zaznamená čerpanie poukážky a upraví zostatok a vstupy.
	 *
	 * @param int      $voucher_id ID poukážky.
	 * @param int|null $booking_id ID rezervácie alebo null.
	 * @param float    $amount     Čerpaná suma.
	 * @param int      $entries    Počet čerpaných vstupov.
	 * @param string   $note       Poznámka.
	 */
	public static function redeem( int $voucher_id, ?int $booking_id, float $amount, int $entries, string $note = '' ): void {
		self::core()->redeem( $voucher_id, $booking_id, $amount, $entries, $note );
	}

	/**
	 * Vráti čerpanie pri zrušení rezervácie.
	 *
	 * @param int $booking_id ID rezervácie.
	 */
	public static function refund_booking( int $booking_id ): void {
		self::core()->refundBooking( $booking_id );
	}

	/**
	 * Objednávka poukážky zákazníkom (stav nezaplatená).
	 *
	 * @param array<string,mixed> $d Údaje: type_id, buyer_name, buyer_email, buyer_phone, recipient, message, coupon.
	 * @return array<string,mixed>|\WP_Error Riadok poukážky alebo chyba.
	 */
	public static function order( array $d ) {
		return Bridge\Errors::call( fn() => self::core()->order( $d ) );
	}

	/**
	 * Vytvorí poukážku podľa typu poukážky a doplnkových údajov.
	 *
	 * @param array<string,mixed> $type  Riadok typu poukážky.
	 * @param array<string,mixed> $extra Údaje, ktoré prepíšu predvolené hodnoty.
	 * @return array<string,mixed> Riadok vytvorenej poukážky.
	 */
	public static function create_from_type( array $type, array $extra ): array {
		return self::core()->createFromType( $type, $extra );
	}

	/**
	 * Aktivuje poukážku (nastaví platnosť) a voliteľne ju odošle e-mailom.
	 *
	 * @param int  $id   ID poukážky.
	 * @param bool $send Či odoslať e-mail kupujúcemu.
	 * @return array<string,mixed>|null Aktuálny riadok poukážky.
	 */
	public static function activate( int $id, bool $send = true ): ?array {
		return self::core()->activate( $id, $send );
	}

	/**
	 * Načíta poukážku podľa ID.
	 *
	 * @param int $id ID poukážky.
	 * @return array<string,mixed>|null Riadok poukážky alebo null.
	 */
	public static function get( int $id ): ?array {
		return self::core()->get( $id );
	}

	/**
	 * Vygeneruje unikátny kód poukážky.
	 *
	 * @return string Kód v tvare PREDPONA-XXXX-XXXX.
	 */
	public static function generate_code(): string {
		return self::core()->generateCode();
	}

	/**
	 * Vráti verejnú URL poukážky.
	 *
	 * @param array<string,mixed> $v Riadok poukážky.
	 * @return string URL s tokenom poukážky.
	 */
	public static function url( array $v ): string {
		return self::core()->url( $v );
	}

	/**
	 * Vráti popis hodnoty poukážky (suma, služba alebo počet vstupov).
	 *
	 * @param array<string,mixed> $v Riadok poukážky.
	 * @return string Popis hodnoty.
	 */
	public static function value_label( array $v ): string {
		return self::core()->valueLabel( $v );
	}

	/**
	 * Vráti popis zostávajúcej hodnoty alebo počtu vstupov.
	 *
	 * @param array<string,mixed> $v Riadok poukážky.
	 * @return string Popis zostatku.
	 */
	public static function remaining_label( array $v ): string {
		return self::core()->remainingLabel( $v );
	}

	/**
	 * Zistí, či existuje aspoň jedna aktívna poukážka.
	 *
	 * @return bool True, ak existuje aktívna poukážka.
	 */
	public static function has_active(): bool {
		return self::core()->hasActive();
	}

	/**
	 * Naformátuje dátum (bez času) alebo vráti pomlčku, ak je prázdny.
	 *
	 * @param string|null $d Dátum (Y-m-d).
	 * @return string Formátovaný dátum.
	 */
	public static function date( ?string $d ): string {
		return self::core()->date( $d );
	}

	/**
	 * Zruší nezaplatené objednávky staršie ako voucher_pay_days a expiruje staré poukážky.
	 */
	public static function cron(): void {
		self::core()->cron();
	}

	/**
	 * Vypíše samostatnú stránku s poukážkou na tlač (?rzv_voucher=token).
	 *
	 * @param array<string,mixed> $v Riadok poukážky.
	 */
	public static function render_print( array $v ): void {
		$s      = Settings::all();
		$type   = $v['type_id'] ? Db::row( 'voucher_types', (int) $v['type_id'] ) : null;
		$color  = $type['color'] ?? '' ?: $s['color_primary'];
		$image  = $type['image'] ?? '';
		$active = 'active' === $v['status'];
		$pay    = null;
		if ( 'unpaid' === $v['status'] ) {
			$pay = Payments::pending_for_voucher( (int) $v['id'] );
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		?><!doctype html>
<html lang="<?php echo esc_attr( str_replace( '_', '-', I18n::current() ) ); ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
		<?php /* translators: 1: voucher code, 2: business name. */ ?>
<title><?php echo esc_html( sprintf( __( 'Voucher %1$s – %2$s', 'rezervacie' ), $v['code'], $s['business_name'] ) ); ?></title>
<style>
:root{--c:<?php echo esc_attr( $color ); ?>}
*{box-sizing:border-box}body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#f3f3f3;color:#222;padding:24px 16px}
.card{max-width:720px;margin:0 auto;background:#fff;border-radius:16px;overflow:hidden;box-shadow:0 8px 30px rgba(0,0,0,.12)}
.top{background:var(--c);color:#fff;padding:28px 32px;position:relative}
.top h1{margin:0;font-size:30px;letter-spacing:.5px}.top p{margin:6px 0 0;opacity:.9}
.img{width:100%;max-height:260px;object-fit:cover;display:block}
.body{padding:28px 32px;display:grid;gap:14px}
.value{font-size:34px;font-weight:800;color:var(--c)}
.code{font-family:ui-monospace,Consolas,monospace;font-size:26px;letter-spacing:2px;border:2px dashed var(--c);padding:10px 16px;border-radius:10px;display:inline-block}
.msg{font-style:italic;background:#faf7f8;border-left:4px solid var(--c);padding:10px 14px;white-space:pre-line}
.meta{display:grid;grid-template-columns:auto 1fr;gap:4px 16px;font-size:15px}.meta dt{color:#777}.meta dd{margin:0}
.foot{padding:16px 32px;background:#fafafa;font-size:13px;color:#666;white-space:pre-line}
.btn{display:inline-block;margin:20px auto 0;padding:12px 22px;border-radius:8px;border:0;background:var(--c);color:#fff;font-size:16px;cursor:pointer}
.center{text-align:center}.warn{background:#fff3cd;color:#7a5b00;padding:12px 16px;border-radius:8px}
.pay{max-width:720px;margin:20px auto 0;background:#fff;border-radius:12px;padding:20px 24px}
@media print{body{background:#fff;padding:0}.card{box-shadow:none}.noprint{display:none}}
</style></head><body>
		<?php if ( ! $active ) : ?>
<div class="card" style="margin-bottom:16px"><div class="body"><div class="warn">
			<?php
			// translators: %s: voucher status.
			echo esc_html( 'unpaid' === $v['status'] ? __( 'The voucher is awaiting payment. Once the payment is received, it will become active and we will e-mail it to you.', 'rezervacie' ) : sprintf( __( 'The voucher is not active: %s.', 'rezervacie' ), self::statuses()[ $v['status'] ] ?? $v['status'] ) );
			?>
</div></div></div>
<?php endif; ?>
<div class="card">
	<div class="top"><h1><?php esc_html_e( 'Gift voucher', 'rezervacie' ); ?></h1><p><?php echo esc_html( $s['business_name'] ); ?></p></div>
		<?php
		if ( $image ) :
			?>
			<img class="img" src="<?php echo esc_url( $image ); ?>" alt=""><?php endif; ?>
	<div class="body">
		<?php
		if ( $v['recipient'] ) :
			?>
			<div><?php esc_html_e( 'To:', 'rezervacie' ); ?> <strong><?php echo esc_html( $v['recipient'] ); ?></strong></div><?php endif; ?>
	<div><strong><?php echo esc_html( $v['name'] ); ?></strong></div>
	<div class="value"><?php echo esc_html( self::value_label( $v ) ); ?></div>
		<?php
		if ( $v['message'] ) :
			?>
			<div class="msg"><?php echo esc_html( $v['message'] ); ?></div><?php endif; ?>
	<div>
		<?php
		if ( $active ) :
			?>
		<span class="code"><?php echo esc_html( $v['code'] ); ?></span><?php endif; ?></div>
	<dl class="meta">
		<?php
		if ( $active ) :
			?>
			<dt><?php esc_html_e( 'Valid until', 'rezervacie' ); ?></dt><dd><?php echo esc_html( self::date( $v['valid_to'] ) ); ?></dd>
			<?php
			if ( 'service' !== $v['kind'] ) :
				?>
				<dt><?php esc_html_e( 'Remaining', 'rezervacie' ); ?></dt><dd><?php echo esc_html( self::remaining_label( $v ) ); ?></dd>
				<?php
				endif;
endif;
		?>
		<dt><?php esc_html_e( 'Booking', 'rezervacie' ); ?></dt><dd><?php echo esc_html( Settings::booking_url() ); ?></dd>
	</dl>
	</div>
	<div class="foot"><?php echo esc_html( trim( $s['voucher_terms'] . "\n" . Mailer::business() ) ); ?></div>
</div>
		<?php if ( $pay ) : ?>
<div class="pay noprint" id="rzv-pay" data-qr="<?php echo esc_attr( $pay['qr'] ?? '' ); ?>">
			<?php /* translators: %s: payment amount. */ ?>
	<h2 style="margin-top:0"><?php echo esc_html( sprintf( __( 'Payment %s', 'rezervacie' ), Settings::money( $pay['amount'] ) ) ); ?></h2>
			<?php
			if ( ! empty( $pay['online_url'] ) ) :
				?>
				<p><a class="btn" href="<?php echo esc_url( $pay['online_url'] ); ?>"><?php esc_html_e( 'Pay by card online', 'rezervacie' ); ?></a></p><?php endif; ?>
			<?php if ( ! empty( $pay['qr'] ) ) : ?>
	<p><?php esc_html_e( 'By bank transfer / QR payment:', 'rezervacie' ); ?><br>IBAN: <strong><?php echo esc_html( $pay['iban'] ); ?></strong><br><?php esc_html_e( 'Variable symbol:', 'rezervacie' ); ?> <strong><?php echo esc_html( $pay['vs'] ); ?></strong></p>
	<div id="rzv-qr" style="width:220px"></div>
	<?php // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- samostatná tlačová stránka mimo šablóny témy, wp_enqueue_script tu nie je k dispozícii. ?>
	<script src="<?php echo esc_url( REZERVACIE_URL . 'assets/vendor/qrcode.js?ver=' . REZERVACIE_VERSION ); ?>"></script>
	<script>(function(){var q=qrcode(0,'M');q.addData(document.getElementById('rzv-pay').getAttribute('data-qr'));q.make();document.getElementById('rzv-qr').innerHTML=q.createSvgTag({cellSize:4,margin:2,scalable:true});})();</script>
	<?php endif; ?>
</div>
<?php endif; ?>
		<?php
		if ( $active ) :
			?>
			<div class="center noprint"><button class="btn" onclick="window.print()"><?php esc_html_e( 'Print / save as PDF', 'rezervacie' ); ?></button></div><?php endif; ?>
</body></html>
		<?php
	}

	/**
	 * Doména poukážok v jadre.
	 */
	private static function core(): \Prenota\Core\Domain\Vouchers {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Domain\Vouchers::class );
	}
}
