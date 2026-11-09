<?php
/**
 * Administrácia: pripojenia na externé kalendáre a odbery .ics.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Admin;

use Rezervacie\Db;
use Rezervacie\Sync\Caldav;
use Rezervacie\Sync\Google;
use Rezervacie\Sync\Manager;
use Rezervacie\Sync\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * Stránka „Synchronizácia kalendárov“ a jej formulárové akcie.
 */
class Calendars {

	const PAGE = 'rzv-sync';
	const CAP  = 'manage_options';

	/**
	 * Pripojí stránku do menu a zaregistruje akcie formulárov.
	 */
	public static function init(): void {
		add_action( 'rezervacie_admin_menu', array( self::class, 'menu' ) );
		foreach ( array( 'save', 'delete', 'now', 'google_app', 'google_connect' ) as $action ) {
			add_action( 'admin_post_rezervacie_sync_' . $action, array( self::class, 'handle_' . $action ) );
		}
		add_action( 'admin_post_rezervacie_google_oauth', array( self::class, 'handle_google_oauth' ) );
	}

	/**
	 * Pridá položku menu.
	 *
	 * @param string $parent_slug Slug hlavnej položky pluginu.
	 */
	public static function menu( string $parent_slug ): void {
		add_submenu_page( $parent_slug, 'Synchronizácia kalendárov', 'Synchronizácia kalendárov', self::CAP, self::PAGE, array( self::class, 'render' ) );
	}

	/**
	 * Vykreslí zoznam pripojení alebo formulár pripojenia.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		echo '<div class="wrap"><h1>Synchronizácia kalendárov</h1>';
		$msg = get_transient( 'rzv_sync_msg_' . get_current_user_id() );
		if ( is_array( $msg ) ) {
			delete_transient( 'rzv_sync_msg_' . get_current_user_id() );
			printf( '<div class="notice notice-%s"><p>%s</p></div>', 'error' === $msg[0] ? 'error' : 'success', esc_html( (string) $msg[1] ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- len výber zobrazenia, žiadna zmena stavu.
		$edit     = isset( $_GET['edit'] ) ? absint( wp_unslash( $_GET['edit'] ) ) : null;
		$provider = isset( $_GET['provider'] ) ? sanitize_key( wp_unslash( $_GET['provider'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( null !== $edit ) {
			$cal = $edit ? Manager::get( $edit ) : null;
			if ( $cal || in_array( $provider, array( 'caldav', 'ics' ), true ) ) {
				self::render_form( $cal, $cal ? (string) $cal['provider'] : $provider );
				echo '</div>';
				return;
			}
		}
		self::render_list();
		self::render_google_app();
		self::render_feeds();
		echo '</div>';
	}

	/**
	 * Uloží pripojenie.
	 */
	public static function handle_save(): void {
		self::guard( 'rezervacie_sync_save' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce overuje guard().
		$id       = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$cal      = $id ? Manager::get( $id ) : null;
		$provider = $cal ? (string) $cal['provider'] : ( isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : '' );
		if ( ! in_array( $provider, $cal ? array_keys( Manager::providers() ) : array( 'caldav', 'ics' ), true ) ) {
			self::back( 'error', 'Neznámy typ kalendára.' );
		}
		$config = $cal ? $cal['config'] : array();
		$text   = static function ( string $key ): string {
			return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		};
		if ( 'google' === $provider ) {
			$config['calendar_id'] = '' !== $text( 'calendar_id' ) ? $text( 'calendar_id' ) : 'primary';
		} else {
			$config['url'] = esc_url_raw( '' !== $text( 'url_choice' ) ? $text( 'url_choice' ) : $text( 'url' ), array( 'http', 'https', 'webcal' ) );
			if ( '' === $config['url'] ) {
				self::back( 'error', 'Zadajte platnú adresu (https://…).', $id, $provider );
			}
		}
		if ( 'caldav' === $provider ) {
			$config['user'] = $text( 'user' );
			// Heslo sa nesanitizuje (môže obsahovať ľubovoľné znaky), ukladá sa zašifrované a nikdy sa nevypisuje.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$pass = isset( $_POST['pass'] ) ? (string) wp_unslash( $_POST['pass'] ) : '';
			if ( '' !== $pass ) {
				$config['pass'] = Secrets::encrypt( $pass );
			}
		}
		$data = array(
			'name'         => '' !== $text( 'name' ) ? $text( 'name' ) : Manager::providers()[ $provider ],
			'provider'     => $provider,
			'worker_id'    => isset( $_POST['worker_id'] ) ? absint( wp_unslash( $_POST['worker_id'] ) ) : 0,
			'do_push'      => 'ics' !== $provider && ! empty( $_POST['do_push'] ),
			'do_pull'      => ! empty( $_POST['do_pull'] ),
			'pull_changes' => 'ics' !== $provider && ! empty( $_POST['pull_changes'] ),
			'details'      => ! empty( $_POST['details'] ),
			'active'       => ! empty( $_POST['active'] ),
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$error = '';
		if ( 'caldav' === $provider ) {
			unset( $config['choices'] );
			try {
				$found = ( new Caldav( array( 'config' => $config ) ) )->discover();
				$urls  = array_column( $found, 'url' );
				if ( in_array( trailingslashit( $config['url'] ), $urls, true ) ) {
					$config['url'] = trailingslashit( $config['url'] );
				} elseif ( 1 === count( $found ) ) {
					$config['url'] = $found[0]['url'];
				} elseif ( $found ) {
					$config['choices'] = $found;
					$error             = 'Na účte je viac kalendárov – vyberte jeden a uložte znova.';
				} else {
					$error = 'Na účte sa nenašiel žiadny kalendár.';
				}
			} catch ( \RuntimeException $e ) {
				$error = $e->getMessage();
			}
		}
		if ( '' !== $error ) {
			$data['active'] = false;
		}
		$data['config'] = $config;
		$id             = Manager::save( $id, $data );
		if ( '' !== $error ) {
			self::back( 'error', $error . ' Pripojenie je uložené ako vypnuté.', $id );
		}
		$saved = Manager::get( $id );
		self::back( 'ok', 'Uložené. ' . ( $saved && $saved['active'] ? Manager::sync( $saved ) : '' ) );
	}

	/**
	 * Zmaže pripojenie.
	 */
	public static function handle_delete(): void {
		self::guard( 'rezervacie_sync_delete' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce overuje guard().
		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		Manager::remove( $id );
		self::back( 'ok', 'Pripojenie je zmazané. Udalosti už zapísané v externom kalendári tam zostali.' );
	}

	/**
	 * Okamžite zosynchronizuje jedno pripojenie.
	 */
	public static function handle_now(): void {
		self::guard( 'rezervacie_sync_now' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce overuje guard().
		$cal = Manager::get( isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0 );
		if ( ! $cal ) {
			self::back( 'error', 'Pripojenie neexistuje.' );
		}
		Manager::push();
		$result = Manager::sync( $cal );
		Manager::push();
		self::back( 0 === strpos( $result, 'Chyba' ) ? 'error' : 'ok', $result );
	}

	/**
	 * Uloží údaje aplikácie Google (OAuth klient).
	 */
	public static function handle_google_app(): void {
		self::guard( 'rezervacie_sync_google_app' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce overuje guard().
		$changes = array( 'google_client_id' => isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '' );
		$secret  = isset( $_POST['client_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['client_secret'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( '' !== $secret ) {
			$changes['google_client_secret'] = Secrets::encrypt( $secret );
		}
		Manager::save_options( $changes );
		self::back( 'ok', 'Údaje aplikácie Google sú uložené.' );
	}

	/**
	 * Presmeruje správcu na súhlas Google.
	 */
	public static function handle_google_connect(): void {
		self::guard( 'rezervacie_sync_google_connect' );
		$opt = Manager::options();
		if ( '' === $opt['google_client_id'] || '' === $opt['google_client_secret'] ) {
			self::back( 'error', 'Najprv uložte Client ID a Client Secret aplikácie Google.' );
		}
		$state = wp_generate_password( 32, false, false );
		set_transient( 'rzv_gstate_' . get_current_user_id(), $state, 15 * MINUTE_IN_SECONDS );
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- presmerovanie na pevnú adresu accounts.google.com.
		wp_redirect( Google::auth_url( $state ) );
		exit;
	}

	/**
	 * Návrat z Google: overí state, vymení kód za tokeny a vytvorí pripojenie.
	 */
	public static function handle_google_oauth(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Nemáte oprávnenie.', '', array( 'response' => 403 ) );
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
			self::back( 'error', 'Prihlásenie cez Google vypršalo alebo je neplatné – skúste to znova.' );
		}
		if ( '' !== $error || '' === $code ) {
			self::back( 'error', 'Google prístup neudelil' . ( '' !== $error ? ' (' . $error . ')' : '' ) . '.' );
		}
		try {
			$config = Google::exchange( $code );
		} catch ( \RuntimeException $e ) {
			self::back( 'error', $e->getMessage() );
		}
		$id = Manager::save(
			0,
			array(
				'name'         => 'Kalendár Google',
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
		self::back( 'ok', 'Účet Google je pripojený. Vyberte kalendár, nastavte smer synchronizácie a pripojenie zapnite.', $id );
	}

	/**
	 * Tabuľka pripojení.
	 */
	private static function render_list(): void {
		$workers = array_column( Db::all( 'workers', '1=1', 'name ASC' ), 'name', 'id' );
		$base    = admin_url( 'admin.php?page=' . self::PAGE );
		echo '<p>Rezervácie sa zapisujú do pripojených kalendárov a udalosti z nich blokujú voľné termíny. '
			. 'Synchronizácia beží každých 15 minút, zápis rezervácie spravidla do minúty.</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( $base . '&edit=0&provider=caldav' ) . '">Pridať CalDAV kalendár</a> ';
		echo '<a class="button" href="' . esc_url( $base . '&edit=0&provider=ics' ) . '">Pridať odber .ics</a> ';
		self::post_button( 'google_connect', 0, 'Pripojiť Kalendár Google (Gmail)', 'button' );
		echo '</p><table class="widefat striped"><thead><tr><th>Názov</th><th>Typ</th><th>Pracovník</th><th>Smer</th><th>Posledná synchronizácia</th><th></th></tr></thead><tbody>';
		$cals = Manager::calendars();
		if ( ! $cals ) {
			echo '<tr><td colspan="6">Zatiaľ nie je pripojený žiadny kalendár.</td></tr>';
		}
		foreach ( $cals as $cal ) {
			$dir = array();
			if ( $cal['do_push'] ) {
				$dir[] = 'rezervácie → kalendár';
			}
			if ( $cal['do_pull'] ) {
				$dir[] = 'udalosti → blokovaný čas';
			}
			if ( $cal['do_push'] && $cal['pull_changes'] ) {
				$dir[] = 'presun/zmazanie → rezervácia';
			}
			echo '<tr><td><strong><a href="' . esc_url( $base . '&edit=' . (int) $cal['id'] ) . '">' . esc_html( $cal['name'] ) . '</a></strong>'
				. ( $cal['active'] ? '' : ' <em>(vypnuté)</em>' ) . '</td>';
			echo '<td>' . esc_html( Manager::providers()[ $cal['provider'] ] ?? $cal['provider'] ) . '</td>';
			echo '<td>' . esc_html( $cal['worker_id'] ? ( $workers[ $cal['worker_id'] ] ?? '?' ) : 'Všetci (celá prevádzka)' ) . '</td>';
			echo '<td>' . esc_html( implode( ', ', $dir ) ) . '</td>';
			echo '<td>' . esc_html( $cal['last_sync'] ? $cal['last_sync'] : '–' );
			if ( $cal['last_error'] ) {
				echo '<br><span style="color:#b32d2e">' . esc_html( $cal['last_error'] ) . '</span>';
			}
			echo '</td><td style="white-space:nowrap">';
			self::post_button( 'now', (int) $cal['id'], 'Synchronizovať teraz', 'button button-small' );
			echo ' ';
			self::post_button( 'delete', (int) $cal['id'], 'Zmazať', 'button button-small button-link-delete', 'Naozaj zmazať pripojenie?' );
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Formulár pripojenia.
	 *
	 * @param array<string,mixed>|null $cal      Upravované pripojenie alebo null pre nové.
	 * @param string                   $provider Typ pripojenia.
	 */
	private static function render_form( ?array $cal, string $provider ): void {
		$config = $cal ? $cal['config'] : array();
		$val    = static function ( string $key, $fallback ) use ( $cal ) {
			return $cal ? $cal[ $key ] : $fallback;
		};
		echo '<h2>' . esc_html( ( $cal ? 'Upraviť: ' : 'Nové pripojenie: ' ) . ( Manager::providers()[ $provider ] ?? $provider ) ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'rezervacie_sync_save' );
		echo '<input type="hidden" name="action" value="rezervacie_sync_save">';
		echo '<input type="hidden" name="id" value="' . (int) ( $cal['id'] ?? 0 ) . '">';
		echo '<input type="hidden" name="provider" value="' . esc_attr( $provider ) . '">';
		echo '<table class="form-table" role="presentation">';
		self::row( 'Názov', '<input type="text" class="regular-text" name="name" value="' . esc_attr( (string) $val( 'name', '' ) ) . '">' );

		if ( 'caldav' === $provider ) {
			$choices = (array) ( $config['choices'] ?? array() );
			if ( $choices ) {
				$select = '<select name="url_choice"><option value="">– vyberte kalendár –</option>';
				foreach ( $choices as $c ) {
					$select .= '<option value="' . esc_attr( (string) $c['url'] ) . '">' . esc_html( (string) $c['name'] ) . '</option>';
				}
				self::row( 'Nájdené kalendáre', $select . '</select>' );
			}
			self::row(
				'Adresa',
				'<input type="url" class="large-text" name="url" value="' . esc_attr( (string) ( $config['url'] ?? '' ) ) . '" placeholder="https://cloud.example.sk/remote.php/dav">'
				. '<p class="description">Adresa kalendára, účtu alebo len servera – kalendáre sa vyhľadajú automaticky. '
				. 'Nextcloud: <code>https://server/remote.php/dav</code>, iCloud: <code>https://caldav.icloud.com</code>, Fastmail: <code>https://caldav.fastmail.com</code>.</p>'
			);
			self::row( 'Používateľ', '<input type="text" class="regular-text" name="user" autocomplete="off" value="' . esc_attr( (string) ( $config['user'] ?? '' ) ) . '">' );
			self::row(
				'Heslo',
				'<input type="password" class="regular-text" name="pass" autocomplete="new-password" value="">'
				. '<p class="description">' . ( empty( $config['pass'] ) ? '' : 'Heslo je uložené – vyplňte len pri zmene. ' ) . 'Odporúčame heslo aplikácie, nie hlavné heslo účtu.</p>'
			);
		} elseif ( 'ics' === $provider ) {
			self::row(
				'Adresa .ics',
				'<input type="url" class="large-text" name="url" value="' . esc_attr( (string) ( $config['url'] ?? '' ) ) . '" placeholder="https://…/calendar.ics">'
				. '<p class="description">Tajná adresa kalendára vo formáte iCal (Outlook: Zdieľať kalendár → ICS, Google: Tajná adresa vo formáte iCal).</p>'
			);
		} elseif ( 'google' === $provider && $cal ) {
			try {
				$select = '<select name="calendar_id">';
				foreach ( ( new Google( $cal ) )->calendars() as $c ) {
					$select .= '<option value="' . esc_attr( $c['id'] ) . '"' . selected( $config['calendar_id'] ?? '', $c['id'], false ) . '>' . esc_html( $c['name'] ) . '</option>';
				}
				self::row( 'Kalendár', $select . '</select>' );
			} catch ( \RuntimeException $e ) {
				self::row(
					'Kalendár',
					'<input type="text" class="regular-text" name="calendar_id" value="' . esc_attr( (string) ( $config['calendar_id'] ?? 'primary' ) ) . '">'
					. '<p class="description" style="color:#b32d2e">' . esc_html( $e->getMessage() ) . '</p>'
				);
			}
		}

		$workers = '<select name="worker_id"><option value="0">Všetci (celá prevádzka)</option>';
		foreach ( Db::all( 'workers', '1=1', 'name ASC' ) as $w ) {
			$workers .= '<option value="' . (int) $w['id'] . '"' . selected( (int) $val( 'worker_id', 0 ), (int) $w['id'], false ) . '>' . esc_html( $w['name'] ) . '</option>';
		}
		self::row(
			'Pracovník',
			$workers . '</select><p class="description">Do kalendára idú len rezervácie tohto pracovníka a udalosti z kalendára blokujú len jeho termíny.</p>'
		);
		$checks = '';
		if ( 'ics' !== $provider ) {
			$checks .= self::checkbox( 'do_push', (bool) $val( 'do_push', 1 ), 'Zapisovať rezervácie do kalendára' );
			$checks .= self::checkbox( 'pull_changes', (bool) $val( 'pull_changes', 1 ), 'Presun alebo zmazanie udalosti rezervácie v kalendári preniesť na rezerváciu (zákazník dostane e-mail)' );
			$checks .= self::checkbox( 'details', (bool) $val( 'details', 1 ), 'V udalosti uvádzať meno a kontakt zákazníka' );
		}
		$checks .= self::checkbox( 'do_pull', (bool) $val( 'do_pull', 1 ), 'Udalosti z kalendára blokujú voľné termíny' );
		$checks .= self::checkbox( 'active', (bool) $val( 'active', 1 ), 'Pripojenie je zapnuté' );
		self::row( 'Synchronizácia', $checks );
		echo '</table>';
		submit_button( 'Uložiť a overiť pripojenie' );
		echo '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">← Späť na zoznam</a></form>';
	}

	/**
	 * Formulár s údajmi aplikácie Google.
	 */
	private static function render_google_app(): void {
		$opt = Manager::options();
		echo '<h2>Aplikácia Google</h2><p>Pre Kalendár Google vytvorte v <a href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener">Google Cloud Console</a> '
			. 'OAuth klienta typu „Webová aplikácia“, zapnite Google Calendar API a medzi povolené presmerovacie adresy pridajte:<br><code>'
			. esc_html( Google::redirect_uri() ) . '</code></p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'rezervacie_sync_google_app' );
		echo '<input type="hidden" name="action" value="rezervacie_sync_google_app"><table class="form-table" role="presentation">';
		self::row( 'Client ID', '<input type="text" class="large-text" name="client_id" value="' . esc_attr( $opt['google_client_id'] ) . '">' );
		self::row(
			'Client Secret',
			'<input type="password" class="regular-text" name="client_secret" autocomplete="new-password" value="">'
			. ( '' !== $opt['google_client_secret'] ? '<p class="description">Uložené – vyplňte len pri zmene.</p>' : '' )
		);
		echo '</table>';
		submit_button( 'Uložiť údaje aplikácie', 'secondary' );
		echo '</form>';
	}

	/**
	 * Adresy odberov .ics.
	 */
	private static function render_feeds(): void {
		echo '<h2>Odber rezervácií (.ics)</h2><p>Tieto tajné adresy pridajte do ľubovoľného kalendára ako odber (Outlook, Apple, Google, Thunderbird). '
			. 'Kalendár si rezervácie načítava sám, zvyčajne s oneskorením niekoľkých hodín; zmeny v ňom sa späť neprenášajú.</p>';
		echo '<table class="form-table" role="presentation">';
		$feeds = array( 0 => 'Všetky rezervácie' ) + array_column( Db::all( 'workers', 'active = 1', 'name ASC' ), 'name', 'id' );
		foreach ( $feeds as $id => $name ) {
			self::row( (string) $name, '<input type="text" class="large-text code" readonly onfocus="this.select()" value="' . esc_attr( Manager::feed_url( (int) $id ) ) . '">' );
		}
		echo '</table>';
	}

	/**
	 * Riadok tabuľky formulára.
	 *
	 * @param string $label Popis poľa (čistý text).
	 * @param string $html  HTML poľa zostavené z escapovaných hodnôt.
	 */
	private static function row( string $label, string $html ): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $html skladajú volajúci výhradne z literálov a hodnôt cez esc_attr()/esc_html()/(int).
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . $html . '</td></tr>';
	}

	/**
	 * Zaškrtávacie pole s popisom.
	 *
	 * @param string $name    Názov poľa.
	 * @param bool   $checked Či je zaškrtnuté.
	 * @param string $label   Popis.
	 * @return string HTML.
	 */
	private static function checkbox( string $name, bool $checked, string $label ): string {
		return '<label style="display:block;margin-bottom:6px"><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $checked, true, false ) . '> ' . esc_html( $label ) . '</label>';
	}

	/**
	 * Malý formulár s jedným tlačidlom (akcia cez POST s nonce).
	 *
	 * @param string $action  Akcia bez prefixu rezervacie_sync_.
	 * @param int    $id      ID pripojenia.
	 * @param string $label   Text tlačidla.
	 * @param string $css     Triedy tlačidla.
	 * @param string $confirm Potvrdzovacia otázka alebo prázdny reťazec.
	 */
	private static function post_button( string $action, int $id, string $label, string $css, string $confirm = '' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline"'
			. ( '' !== $confirm ? ' onsubmit="return confirm(' . esc_attr( (string) wp_json_encode( $confirm ) ) . ')"' : '' ) . '>';
		wp_nonce_field( 'rezervacie_sync_' . $action, '_wpnonce', false );
		echo '<input type="hidden" name="action" value="' . esc_attr( 'rezervacie_sync_' . $action ) . '">';
		echo '<input type="hidden" name="id" value="' . (int) $id . '">';
		echo '<button type="submit" class="' . esc_attr( $css ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Overí oprávnenie a nonce formulárovej akcie.
	 *
	 * @param string $action Názov nonce akcie.
	 */
	private static function guard( string $action ): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Nemáte oprávnenie.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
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
