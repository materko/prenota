<?php
/**
 * Administrácia: pripojenia na externé kalendáre a odbery .ics – kontajner obrazovky admin-ui a návrat z Google.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Admin;

use Rezervacie\Sync\Google;
use Rezervacie\Sync\Manager;

defined( 'ABSPATH' ) || exit;

/**
 * Stránka „Synchronizácia kalendárov“ a návrat z prihlásenia Google.
 *
 * Zoznam, formulár a akcie formulárov obsluhuje admin-ui/sync.js nad REST jadra (/admin/sync…).
 * Návrat z Google ostal koncovým bodom admin-post, lebo jeho adresu správca zadá v Google Cloud Console.
 */
class Calendars {

	const PAGE = 'rzv-sync';
	const CAP  = 'manage_options';

	/**
	 * Pripojí stránku do menu a zaregistruje návrat z Google.
	 */
	public static function init(): void {
		add_action( 'rezervacie_admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_rezervacie_google_oauth', array( self::class, 'handle_google_oauth' ) );
	}

	/**
	 * Pridá položku menu.
	 *
	 * @param string $parent_slug Slug hlavnej položky pluginu.
	 */
	public static function menu( string $parent_slug ): void {
		$title = __( 'Calendar sync', 'rezervacie' );
		$hook  = add_submenu_page( $parent_slug, $title, $title, self::CAP, self::PAGE, array( self::class, 'render' ) );
		add_action( 'load-' . $hook, Lists::loader( self::PAGE ) );
	}

	/**
	 * Vypíše kontajner stránky (GET /admin/sync a /admin/sync/form).
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		echo '<div class="wrap" id="rzv-sync"></div>';
	}

	/**
	 * Návrat z Google: overí state, vymení kód za tokeny a vytvorí pripojenie.
	 */
	public static function handle_google_oauth(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'rezervacie' ), '', array( 'response' => 403 ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- návrat z Google; proti CSRF chráni jednorazový parameter state.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$key      = 'rzv_gstate_' . get_current_user_id();
		$expected = (string) get_transient( $key );
		delete_transient( $key );
		if ( '' === $expected || ! hash_equals( $expected, $state ) ) {
			self::back( 'error', __( 'The Google sign-in expired or is invalid – try again.', 'rezervacie' ) );
		}
		if ( '' !== $error || '' === $code ) {
			self::back(
				'error',
				'' !== $error
					/* translators: %s: error code returned by Google. */
					? sprintf( __( 'Google did not grant access (%s).', 'rezervacie' ), $error )
					: __( 'Google did not grant access.', 'rezervacie' )
			);
		}
		try {
			$config = Google::exchange( $code );
		} catch ( \RuntimeException $e ) {
			self::back( 'error', $e->getMessage() );
		}
		$id = Manager::save(
			0,
			array(
				'name'         => __( 'Google Calendar', 'rezervacie' ),
				'provider'     => 'google',
				'worker_id'    => 0,
				'do_push'      => true,
				'do_pull'      => true,
				'pull_changes' => true,
				'details'      => true,
				'active'       => false,
				'config'       => $config,
			)
		);
		self::back( 'ok', __( 'The Google account is connected. Choose a calendar, set the sync direction, and enable the connection.', 'rezervacie' ), $id );
	}

	/**
	 * Uloží správu pre správcu a presmeruje späť na stránku synchronizácie.
	 *
	 * @param string $type     Typ správy: ok alebo error.
	 * @param string $text     Text správy.
	 * @param int    $edit     ID pripojenia, ktorého formulár sa má otvoriť (0 = zoznam).
	 * @param string $provider Typ nového pripojenia, ak sa má otvoriť prázdny formulár.
	 * @return never
	 */
	private static function back( string $type, string $text, int $edit = 0, string $provider = '' ) {
		set_transient( 'rzv_sync_msg_' . get_current_user_id(), array( $type, $text ), MINUTE_IN_SECONDS );
		$url = admin_url( 'admin.php?page=' . self::PAGE );
		if ( $edit || '' !== $provider ) {
			$url = add_query_arg(
				array(
					'edit'     => $edit,
					'provider' => $provider,
				),
				$url
			);
		}
		wp_safe_redirect( $url );
		exit;
	}
}
