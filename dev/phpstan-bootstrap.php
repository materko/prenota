<?php
/**
 * Konštanty pluginu pre PHPStan (v behu ich definuje rezervacie.php).
 *
 * @package Rezervacie
 */

define( 'REZERVACIE_VERSION', '0.0.0' );
define( 'REZERVACIE_DB_VERSION', 0 );
define( 'REZERVACIE_FILE', __FILE__ );
define( 'REZERVACIE_DIR', __DIR__ . '/' );
define( 'REZERVACIE_URL', 'http://example.test/' );

// API pluginu BS Cenník (nepovinná závislosť, v behu sa overuje cez function_exists()).
if ( ! function_exists( 'bs_cennik_get_tree' ) ) {
	/**
	 * Strom cenníka.
	 *
	 * @return array{kategorie:array<int,array<string,mixed>>}
	 */
	function bs_cennik_get_tree(): array {
		return array( 'kategorie' => array() );
	}

	/**
	 * Čiastočná zmena riadkov cenníka.
	 *
	 * @param array<int,array<string,mixed>> $zmeny    Zmeny podľa ID riadku.
	 * @param string                         $poznamka Poznámka do histórie.
	 * @return int
	 */
	function bs_cennik_update_items( array $zmeny, $poznamka = '' ): int { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- len podpis pre PHPStan.
		return 0;
	}

	/**
	 * Pridanie riadku do cenníka.
	 *
	 * @param string              $typ      Typ skupiny: k alebo p.
	 * @param int                 $id       ID kategórie / podkategórie.
	 * @param array<string,mixed> $data     Údaje riadku.
	 * @param string              $poznamka Poznámka do histórie.
	 * @return int
	 */
	function bs_cennik_add_item( $typ, $id, array $data, $poznamka = '' ): int { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- len podpis pre PHPStan.
		return 0;
	}
}
