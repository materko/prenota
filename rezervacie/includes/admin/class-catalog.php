<?php
/**
 * Administrácia: editor Služby a kategórie, prepojenie s cenníkom, kontrola úplnosti, import a export.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Admin;

use Rezervacie\Addons;
use Rezervacie\Cennik;
use Rezervacie\Db;
use Rezervacie\Health;
use Rezervacie\Settings;
use Rezervacie\Skills;
use Rezervacie\Tree;

defined( 'ABSPATH' ) || exit;

/**
 * Obrazovky a pomocné funkcie katalógu služieb.
 */
class Catalog {

	/**
	 * Tabuľky, ktoré tvoria export katalógu (v poradí importu).
	 */
	const EXPORT_TABLES = array( 'categories', 'services', 'addons', 'fields', 'resources', 'service_addon', 'service_field', 'service_resource', 'service_worker', 'worker_rules' );

	/**
	 * Pripojí akcie admin-post a assety.
	 */
	public static function init(): void {
		foreach ( array( 'cennik_save', 'cennik_sync', 'cennik_add', 'unlink', 'export_catalog', 'import_catalog' ) as $a ) {
			add_action( 'admin_post_rzv_' . $a, array( self::class, 'post_' . $a ) );
		}
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ), 20 );
	}

	/**
	 * Pridá podstránky do menu Rezervácie.
	 *
	 * @param string $where Miesto v menu: top (hneď pod zoznamom rezervácií) alebo bottom.
	 */
	public static function menu( string $where ): void {
		$cap = 'rzv_manage';
		if ( 'top' === $where ) {
			add_submenu_page( 'rzv-calendar', 'Služby a kategórie', 'Služby a kategórie', $cap, 'rzv-catalog', array( self::class, 'render_catalog' ) );
			return;
		}
		$n      = Health::counts();
		$bubble = $n['error'] + $n['warn'] ? ' <span class="awaiting-mod">' . (int) ( $n['error'] + $n['warn'] ) . '</span>' : '';
		add_submenu_page( 'rzv-calendar', 'Kontrola – čo chýba', 'Kontrola' . $bubble, $cap, 'rzv-health', array( self::class, 'render_health' ) );
		add_submenu_page( 'rzv-calendar', 'Prepojenie s cenníkom', 'Prepojenie s cenníkom', 'manage_options', 'rzv-cennik', array( self::class, 'render_cennik' ) );
		add_submenu_page( 'rzv-calendar', 'Import a export', 'Import a export', 'manage_options', 'rzv-tools', array( self::class, 'render_tools' ) );
	}

	/**
	 * Skript a štýl editora Služby a kategórie.
	 */
	public static function assets(): void {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- iba zistenie aktuálnej stránky administrácie.
		if ( 'rzv-catalog' !== $page ) {
			return;
		}
		wp_enqueue_style( 'rzv-catalog', REZERVACIE_URL . 'assets/catalog.css', array( 'dashicons' ), REZERVACIE_VERSION );
		wp_enqueue_script( 'rzv-catalog', REZERVACIE_URL . 'assets/catalog.js', array( 'jquery', 'jquery-ui-sortable', 'wp-api-fetch' ), REZERVACIE_VERSION, true );
		wp_add_inline_script( 'rzv-catalog', 'window.rzvCatalog = ' . wp_json_encode( Tree::get(), JSON_UNESCAPED_UNICODE ) . ';', 'before' );
	}

	/* ---------- pomocné funkcie pre CRUD ---------- */

	/**
	 * Po uložení záznamu v podrobnom formulári: zápis do cenníka, prepočet pracovníkov, nová revízia stromu.
	 *
	 * @param string $table Tabuľka (services, addons, categories, workers).
	 * @param int    $id    ID záznamu.
	 */
	public static function saved( string $table, int $id ): void {
		if ( $id && in_array( $table, array( 'services', 'addons' ), true ) ) {
			Cennik::push( $table, $id );
		}
		Skills::rebuild();
		Tree::bump();
	}

	/**
	 * Pri jednosmernom preberaní z cenníka nedovolí zmeniť názov, cenu a trvanie prepojeného záznamu.
	 *
	 * @param string              $table Tabuľka: services alebo addons.
	 * @param array<string,mixed> $data  Ukladané údaje.
	 * @param int                 $id    ID záznamu (0 = nový).
	 * @return array<string,mixed> Upravené údaje.
	 */
	public static function guard_linked( string $table, array $data, int $id ): array {
		$row = $id ? Db::row( $table, $id ) : null;
		if ( $row && $row['cennik_id'] && Cennik::enabled() && ! Cennik::two_way() ) {
			foreach ( array( 'name', 'price', 'price_from' ) as $k ) {
				if ( array_key_exists( $k, $data ) && array_key_exists( $k, $row ) ) {
					$data[ $k ] = $row[ $k ];
				}
			}
			$items = Cennik::items();
			if ( ! empty( $items[ (int) $row['cennik_id'] ]['trvanie'] ) ) {
				$data['duration'] = $row['duration'];
			}
		}
		return $data;
	}

	/**
	 * Značka „cenník“ pri zázname prepojenom s cenníkom.
	 *
	 * @param array<string,mixed> $row Riadok služby alebo doplnku.
	 * @return string HTML.
	 */
	public static function source_badge( array $row ): string {
		return empty( $row['cennik_id'] ) ? '' : ' <span class="rzv-src" title="Prepojené s cenníkom – riadok č. ' . (int) $row['cennik_id'] . '">cenník</span>';
	}

	/**
	 * Oznam vo formulári prepojeného záznamu.
	 *
	 * @param string              $table Tabuľka: services alebo addons.
	 * @param array<string,mixed> $row   Riadok záznamu (prázdny pri novom).
	 * @return string HTML.
	 */
	public static function linked_notice( string $table, array $row ): string {
		if ( empty( $row['cennik_id'] ) ) {
			return '';
		}
		$unlink = wp_nonce_url( admin_url( 'admin-post.php?action=rzv_unlink&table=' . $table . '&id=' . (int) $row['id'] ), 'rzv_unlink' );
		$text   = Cennik::two_way()
			? 'Zmena názvu, ceny alebo trvania sa zapíše aj do cenníka na webe.'
			: ( Cennik::enabled() ? 'Názov a cena sa preberajú z cenníka – meňte ich tam. Trvanie tu doplníte, kým v cenníku chýba.' : 'Prepojenie s cenníkom je vypnuté.' );
		return '<div class="notice notice-info inline"><p><strong>Prepojené s cenníkom</strong> (riadok č. ' . (int) $row['cennik_id']
			. ( '' !== (string) ( $row['price_text'] ?? '' ) ? ', cena v cenníku: „' . esc_html( $row['price_text'] ) . '“' : '' ) . '). ' . esc_html( $text )
			. ' <a href="' . esc_url( $unlink ) . '" onclick="return confirm(\'Odpojiť od cenníka? Záznam ostane ako vlastný a prestane sa aktualizovať.\')">Odpojiť</a></p></div>';
	}

	/**
	 * Kategórie pre výber v službe: hlavné a pod nimi odsadené podkategórie.
	 *
	 * @return array<int,string> ID => názov.
	 */
	public static function category_options(): array {
		$cats = Db::all( 'categories', '1=1', 'priority DESC, name ASC' );
		$out  = array();
		foreach ( $cats as $c ) {
			if ( ! $c['parent_id'] ) {
				$out[ (int) $c['id'] ] = $c['name'];
				foreach ( $cats as $k ) {
					if ( (int) $k['parent_id'] === (int) $c['id'] ) {
						$out[ (int) $k['id'] ] = '— ' . $k['name'];
					}
				}
			}
		}
		foreach ( $cats as $c ) {
			$out += array( (int) $c['id'] => $c['name'] );
		}
		return $out;
	}

	/**
	 * Strom kategórií a služieb so zaškrtávaním pre pravidlo „čo pracovník robí“.
	 *
	 * @param array<string,mixed> $row Riadok pracovníka (prázdny pri novom).
	 * @return string HTML.
	 */
	public static function skills_tree( array $row ): string {
		$rules = ! empty( $row['id'] ) ? Skills::rules( (int) $row['id'] ) : array(
			'cat' => array(),
			'svc' => array(),
		);
		$tree  = Tree::get();
		$svc   = function ( array $rows ) use ( $rules ): string {
			$h = '';
			foreach ( $rows as $s ) {
				if ( 'service' !== $s['kind'] ) {
					continue;
				}
				$h .= sprintf(
					'<li><label><input type="checkbox" name="f[rules][svc][]" value="%d"%s> %s%s</label></li>',
					(int) $s['id'],
					checked( in_array( (int) $s['id'], $rules['svc'], true ), true, false ),
					esc_html( $s['name'] ),
					$s['active'] ? '' : ' <em>(neaktívna)</em>'
				);
			}
			return $h;
		};
		$cat   = function ( array $c ) use ( $rules, $svc, &$cat ): string {
			$inner = $svc( $c['services'] );
			foreach ( $c['children'] ?? array() as $k ) {
				$inner .= $cat( $k );
			}
			return sprintf(
				'<li class="rzv-skills__cat"><label><input type="checkbox" class="rzv-skills__catbox" name="f[rules][cat][]" value="%d"%s> <strong>%s</strong> <span class="rzv-muted">– celá kategória</span></label><ul>%s</ul></li>',
				(int) $c['id'],
				checked( in_array( (int) $c['id'], $rules['cat'], true ), true, false ),
				esc_html( $c['name'] ),
				$inner
			);
		};
		$h     = '<div class="rzv-skills" data-mode="#rzv-f-skill_mode"><p class="rzv-skills__legend"></p><ul>';
		foreach ( $tree['categories'] as $c ) {
			$h .= $cat( $c );
		}
		if ( $tree['uncategorized'] ) {
			$h .= '<li class="rzv-skills__cat"><strong>Bez kategórie</strong><ul>' . $svc( $tree['uncategorized'] ) . '</ul></li>';
		}
		return $h . '</ul></div>';
	}

	/* ---------- Služby a kategórie ---------- */

	/**
	 * Obrazovka editora – obsah vykreslí assets/catalog.js.
	 */
	public static function render_catalog(): void {
		echo '<div class="wrap rzc-wrap"><div id="rzc-app"><p>Načítavam služby…</p></div><noscript>Na úpravu služieb je potrebný zapnutý JavaScript.</noscript></div>';
	}

	/* ---------- Kontrola ---------- */

	/**
	 * Obrazovka Kontrola: zoznam nedostatkov s rýchlym doplnením trvania a ceny.
	 */
	public static function render_health(): void {
		$issues = Health::issues( true );
		$types  = array(
			'service'  => 'Služba',
			'addon'    => 'Doplnok',
			'worker'   => 'Pracovník',
			'field'    => 'Otázka',
			'category' => 'Kategória',
			'cennik'   => 'Cenník',
			'settings' => 'Nastavenie',
		);
		echo '<div class="wrap rzv-admin"><h1>Kontrola – čo chýba</h1>';
		echo '<p class="description">Systém priebežne kontroluje služby, prenájmy, doplnky, otázky, pracovníkov a prepojenie s cenníkom. Chýbajúce trvanie alebo cenu doplníte priamo tu.</p>';
		if ( ! $issues ) {
			echo '<div class="notice notice-success inline"><p>Všetko je v poriadku – nič nechýba.</p></div></div>';
			return;
		}
		foreach ( Health::LEVELS as $level => $label ) {
			$rows = array_filter( $issues, fn( $i ) => $i['level'] === $level );
			if ( ! $rows ) {
				continue;
			}
			printf( '<h2 class="rzv-health__h rzv-health__h--%s">%s <span class="count">(%d)</span></h2>', esc_attr( $level ), esc_html( $label ), count( $rows ) );
			echo '<table class="widefat striped rzv-table rzv-health"><thead><tr><th style="width:110px">Čo</th><th style="width:28%">Názov</th><th>Problém</th><th style="width:230px">Doplniť</th></tr></thead><tbody>';
			foreach ( $rows as $i ) {
				$quick = '';
				if ( $i['quick'] ) {
					$quick = sprintf(
						'<form class="rzv-quickfix" data-type="%s" data-id="%d" data-field="%s"><input type="number" min="0" step="%s" class="small-text" required> %s <button class="button button-small button-primary">Uložiť</button></form>',
						esc_attr( $i['type'] ),
						(int) $i['id'],
						esc_attr( $i['quick'] ),
						'duration' === $i['quick'] ? '5' : '0.01',
						'duration' === $i['quick'] ? 'min' : esc_html( Settings::get( 'currency' ) )
					);
				}
				$link = $i['url'] ? '<a class="button button-small" href="' . esc_url( $i['url'] ) . '">' . ( 'not_in_cennik' === $i['code'] ? 'Pridať do cenníka' : 'Otvoriť' ) . '</a>' : '';
				printf(
					'<tr><td>%s</td><td><strong>%s</strong></td><td>%s</td><td class="rzv-health__fix">%s %s</td></tr>',
					esc_html( $types[ $i['type'] ] ?? $i['type'] ),
					esc_html( $i['title'] ),
					esc_html( $i['msg'] ),
					$quick, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- formulár zložený vyššie z esc_attr/(int)/esc_html.
					$link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- odkaz zložený vyššie z esc_url a pevného textu.
				);
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}

	/* ---------- Prepojenie s cenníkom ---------- */

	/**
	 * Obrazovka nastavenia prepojenia s cenníkom.
	 */
	public static function render_cennik(): void {
		echo '<div class="wrap rzv-admin"><h1>Prepojenie s cenníkom</h1>';
		$msg = sanitize_key( wp_unslash( $_GET['msg'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- iba zobrazenie hlášky.
		$err = get_transient( 'rzv_cennik_msg_' . get_current_user_id() );
		if ( $err ) {
			delete_transient( 'rzv_cennik_msg_' . get_current_user_id() );
			echo '<div class="notice notice-' . ( 'synced' === $msg || 'saved' === $msg ? 'success' : 'error' ) . ' is-dismissible"><p>' . esc_html( $err ) . '</p></div>';
		}
		if ( ! Cennik::available() ) {
			echo '<div class="notice notice-warning inline"><p>Plugin <strong>Listino</strong> nie je na tomto webe aktívny. Služby a kategórie zadajte ručne v <a href="admin.php?page=rzv-catalog">Služby a kategórie</a>.</p></div></div>';
			return;
		}
		$cfg  = Cennik::config();
		$last = get_option( 'rzv_cennik_last' );
		if ( ! Cennik::writable() ) {
			echo '<div class="notice notice-warning inline"><p>Listino (BS Cenník) je staršej verzie – nemá stĺpec „Trvanie“ ani spätný zápis. Aktualizujte ho na verziu 2.3 alebo novšiu.</p></div>';
		}
		echo '<p class="description" style="max-width:820px">Kategórie, služby, ceny a trvanie sa dajú preberať z cenníka na webe. Čo v cenníku chýba (trvanie, cena ako číslo, pracovník), ukáže <a href="admin.php?page=rzv-health">Kontrola</a> a doplníte to tu. Vlastné služby mimo cenníka môžete pridávať ďalej – synchronizácia sa ich nedotkne.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="rzv_cennik_save">';
		wp_nonce_field( 'rzv_cennik_save' );
		echo '<table class="form-table" role="presentation"><tbody>';
		printf( '<tr><th scope="row">Preberať z cenníka</th><td><label><input type="checkbox" name="enabled" value="1"%s> Zapnuté</label></td></tr>', checked( (bool) $cfg['enabled'], true, false ) );
		echo '<tr><th scope="row">Smer</th><td>';
		foreach ( array(
			'both' => 'Obojsmerne – zmena názvu, ceny alebo trvania v rezerváciách sa zapíše aj do cenníka (odporúčané)',
			'pull' => 'Len z cenníka do rezervácií – názov a cenu prepojených služieb tu nemožno meniť',
		) as $k => $l ) {
			printf( '<p><label><input type="radio" name="direction" value="%s"%s> %s</label></p>', esc_attr( $k ), checked( $cfg['direction'], $k, false ), esc_html( $l ) );
		}
		echo '</td></tr>';
		printf( '<tr><th scope="row">Nové riadky</th><td><label><input type="checkbox" name="auto_new" value="1"%s> Nové riadky cenníka hneď preberať ako služby</label><p class="description">Kým nemajú trvanie alebo pracovníka, zákazník ich nevidí a upozorní na ne Kontrola.</p></td></tr>', checked( (bool) $cfg['auto_new'], true, false ) );
		echo '</tbody></table>';

		echo '<h2>Čo sa má z cenníka preberať</h2><p class="description" style="max-width:820px">Režim určíte pre celú skupinu. Jednotlivé riadky vynecháte odškrtnutím v zozname „riadky“ – v cenníku ostanú, v rezerváciách nebudú (napr. darčeková poukážka).</p>';
		echo '<input type="hidden" name="take_sent" value="1"><table class="widefat striped rzv-table" style="max-width:820px"><thead><tr><th>Kategória / podkategória cenníka</th><th>Riadkov</th><th>Preberať ako</th></tr></thead><tbody>';
		foreach ( Cennik::groups() as $g ) {
			$rows = '';
			$off  = 0;
			foreach ( $g['items'] as $it ) {
				$skipped = in_array( (int) $it['id'], $cfg['skip'], true );
				$off    += $skipped ? 1 : 0;
				$rows   .= sprintf( '<label style="display:block;margin:3px 0"><input type="checkbox" name="take[]" value="%d"%s> %s <span class="rzv-muted">%s</span></label>', (int) $it['id'], checked( $skipped, false, false ), esc_html( Cennik::item_name( $it ) ), esc_html( (string) $it['cena'] ) );
			}
			$rows = $rows ? '<details' . ( $off ? ' open' : '' ) . ' style="margin-top:4px"><summary class="rzv-muted" style="cursor:pointer">riadky' . ( $off ? ' – vynechané: ' . $off : '' ) . '</summary>' . $rows . '</details>' : '';
			echo '<tr><td>' . ( $g['parent'] ? '&nbsp;&nbsp;&nbsp;↳ ' : '<strong>' ) . esc_html( $g['name'] ) . ( $g['parent'] ? '' : '</strong>' ) . $rows . '</td><td>' . (int) $g['count'] . '</td><td><select name="map[' . esc_attr( $g['ref'] ) . ']">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $rows je zložené z escapovaných častí.
			if ( $g['parent'] ) {
				printf( '<option value=""%s>ako kategória (%s)</option>', selected( $g['explicit'], false, false ), esc_html( Cennik::MODES[ $g['mode'] ] ) );
			}
			foreach ( Cennik::MODES as $k => $l ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( $g['explicit'] && $g['mode'] === $k, true, false ), esc_html( $l ) );
			}
			echo '</select></td></tr>';
		}
		echo '</tbody></table>';
		submit_button( 'Uložiť a synchronizovať' );
		echo '</form>';

		if ( is_array( $last ) ) {
			$s = $last['stats'];
			printf(
				'<p class="rzv-muted">Posledná synchronizácia: %s – nové služby %d, nové doplnky %d, nové kategórie %d, aktualizované %d, zapísané do cenníka %d.</p>',
				esc_html( wp_date( 'j. n. Y H:i', (int) $last['time'] ) ),
				(int) $s['created'],
				(int) $s['addons'],
				(int) $s['categories'],
				(int) $s['updated'],
				(int) $s['pushed']
			);
		}
		if ( $cfg['enabled'] ) {
			echo '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rzv_cennik_sync' ), 'rzv_cennik_sync' ) ) . '">Synchronizovať teraz</a> ';
			echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=bs-cennik' ) ) . '">Otvoriť cenník</a> <a class="button" href="admin.php?page=rzv-health">Kontrola – čo chýba</a></p>';
		}
		echo '</div>';
	}

	/**
	 * Presmeruje späť na obrazovku prepojenia s hláškou.
	 *
	 * @param string $msg  Kľúč hlášky (saved, synced, error).
	 * @param string $text Text hlášky.
	 * @return never
	 */
	private static function back_cennik( string $msg, string $text ): void {
		set_transient( 'rzv_cennik_msg_' . get_current_user_id(), $text, 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=rzv-cennik&msg=' . $msg ) );
		exit;
	}

	/**
	 * Text výsledku synchronizácie.
	 *
	 * @param array<string,int>|\WP_Error $res Výsledok Cennik::sync().
	 * @return array{0:string,1:string} Kľúč a text hlášky.
	 */
	private static function sync_message( $res ): array {
		if ( is_wp_error( $res ) ) {
			return array( 'error', $res->get_error_message() );
		}
		$n = Health::counts();
		return array(
			'synced',
			sprintf( 'Synchronizované: nové služby %d, nové doplnky %d, aktualizované %d, odstránené %d. Kontrola: %d chýb, %d upozornení.', $res['created'], $res['addons'], $res['updated'], $res['removed'], $n['error'], $n['warn'] ),
		);
	}

	/**
	 * Uloží nastavenie prepojenia a spustí synchronizáciu.
	 */
	public static function post_cennik_save(): void {
		check_admin_referer( 'rzv_cennik_save' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Nedostatočné oprávnenia.' );
		}
		$map = array();
		foreach ( (array) wp_unslash( $_POST['map'] ?? array() ) as $ref => $mode ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- kľúč aj hodnota sa overujú voči pevnému vzoru a zoznamu režimov.
			if ( preg_match( '/^[kp]:\d+$/', (string) $ref ) && isset( Cennik::MODES[ (string) $mode ] ) ) {
				$map[ (string) $ref ] = (string) $mode;
			}
		}
		$cfg = array(
			'enabled'   => empty( $_POST['enabled'] ) ? 0 : 1,
			'direction' => 'pull' === sanitize_key( wp_unslash( $_POST['direction'] ?? '' ) ) ? 'pull' : 'both',
			'auto_new'  => empty( $_POST['auto_new'] ) ? 0 : 1,
			'map'       => $map,
			'skip'      => Cennik::config()['skip'],
		);
		if ( ! empty( $_POST['take_sent'] ) && Cennik::available() ) {
			$take        = array_map( 'intval', (array) wp_unslash( $_POST['take'] ?? array() ) );
			$cfg['skip'] = array_values( array_diff( array_keys( Cennik::items() ), $take ) );
		}
		update_option( Cennik::OPTION, $cfg, false );
		if ( ! $cfg['enabled'] ) {
			Tree::bump();
			self::back_cennik( 'saved', 'Uložené. Preberanie z cenníka je vypnuté – existujúce služby ostali, len sa neaktualizujú.' );
		}
		[$k, $t] = self::sync_message( Cennik::sync() );
		self::back_cennik( $k, $t );
	}

	/**
	 * Ručná synchronizácia (preberie aj nové riadky).
	 */
	public static function post_cennik_sync(): void {
		check_admin_referer( 'rzv_cennik_sync' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Nedostatočné oprávnenia.' );
		}
		[$k, $t] = self::sync_message( Cennik::sync( true ) );
		self::back_cennik( $k, $t );
	}

	/**
	 * Pridá vlastnú službu do cenníka.
	 */
	public static function post_cennik_add(): void {
		check_admin_referer( 'rzv_cennik_add' );
		if ( ! current_user_can( 'rzv_manage' ) ) {
			wp_die( 'Nedostatočné oprávnenia.' );
		}
		$res = Cennik::add_to_cennik( absint( wp_unslash( $_GET['id'] ?? 0 ) ) );
		if ( is_wp_error( $res ) ) {
			wp_die( esc_html( $res->get_error_message() ) );
		}
		Tree::bump();
		wp_safe_redirect( admin_url( 'admin.php?page=rzv-health' ) );
		exit;
	}

	/**
	 * Odpojí službu alebo doplnok od cenníka.
	 */
	public static function post_unlink(): void {
		check_admin_referer( 'rzv_unlink' );
		if ( ! current_user_can( 'rzv_manage' ) ) {
			wp_die( 'Nedostatočné oprávnenia.' );
		}
		$table = 'addons' === sanitize_key( wp_unslash( $_GET['table'] ?? '' ) ) ? 'addons' : 'services';
		$id    = absint( wp_unslash( $_GET['id'] ?? 0 ) );
		Cennik::unlink( $table, $id );
		Tree::bump();
		$row  = Db::row( $table, $id );
		$page = 'addons' === $table ? 'rzv-addons' : ( $row && 'rental' === $row['kind'] ? 'rzv-rentals' : 'rzv-services' );
		wp_safe_redirect( admin_url( 'admin.php?page=' . $page . '&edit=' . $id . '&msg=saved' ) );
		exit;
	}

	/* ---------- Import a export ---------- */

	/**
	 * Obrazovka Import a export.
	 */
	public static function render_tools(): void {
		$msgs = array(
			'imported' => array( 'success', 'Import hotový.' ),
			'nofile'   => array( 'error', 'Nevybrali ste súbor.' ),
			'bad'      => array( 'error', 'Súbor nie je export katalógu rezervácií.' ),
		);
		$msg  = sanitize_key( wp_unslash( $_GET['msg'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- iba zobrazenie hlášky.
		$post = esc_url( admin_url( 'admin-post.php' ) );
		echo '<div class="wrap rzv-admin"><h1>Import a export</h1>';
		if ( isset( $msgs[ $msg ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $msgs[ $msg ][0] ) . ' is-dismissible"><p>' . esc_html( $msgs[ $msg ][1] ) . '</p></div>';
		}
		echo '<div class="card" style="max-width:760px"><h2>Export kategórií, služieb a ich nastavení</h2>';
		echo '<p><strong>Úplný export (JSON)</strong> – kategórie, služby, prenájmy, doplnky, otázky, miestnosti a prístroje aj so všetkými väzbami (kto čo robí, ktoré doplnky a otázky patria ku ktorej službe). Slúži ako záloha alebo na prenos na iný web.</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rzv_export_catalog&format=json' ), 'rzv_export_catalog' ) ) . '">Stiahnuť JSON</a></p>';
		echo '<p><strong>Tabuľka služieb (CSV pre Excel)</strong> – prehľad: kategória, názov, trvanie, cena, pracovníci, doplnky, stav.</p>';
		echo '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rzv_export_catalog&format=csv' ), 'rzv_export_catalog' ) ) . '">Stiahnuť CSV</a></p></div>';

		echo '<div class="card" style="max-width:760px"><h2>Import (JSON)</h2><p>Nahrá úplný export. Záznamy s rovnakým ID sa prepíšu, nové sa pridajú, nič sa nemaže. Rezervácie a zákazníci sa nemenia.</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . $post . '" onsubmit="return confirm(\'Importovať katalóg? Záznamy s rovnakým ID sa prepíšu.\')"><input type="hidden" name="action" value="rzv_import_catalog">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $post je esc_url() vyššie.
		wp_nonce_field( 'rzv_import_catalog' );
		echo '<p><input type="file" name="file" accept=".json,application/json" required></p><p><button class="button">Importovať</button></p></form></div>';
		echo '<div class="card" style="max-width:760px"><h2>Ďalšie exporty</h2><p>Zákazníci: <a href="admin.php?page=rzv-customers">Zákazníci → Export CSV</a>. Rezervácie: <a href="admin.php?page=rzv-bookings">Zoznam rezervácií → Export</a>.'
			. ( Cennik::available() ? ' Cenník: <a href="admin.php?page=bs-cennik-nastroje">Cenník → Nástroje</a>.' : '' ) . '</p></div></div>';
	}

	/**
	 * Stiahne export katalógu (JSON alebo CSV).
	 */
	public static function post_export_catalog(): void {
		global $wpdb;
		check_admin_referer( 'rzv_export_catalog' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Nedostatočné oprávnenia.' );
		}
		$csv = 'csv' === sanitize_key( wp_unslash( $_GET['format'] ?? '' ) );
		nocache_headers();
		header( 'Content-Type: ' . ( $csv ? 'text/csv' : 'application/json' ) . '; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=rezervacie-sluzby-' . wp_date( 'Y-m-d' ) . ( $csv ? '.csv' : '.json' ) );
		if ( ! $csv ) {
			$data = array(
				'format'   => 'rezervacie-katalog',
				'version'  => REZERVACIE_VERSION,
				'exported' => wp_date( 'c' ),
				'site'     => home_url( '/' ),
				'workers'  => array_map(
					fn( $w ) => array(
						'id'         => (int) $w['id'],
						'name'       => $w['name'],
						'skill_mode' => $w['skill_mode'],
					),
					Db::all( 'workers', '1=1', 'id ASC' )
				),
				'tables'   => array(),
			);
			foreach ( self::EXPORT_TABLES as $t ) {
				$data['tables'][ $t ] = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', Db::t( $t ) ), ARRAY_A ) ?: array();
			}
			echo wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON súbor na stiahnutie.
			exit;
		}
		$cats    = array();
		$parents = array();
		foreach ( Db::all( 'categories' ) as $c ) {
			$cats[ (int) $c['id'] ]    = $c['name'];
			$parents[ (int) $c['id'] ] = (int) $c['parent_id'];
		}
		$names = fn( string $table, string $col = 'name' ) => array_column( Db::all( $table, '1=1', 'id ASC' ), $col, 'id' );
		$wn    = $names( 'workers' );
		$an    = $names( 'addons' );
		$rn    = $names( 'resources' );
		$sw    = Db::pivot_map( 'service_worker', 'service_id', 'worker_id' );
		$sa    = Addons::map();
		$sr    = Db::pivot_map( 'service_resource', 'service_id', 'resource_id' );
		$pick  = fn( array $ids, array $map ) => implode( ', ', array_intersect_key( $map, array_flip( $ids ) ) );
		$out   = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CSV export sa zapisuje priamo do výstupného prúdu php://output.
		fputcsv( $out, array( 'ID', 'Druh', 'Kategória', 'Podkategória', 'Názov', 'Popis', 'Trvanie (min)', 'Pred (min)', 'Po (min)', 'Cena', 'Cena od', 'Záloha', 'Kapacita', 'Pracovníci', 'Doplnky', 'Miestnosti / prístroje', 'Otázky', 'Autom. potvrdenie', 'Vo formulári', 'Aktívna', 'Zdroj', 'Riadok cenníka' ), ';' );
		foreach ( Db::all( 'services', '1=1', 'category_id ASC, priority DESC, name ASC' ) as $s ) {
			$cid = (int) $s['category_id'];
			$par = $parents[ $cid ] ?? 0;
			fputcsv(
				$out,
				array(
					$s['id'],
					'rental' === $s['kind'] ? 'prenájom' : 'služba',
					$par ? ( $cats[ $par ] ?? '' ) : ( $cats[ $cid ] ?? '' ),
					$par ? ( $cats[ $cid ] ?? '' ) : '',
					$s['name'],
					$s['description'],
					$s['duration'],
					$s['buffer_before'],
					$s['buffer_after'],
					number_format( (float) $s['price'], 2, ',', '' ),
					$s['price_from'] ? 'áno' : 'nie',
					number_format( (float) $s['deposit'], 2, ',', '' ),
					$s['capacity'],
					$pick( $sw[ (int) $s['id'] ] ?? array(), $wn ),
					$pick( $sa[ (int) $s['id'] ] ?? array(), $an ),
					$pick( $sr[ (int) $s['id'] ] ?? array(), $rn ),
					implode( ', ', array_column( \Rezervacie\Fields::for_service( (int) $s['id'] ), 'label' ) ),
					$s['auto_confirm'] ? 'áno' : 'nie',
					$s['visible'] ? 'áno' : 'nie',
					$s['active'] ? 'áno' : 'nie',
					$s['cennik_id'] ? 'cenník' : 'vlastná',
					$s['cennik_id'],
				),
				';'
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- uzatvorenie výstupného prúdu php://output.
		exit;
	}

	/**
	 * Importuje úplný export katalógu (JSON).
	 */
	public static function post_import_catalog(): void {
		global $wpdb;
		check_admin_referer( 'rzv_import_catalog' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Nedostatočné oprávnenia.' );
		}
		$back = fn( string $msg ) => admin_url( 'admin.php?page=rzv-tools&msg=' . $msg );
		$file = isset( $_FILES['file']['tmp_name'] ) ? sanitize_text_field( wp_unslash( $_FILES['file']['tmp_name'] ) ) : '';
		if ( ! $file || ! is_uploaded_file( $file ) ) {
			wp_safe_redirect( $back( 'nofile' ) );
			exit;
		}
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- čítanie práve nahraného lokálneho súboru.
		if ( ! is_array( $data ) || 'rezervacie-katalog' !== ( $data['format'] ?? '' ) || ! is_array( $data['tables'] ?? null ) ) {
			wp_safe_redirect( $back( 'bad' ) );
			exit;
		}
		$workers = array_map( 'intval', array_column( Db::all( 'workers', '1=1', 'id ASC' ), 'id' ) );
		foreach ( self::EXPORT_TABLES as $t ) {
			$rows = (array) ( $data['tables'][ $t ] ?? array() );
			$cols = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', Db::t( $t ) ) );
			foreach ( $rows as $row ) {
				$row = array_intersect_key( (array) $row, array_flip( $cols ) );
				if ( isset( $row['worker_id'] ) && ! in_array( (int) $row['worker_id'], $workers, true ) ) {
					continue; // Pracovník na tomto webe neexistuje.
				}
				if ( $row ) {
					$wpdb->replace( Db::t( $t ), $row );
				}
			}
		}
		foreach ( (array) ( $data['workers'] ?? array() ) as $w ) {
			if ( in_array( (int) ( $w['id'] ?? 0 ), $workers, true ) && isset( Skills::MODES[ $w['skill_mode'] ?? '' ] ) ) {
				$wpdb->update( Db::t( 'workers' ), array( 'skill_mode' => $w['skill_mode'] ), array( 'id' => (int) $w['id'] ) );
			}
		}
		Skills::rebuild();
		Tree::bump();
		wp_safe_redirect( $back( 'imported' ) );
		exit;
	}
}
