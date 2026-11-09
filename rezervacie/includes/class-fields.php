<?php
/**
 * Doplňujúce otázky vo formulári rezervácie.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Doplňujúce otázky vo formulári (otvorené: text/textarea, výberové: select/radio/checkbox).
 */
class Fields {

	const TYPES = array(
		'text'     => 'Krátky text',
		'textarea' => 'Dlhý text',
		'select'   => 'Výber z možností',
		'radio'    => 'Jedna možnosť (prepínač)',
		'checkbox' => 'Viac možností (zaškrtávacie)',
		'yesno'    => 'Áno / Nie',
	);

	/**
	 * Aktívne otázky, ktoré sa zobrazia pri danej službe (všeobecné + priradené).
	 *
	 * @param int $service_id ID služby.
	 * @return array<int,array<string,mixed>> Zoznam otázok vo verejnom tvare.
	 */
	public static function for_service( int $service_id ): array {
		$linked = Db::pivot( 'service_field', 'service_id', $service_id, 'field_id' );
		$out    = array();
		foreach ( Db::all( 'fields', 'active = 1' ) as $f ) {
			if ( $f['all_services'] || in_array( (int) $f['id'], $linked, true ) ) {
				$out[] = self::public( $f );
			}
		}
		return $out;
	}

	/**
	 * Prevedie riadok otázky na tvar pre formulár (id, popis, typ, povinnosť, zoznam možností).
	 *
	 * @param array<string,mixed> $f Riadok otázky z databázy.
	 * @return array<string,mixed> Verejný tvar otázky.
	 */
	public static function public( array $f ): array {
		return array(
			'id'       => (int) $f['id'],
			'label'    => $f['label'],
			'type'     => $f['type'],
			'required' => (bool) $f['required'],
			'options'  => array_values( array_filter( array_map( 'trim', preg_split( '/\r?\n/', (string) $f['options'] ) ) ) ),
		);
	}

	/**
	 * Overí a vyčistí odpovede zákazníka na otázky služby.
	 *
	 * @param int                 $service_id ID služby.
	 * @param array<string,mixed> $answers    Odpovede podľa ID otázky.
	 * @param bool                $admin      Admin môže vynechať povinné otázky.
	 * @return array<int,array<string,mixed>>|\WP_Error Zoznam [{id,label,value}] alebo chyba.
	 */
	public static function validate( int $service_id, array $answers, bool $admin ) {
		$out = array();
		foreach ( self::for_service( $service_id ) as $f ) {
			$raw = $answers[ $f['id'] ] ?? $answers[ (string) $f['id'] ] ?? '';
			if ( 'checkbox' === $f['type'] ) {
				$val   = array_values( array_intersect( array_map( 'sanitize_text_field', (array) $raw ), $f['options'] ) );
				$empty = ! $val;
				$val   = implode( ', ', $val );
			} else {
				$val = 'textarea' === $f['type'] ? sanitize_textarea_field( (string) $raw ) : sanitize_text_field( (string) $raw );
				if ( in_array( $f['type'], array( 'select', 'radio' ), true ) && '' !== $val && ! in_array( $val, $f['options'], true ) ) {
					$val = '';
				}
				if ( 'yesno' === $f['type'] && '' !== $val ) {
					$val = '1' === $val || 'Áno' === $val ? 'Áno' : 'Nie';
				}
				$empty = '' === $val;
			}
			if ( $f['required'] && $empty && ! $admin ) {
				return new \WP_Error( 'rzv_input', sprintf( 'Vyplňte prosím: %s', $f['label'] ) );
			}
			if ( ! $empty ) {
				$out[] = array(
					'id'    => $f['id'],
					'label' => $f['label'],
					'value' => $val,
				);
			}
		}
		return $out;
	}
}
