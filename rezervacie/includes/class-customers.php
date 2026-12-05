<?php
/**
 * Zákazníci – validácia vstupu, vyhľadanie, uloženie a štatistiky.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Správa zákazníkov rezervačného systému.
 */
class Customers {

	/**
	 * Overí údaje zákazníka. Admin môže zadať existujúce customer_id.
	 *
	 * @param array<string,mixed> $d     Vstupné údaje (first_name, last_name, email, phone, marketing, customer_id).
	 * @param bool                $admin Či ide o administrátora (mäkšie požiadavky).
	 * @return array<string,mixed>|\WP_Error Vyčistené údaje zákazníka (s `id` ak už existuje) alebo chyba.
	 */
	public static function validate( array $d, bool $admin ) {
		if ( $admin && ! empty( $d['customer_id'] ) ) {
			$c = Db::row( 'customers', (int) $d['customer_id'] );
			return $c ?: new \WP_Error( 'rzv_input', __( 'Customer does not exist.', 'rezervacie' ) );
		}
		$c = array(
			'first_name' => sanitize_text_field( $d['first_name'] ?? '' ),
			'last_name'  => sanitize_text_field( $d['last_name'] ?? '' ),
			'email'      => sanitize_email( $d['email'] ?? '' ),
			'phone'      => self::phone( $d['phone'] ?? '' ),
			'marketing'  => ! empty( $d['marketing'] ) ? 1 : 0,
		);
		if ( '' === $c['first_name'] || ( '' === $c['last_name'] && ! $admin ) ) {
			return new \WP_Error( 'rzv_input', __( 'Enter your first and last name.', 'rezervacie' ) );
		}
		if ( ! $admin ) {
			if ( ! is_email( $c['email'] ) ) {
				return new \WP_Error( 'rzv_input', __( 'Enter a valid email address.', 'rezervacie' ) );
			}
			if ( Settings::get( 'require_phone' ) && strlen( preg_replace( '/\D/', '', $c['phone'] ) ) < 9 ) {
				return new \WP_Error( 'rzv_input', __( 'Enter a valid phone number.', 'rezervacie' ) );
			}
		}
		$existing = self::find( $c['email'], $c['phone'] );
		if ( $existing ) {
			$c['id']      = (int) $existing['id'];
			$c['blocked'] = (int) $existing['blocked'];
		}
		return $c;
	}

	/**
	 * Nájde zákazníka podľa e-mailu, a ak e-mail chýba, podľa telefónu.
	 *
	 * @param string $email E-mail zákazníka.
	 * @param string $phone Telefónne číslo zákazníka.
	 * @return array<string,mixed>|null Riadok zákazníka alebo null.
	 */
	public static function find( string $email, string $phone ): ?array {
		global $wpdb;
		$t = Db::t( 'customers' );
		if ( $email ) {
			$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s ORDER BY id LIMIT 1', $t, $email ), ARRAY_A );
			if ( $r ) {
				return $r;
			}
		}
		if ( $phone && ! $email ) {
			$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE phone = %s ORDER BY id LIMIT 1', $t, $phone ), ARRAY_A );
			if ( $r ) {
				return $r;
			}
		}
		return null;
	}

	/**
	 * Vloží alebo aktualizuje zákazníka, vráti ID.
	 *
	 * @param array<string,mixed> $c Údaje zákazníka (výstup validate()).
	 * @return int ID zákazníka.
	 */
	public static function upsert( array $c ): int {
		global $wpdb;
		$t    = Db::t( 'customers' );
		$data = array_intersect_key( $c, array_flip( array( 'first_name', 'last_name', 'email', 'phone' ) ) );
		// Jazyk e-mailov: pri rezervácii zákazníkom jazyk formulára, pri zápise v administrácii jazyk webu (len pri novom zákazníkovi).
		$public = ! current_user_can( 'rzv_manage' ) && ! Access::is_worker();
		if ( $public ) {
			$data['locale'] = I18n::current();
		}
		if ( ! empty( $c['id'] ) ) {
			$data = array_filter( $data, fn( $v ) => '' !== $v );
			if ( ! empty( $c['marketing'] ) ) {
				$data['marketing'] = 1;
				// Dátum udelenia súhlasu sa zapíše len pri prvom udelení.
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET marketing_at = %s WHERE id = %d AND ( marketing = 0 OR marketing_at IS NULL )', $t, Db::now(), (int) $c['id'] ) );
			}
			if ( $data ) {
				$wpdb->update( $t, $data, array( 'id' => (int) $c['id'] ) );
			}
			return (int) $c['id'];
		}
		$data['locale']   ??= get_locale();
		$data['marketing']  = (int) ( $c['marketing'] ?? 0 );
		$data['created_at'] = Db::now();
		if ( $data['marketing'] ) {
			$data['marketing_at'] = Db::now();
		}
		if ( is_user_logged_in() && ! current_user_can( 'rzv_manage' ) ) {
			$data['user_id'] = get_current_user_id();
		}
		$wpdb->insert( $t, $data );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Normalizuje telefónne číslo na medzinárodný formát (slovenské 0xxx → +421xxx).
	 *
	 * @param string $p Zadané telefónne číslo.
	 * @return string Normalizované číslo.
	 */
	public static function phone( string $p ): string {
		$p = preg_replace( '/[^\d+]/', '', $p );
		if ( str_starts_with( $p, '00' ) ) {
			$p = '+' . substr( $p, 2 );
		} elseif ( str_starts_with( $p, '0' ) && 10 === strlen( $p ) ) {
			$p = '+421' . substr( $p, 1 );
		}
		return $p;
	}

	/**
	 * Štatistiky zákazníka: počet rezervácií podľa stavu, tržby a posledná návšteva.
	 *
	 * @param int $id ID zákazníka.
	 * @return array<string,mixed> Riadok so súčtami (total, completed, no_show, cancelled, revenue, last_visit).
	 */
	public static function stats( int $id ): array {
		global $wpdb;
		$t = Db::t( 'bookings' );
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS total,
                SUM(status = 'completed') AS completed,
                SUM(status = 'no_show') AS no_show,
                SUM(status = 'cancelled') AS cancelled,
                SUM(CASE WHEN status IN ('completed','confirmed') THEN price - discount ELSE 0 END) AS revenue,
                MAX(start_at) AS last_visit
             FROM %i WHERE customer_id = %d",
				$t,
				$id
			),
			ARRAY_A
		) ?: array();
	}
}
