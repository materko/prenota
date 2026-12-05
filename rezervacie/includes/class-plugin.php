<?php
/**
 * Hlavná trieda pluginu – registrácia hookov.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Jediná inštancia pluginu, ktorá pripája hooky REST, cronu, frontendu a administrácie.
 */
final class Plugin {

	/**
	 * Jediná inštancia pluginu.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Vráti (a pri prvom volaní vytvorí) jedinú inštanciu pluginu.
	 *
	 * @return self Inštancia pluginu.
	 */
	public static function instance(): self {
		return self::$instance ??= new self();
	}

	/**
	 * Pripojí hooky pluginu a spustí akciu rezervacie_loaded.
	 */
	private function __construct() {
		add_action( 'rest_api_init', array( Rest::class, 'register' ) );
		add_action( 'rzv_cron', array( Mailer::class, 'cron' ) );
		add_action( 'init', array( Frontend::class, 'init' ) );
		add_action( 'change_locale', array( Settings::class, 'flush' ) );
		add_action( 'init', array( Ratings::class, 'init' ) );
		Sync\Manager::init();
		Cennik::init();
		Consents::init();
		Embed::init();
		if ( is_admin() ) {
			Admin\Admin::init();
			Admin\Calendars::init();
			Admin\Catalog::init();
		}
		do_action( 'rezervacie_loaded' );
	}
}
