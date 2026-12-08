<?php
/**
 * Administrácia: editor Služby a kategórie, prepojenie s cenníkom, kontrola úplnosti, import a export.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Admin;

use Prenota\Core\Storage\Repository\CatalogAdminRepository;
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
			$title = __( 'Services and categories', 'rezervacie' );
			add_submenu_page( 'rzv-calendar', $title, $title, $cap, 'rzv-catalog', array( self::class, 'render_catalog' ) );
			return;
		}
		$n      = Health::counts();
		$bubble = $n['error'] + $n['warn'] ? ' <span class="awaiting-mod">' . (int) ( $n['error'] + $n['warn'] ) . '</span>' : '';
		add_submenu_page( 'rzv-calendar', __( 'Check – what is missing', 'rezervacie' ), __( 'Check', 'rezervacie' ) . $bubble, $cap, 'rzv-health', array( self::class, 'render_health' ) );
		$cennik_title = __( 'Price list connection', 'rezervacie' );
		add_submenu_page( 'rzv-calendar', $cennik_title, $cennik_title, 'manage_options', 'rzv-cennik', array( self::class, 'render_cennik' ) );
		$tools_title = __( 'Import and export', 'rezervacie' );
		add_submenu_page( 'rzv-calendar', $tools_title, $tools_title, 'manage_options', 'rzv-tools', array( self::class, 'render_tools' ) );
	}

	/**
	 * Skript a štýl editora Služby a kategórie.
	 */
	public static function assets(): void {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- iba zistenie aktuálnej stránky administrácie.
		if ( 'rzv-catalog' !== $page ) {
			return;
		}
		wp_enqueue_style( 'rzv-catalog', REZERVACIE_URL . 'admin-ui/catalog.css', array( 'dashicons' ), REZERVACIE_VERSION );
		wp_enqueue_script( 'rzv-catalog', REZERVACIE_URL . 'admin-ui/catalog.js', array( 'wp-i18n' ), REZERVACIE_VERSION, true );
		wp_set_script_translations( 'rzv-catalog', 'rezervacie', REZERVACIE_DIR . 'languages' );
		// Odkazy sú šablóny relatívne k wp-admin; {page} a {id} doplní skript.
		$host = array(
			'api'   => esc_url_raw( rest_url( 'rzv/v1' ) ),
			'nonce' => wp_create_nonce( 'wp_rest' ),
			// Ako wp.apiFetch: poznámky a chyby z REST v jazyku používateľa.
			'query' => '?_locale=user',
			'links' => array(
				'detail' => 'admin.php?page={page}&edit={id}',
				'health' => 'admin.php?page=rzv-health',
				'tools'  => 'admin.php?page=rzv-tools',
			),
		);
		wp_add_inline_script( 'rzv-catalog', 'window.rzvCatalog = ' . wp_json_encode( Tree::get(), JSON_UNESCAPED_UNICODE ) . ";\nwindow.rzvCatalogHost = " . wp_json_encode( $host ) . ';', 'before' );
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
		if ( empty( $row['cennik_id'] ) ) {
			return '';
		}
		/* translators: %d: price list row number */
		$title = sprintf( __( 'Linked to price list, row %d', 'rezervacie' ), (int) $row['cennik_id'] );
		return ' <span class="rzv-src" title="' . esc_attr( $title ) . '">' . esc_html__( 'price list', 'rezervacie' ) . '</span>';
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
			? __( 'A change to the name, price, or duration also writes to the price list on the site.', 'rezervacie' )
			: ( Cennik::enabled() ? __( 'The name and price come from the price list. Change them there. Add the duration here while it is missing from the price list.', 'rezervacie' ) : __( 'The connection to the price list is off.', 'rezervacie' ) );
		/* translators: %d: price list row number */
		$row_note = sprintf( __( 'row %d', 'rezervacie' ), (int) $row['cennik_id'] );
		if ( '' !== (string) ( $row['price_text'] ?? '' ) ) {
			/* translators: 1: row note (e.g. "row 12"), 2: price shown in the price list */
			$row_note = sprintf( __( '%1$s, price in price list: "%2$s"', 'rezervacie' ), $row_note, esc_html( $row['price_text'] ) );
		}
		$confirm = __( 'Unlink from the price list? The record stays as its own and stops updating.', 'rezervacie' );
		return '<div class="notice notice-info inline"><p><strong>' . esc_html__( 'Linked to price list', 'rezervacie' ) . '</strong> (' . $row_note . '). ' . esc_html( $text )
			. ' <a href="' . esc_url( $unlink ) . '" onclick="return confirm(\'' . esc_js( $confirm ) . '\')">' . esc_html__( 'Unlink', 'rezervacie' ) . '</a></p></div>';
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
					$s['active'] ? '' : ' <em>' . esc_html__( '(inactive)', 'rezervacie' ) . '</em>'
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
				'<li class="rzv-skills__cat"><label><input type="checkbox" class="rzv-skills__catbox" name="f[rules][cat][]" value="%d"%s> <strong>%s</strong> <span class="rzv-muted">%s</span></label><ul>%s</ul></li>',
				(int) $c['id'],
				checked( in_array( (int) $c['id'], $rules['cat'], true ), true, false ),
				esc_html( $c['name'] ),
				esc_html__( '– whole category', 'rezervacie' ),
				$inner
			);
		};
		$h     = '<div class="rzv-skills" data-mode="#rzv-f-skill_mode"><p class="rzv-skills__legend"></p><ul>';
		foreach ( $tree['categories'] as $c ) {
			$h .= $cat( $c );
		}
		if ( $tree['uncategorized'] ) {
			$h .= '<li class="rzv-skills__cat"><strong>' . esc_html__( 'No category', 'rezervacie' ) . '</strong><ul>' . $svc( $tree['uncategorized'] ) . '</ul></li>';
		}
		return $h . '</ul></div>';
	}

	/* ---------- Služby a kategórie ---------- */

	/**
	 * Obrazovka editora – obsah vykreslí admin-ui/catalog.js.
	 */
	public static function render_catalog(): void {
		echo '<div class="wrap rzc-wrap"><div id="rzc-app"><p>' . esc_html__( 'Loading services…', 'rezervacie' ) . '</p></div><noscript>' . esc_html__( 'Editing services needs JavaScript.', 'rezervacie' ) . '</noscript></div>';
	}

	/* ---------- Kontrola ---------- */

	/**
	 * Obrazovka Kontrola: zoznam nedostatkov s rýchlym doplnením trvania a ceny.
	 */
	public static function render_health(): void {
		$issues = Health::issues( true );
		$types  = array(
			'service'  => __( 'Service', 'rezervacie' ),
			'addon'    => __( 'Add-on', 'rezervacie' ),
			'worker'   => __( 'Staff member', 'rezervacie' ),
			'field'    => __( 'Question', 'rezervacie' ),
			'category' => __( 'Category', 'rezervacie' ),
			'cennik'   => __( 'Price list', 'rezervacie' ),
			'settings' => __( 'Setting', 'rezervacie' ),
		);
		echo '<div class="wrap rzv-admin"><h1>' . esc_html__( 'Check – what is missing', 'rezervacie' ) . '</h1>';
		echo '<p class="description">' . esc_html__( 'The system continuously checks services, rentals, add-ons, questions, staff members, and the price list connection. Add a missing duration or price here.', 'rezervacie' ) . '</p>';
		if ( ! $issues ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Everything is fine. Nothing is missing.', 'rezervacie' ) . '</p></div></div>';
			return;
		}
		foreach ( Health::levels() as $level => $label ) {
			$rows = array_filter( $issues, fn( $i ) => $i['level'] === $level );
			if ( ! $rows ) {
				continue;
			}
			printf( '<h2 class="rzv-health__h rzv-health__h--%s">%s <span class="count">(%d)</span></h2>', esc_attr( $level ), esc_html( $label ), count( $rows ) );
			echo '<table class="widefat striped rzv-table rzv-health"><thead><tr><th style="width:110px">' . esc_html__( 'What', 'rezervacie' ) . '</th><th style="width:28%">' . esc_html__( 'Name', 'rezervacie' ) . '</th><th>' . esc_html__( 'Problem', 'rezervacie' ) . '</th><th style="width:230px">' . esc_html__( 'Fix', 'rezervacie' ) . '</th></tr></thead><tbody>';
			foreach ( $rows as $i ) {
				$quick = '';
				if ( $i['quick'] ) {
					$quick = sprintf(
						'<form class="rzv-quickfix" data-type="%s" data-id="%d" data-field="%s"><input type="number" min="0" step="%s" class="small-text" required> %s <button class="button button-small button-primary">%s</button></form>',
						esc_attr( $i['type'] ),
						(int) $i['id'],
						esc_attr( $i['quick'] ),
						'duration' === $i['quick'] ? '5' : '0.01',
						'duration' === $i['quick'] ? 'min' : esc_html( Settings::get( 'currency' ) ),
						esc_html__( 'Save', 'rezervacie' )
					);
				}
				$link = $i['url'] ? '<a class="button button-small" href="' . esc_url( $i['url'] ) . '">' . ( 'not_in_cennik' === $i['code'] ? esc_html__( 'Add to price list', 'rezervacie' ) : esc_html__( 'Open', 'rezervacie' ) ) . '</a>' : '';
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
		echo '<div class="wrap rzv-admin"><h1>' . esc_html__( 'Price list connection', 'rezervacie' ) . '</h1>';
		$msg = sanitize_key( wp_unslash( $_GET['msg'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- iba zobrazenie hlášky.
		$err = get_transient( 'rzv_cennik_msg_' . get_current_user_id() );
		if ( $err ) {
			delete_transient( 'rzv_cennik_msg_' . get_current_user_id() );
			echo '<div class="notice notice-' . ( 'synced' === $msg || 'saved' === $msg ? 'success' : 'error' ) . ' is-dismissible"><p>' . esc_html( $err ) . '</p></div>';
		}
		if ( ! Cennik::available() ) {
			/* translators: %s: link to the Services and categories page */
			$notice = sprintf( __( 'The Listino plugin is not active on this site. Add services and categories manually in %s.', 'rezervacie' ), '<a href="admin.php?page=rzv-catalog">' . esc_html__( 'Services and categories', 'rezervacie' ) . '</a>' );
			echo '<div class="notice notice-warning inline"><p>' . $notice . '</p></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $notice je zložené vyššie z esc_html() a pevného odkazu.
			return;
		}
		$cfg  = Cennik::config();
		$last = get_option( 'rzv_cennik_last' );
		if ( ! Cennik::writable() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Listino (BS Cenník) is an older version. It has no "Duration" column and no write-back. Update it to version 2.3 or later.', 'rezervacie' ) . '</p></div>';
		}
		/* translators: %s: link to the Check page */
		$intro = sprintf( __( 'You can take categories, services, prices, and duration from the price list on the site. %s shows what is missing: duration, a price as a number, or a staff member. Add it here. You can keep adding custom services outside the price list. Sync does not change them.', 'rezervacie' ), '<a href="admin.php?page=rzv-health">' . esc_html__( 'Check', 'rezervacie' ) . '</a>' );
		echo '<p class="description" style="max-width:820px">' . $intro . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $intro je zložené vyššie z esc_html() a pevného odkazu.
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="rzv_cennik_save">';
		wp_nonce_field( 'rzv_cennik_save' );
		echo '<table class="form-table" role="presentation"><tbody>';
		printf( '<tr><th scope="row">%s</th><td><label><input type="checkbox" name="enabled" value="1"%s> %s</label></td></tr>', esc_html__( 'Take from price list', 'rezervacie' ), checked( (bool) $cfg['enabled'], true, false ), esc_html__( 'Enabled', 'rezervacie' ) );
		echo '<tr><th scope="row">' . esc_html__( 'Direction', 'rezervacie' ) . '</th><td>';
		foreach ( array(
			'both' => __( 'Both directions. A change to the name, price, or duration in bookings also writes to the price list. Recommended.', 'rezervacie' ),
			'pull' => __( 'From price list to bookings only. You cannot change the name and price of linked services here.', 'rezervacie' ),
		) as $k => $l ) {
			printf( '<p><label><input type="radio" name="direction" value="%s"%s> %s</label></p>', esc_attr( $k ), checked( $cfg['direction'], $k, false ), esc_html( $l ) );
		}
		echo '</td></tr>';
		printf(
			'<tr><th scope="row">%s</th><td><label><input type="checkbox" name="auto_new" value="1"%s> %s</label><p class="description">%s</p></td></tr>',
			esc_html__( 'New rows', 'rezervacie' ),
			checked( (bool) $cfg['auto_new'], true, false ),
			esc_html__( 'Take new price list rows as services right away', 'rezervacie' ),
			esc_html__( 'While they have no duration or staff member, customers do not see them. Check flags them.', 'rezervacie' )
		);
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'What to take from the price list', 'rezervacie' ) . '</h2><p class="description" style="max-width:820px">' . esc_html__( 'Set the mode for the whole group. To skip a row, clear its checkbox in the "rows" list. It stays in the price list but does not appear in bookings, for example a gift voucher.', 'rezervacie' ) . '</p>';
		echo '<input type="hidden" name="take_sent" value="1"><table class="widefat striped rzv-table" style="max-width:820px"><thead><tr><th>' . esc_html__( 'Price list category / subcategory', 'rezervacie' ) . '</th><th>' . esc_html__( 'Rows', 'rezervacie' ) . '</th><th>' . esc_html__( 'Take as', 'rezervacie' ) . '</th></tr></thead><tbody>';
		foreach ( Cennik::groups() as $g ) {
			$rows = '';
			$off  = 0;
			foreach ( $g['items'] as $it ) {
				$skipped = in_array( (int) $it['id'], $cfg['skip'], true );
				$off    += $skipped ? 1 : 0;
				$rows   .= sprintf( '<label style="display:block;margin:3px 0"><input type="checkbox" name="take[]" value="%d"%s> %s <span class="rzv-muted">%s</span></label>', (int) $it['id'], checked( $skipped, false, false ), esc_html( Cennik::item_name( $it ) ), esc_html( (string) $it['cena'] ) );
			}
			$summary = esc_html__( 'rows', 'rezervacie' );
			if ( $off ) {
				/* translators: %d: number of skipped rows */
				$summary .= esc_html( sprintf( __( ', skipped: %d', 'rezervacie' ), $off ) );
			}
			$rows = $rows ? '<details' . ( $off ? ' open' : '' ) . ' style="margin-top:4px"><summary class="rzv-muted" style="cursor:pointer">' . $summary . '</summary>' . $rows . '</details>' : '';
			echo '<tr><td>' . ( $g['parent'] ? '&nbsp;&nbsp;&nbsp;↳ ' : '<strong>' ) . esc_html( $g['name'] ) . ( $g['parent'] ? '' : '</strong>' ) . $rows . '</td><td>' . (int) $g['count'] . '</td><td><select name="map[' . esc_attr( $g['ref'] ) . ']">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $rows je zložené z escapovaných častí.
			if ( $g['parent'] ) {
				/* translators: %s: category sync mode name */
				printf( '<option value=""%s>%s</option>', selected( $g['explicit'], false, false ), esc_html( sprintf( __( 'as category (%s)', 'rezervacie' ), Cennik::modes()[ $g['mode'] ] ) ) );
			}
			foreach ( Cennik::modes() as $k => $l ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( $g['explicit'] && $g['mode'] === $k, true, false ), esc_html( $l ) );
			}
			echo '</select></td></tr>';
		}
		echo '</tbody></table>';
		submit_button( __( 'Save and sync', 'rezervacie' ) );
		echo '</form>';

		if ( is_array( $last ) ) {
			$s = $last['stats'];
			printf(
				'<p class="rzv-muted">%s</p>',
				esc_html(
					sprintf(
						/* translators: 1: date and time of the last sync, 2: new services, 3: new add-ons, 4: new categories, 5: updated records, 6: records written to the price list */
						__( 'Last sync: %1$s. New services: %2$d. New add-ons: %3$d. New categories: %4$d. Updated: %5$d. Written to price list: %6$d.', 'rezervacie' ),
						wp_date( 'j. n. Y H:i', (int) $last['time'] ),
						(int) $s['created'],
						(int) $s['addons'],
						(int) $s['categories'],
						(int) $s['updated'],
						(int) $s['pushed']
					)
				)
			);
		}
		if ( $cfg['enabled'] ) {
			echo '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rzv_cennik_sync' ), 'rzv_cennik_sync' ) ) . '">' . esc_html__( 'Sync now', 'rezervacie' ) . '</a> ';
			echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=bs-cennik' ) ) . '">' . esc_html__( 'Open price list', 'rezervacie' ) . '</a> <a class="button" href="admin.php?page=rzv-health">' . esc_html__( 'Check – what is missing', 'rezervacie' ) . '</a></p>';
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
			sprintf(
				/* translators: 1: new services, 2: new add-ons, 3: updated records, 4: removed records, 5: errors found, 6: warnings found */
				__( 'Synced. New services: %1$d. New add-ons: %2$d. Updated: %3$d. Removed: %4$d. Check found %5$d errors and %6$d warnings.', 'rezervacie' ),
				$res['created'],
				$res['addons'],
				$res['updated'],
				$res['removed'],
				$n['error'],
				$n['warn']
			),
		);
	}

	/**
	 * Uloží nastavenie prepojenia a spustí synchronizáciu.
	 */
	public static function post_cennik_save(): void {
		check_admin_referer( 'rzv_cennik_save' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'rezervacie' ) );
		}
		$map = array();
		foreach ( (array) wp_unslash( $_POST['map'] ?? array() ) as $ref => $mode ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- kľúč aj hodnota sa overujú voči pevnému vzoru a zoznamu režimov.
			if ( preg_match( '/^[kp]:\d+$/', (string) $ref ) && isset( Cennik::modes()[ (string) $mode ] ) ) {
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
			self::back_cennik( 'saved', __( 'Saved. Taking from the price list is off. Existing services stay. They no longer update.', 'rezervacie' ) );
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
			wp_die( esc_html__( 'Insufficient permissions.', 'rezervacie' ) );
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
			wp_die( esc_html__( 'Insufficient permissions.', 'rezervacie' ) );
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
			wp_die( esc_html__( 'Insufficient permissions.', 'rezervacie' ) );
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
			'imported' => array( 'success', __( 'Import complete.', 'rezervacie' ) ),
			'nofile'   => array( 'error', __( 'You did not select a file.', 'rezervacie' ) ),
			'bad'      => array( 'error', __( 'The file is not a booking catalog export.', 'rezervacie' ) ),
		);
		$msg  = sanitize_key( wp_unslash( $_GET['msg'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- iba zobrazenie hlášky.
		$post = esc_url( admin_url( 'admin-post.php' ) );
		echo '<div class="wrap rzv-admin"><h1>' . esc_html__( 'Import and export', 'rezervacie' ) . '</h1>';
		if ( isset( $msgs[ $msg ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $msgs[ $msg ][0] ) . ' is-dismissible"><p>' . esc_html( $msgs[ $msg ][1] ) . '</p></div>';
		}
		echo '<div class="card" style="max-width:760px"><h2>' . esc_html__( 'Export categories, services, and settings', 'rezervacie' ) . '</h2>';
		echo '<p><strong>' . esc_html__( 'Full export (JSON)', 'rezervacie' ) . '</strong> – ' . esc_html__( 'categories, services, rentals, add-ons, questions, rooms, and equipment, with all links (who does what, and which add-ons and questions belong to which service). Use it as a backup or to move to another site.', 'rezervacie' ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rzv_export_catalog&format=json' ), 'rzv_export_catalog' ) ) . '">' . esc_html__( 'Download JSON', 'rezervacie' ) . '</a></p>';
		echo '<p><strong>' . esc_html__( 'Service table (CSV for Excel)', 'rezervacie' ) . '</strong> – ' . esc_html__( 'an overview: category, name, duration, price, staff members, add-ons, status.', 'rezervacie' ) . '</p>';
		echo '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rzv_export_catalog&format=csv' ), 'rzv_export_catalog' ) ) . '">' . esc_html__( 'Download CSV', 'rezervacie' ) . '</a></p></div>';

		echo '<div class="card" style="max-width:760px"><h2>' . esc_html__( 'Import (JSON)', 'rezervacie' ) . '</h2><p>' . esc_html__( 'This imports a full export. It overwrites records with the same ID. It adds new records. It deletes nothing. Bookings and customers do not change.', 'rezervacie' ) . '</p>';
		$import_confirm = __( 'Import the catalog? This overwrites records with the same ID.', 'rezervacie' );
		echo '<form method="post" enctype="multipart/form-data" action="' . $post . '" onsubmit="return confirm(\'' . esc_js( $import_confirm ) . '\')"><input type="hidden" name="action" value="rzv_import_catalog">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $post je esc_url() vyššie.
		wp_nonce_field( 'rzv_import_catalog' );
		echo '<p><input type="file" name="file" accept=".json,application/json" required></p><p><button class="button">' . esc_html__( 'Import', 'rezervacie' ) . '</button></p></form></div>';
		$customers_link = '<a href="admin.php?page=rzv-customers">' . esc_html__( 'Customers, export CSV', 'rezervacie' ) . '</a>';
		$bookings_link  = '<a href="admin.php?page=rzv-bookings">' . esc_html__( 'Booking list, export', 'rezervacie' ) . '</a>';
		/* translators: 1: customers export link, 2: bookings export link */
		$more = sprintf( __( 'Customers: %1$s. Bookings: %2$s.', 'rezervacie' ), $customers_link, $bookings_link );
		if ( Cennik::available() ) {
			$cennik_link = '<a href="admin.php?page=bs-cennik-nastroje">' . esc_html__( 'Price list, tools', 'rezervacie' ) . '</a>';
			/* translators: %s: price list tools link */
			$more .= ' ' . sprintf( __( 'Price list: %s.', 'rezervacie' ), $cennik_link );
		}
		echo '<div class="card" style="max-width:760px"><h2>' . esc_html__( 'Other exports', 'rezervacie' ) . '</h2><p>' . $more . '</p></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $more je zložené vyššie z esc_html() a pevných odkazov.
	}

	/**
	 * Stiahne export katalógu (JSON alebo CSV).
	 */
	public static function post_export_catalog(): void {
		check_admin_referer( 'rzv_export_catalog' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'rezervacie' ) );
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
				$data['tables'][ $t ] = self::repo()->exportRows( $t );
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
		fputcsv(
			$out,
			array(
				'ID',
				__( 'Type', 'rezervacie' ),
				__( 'Category', 'rezervacie' ),
				__( 'Subcategory', 'rezervacie' ),
				__( 'Name', 'rezervacie' ),
				__( 'Description', 'rezervacie' ),
				__( 'Duration (min)', 'rezervacie' ),
				__( 'Before (min)', 'rezervacie' ),
				__( 'After (min)', 'rezervacie' ),
				__( 'Price', 'rezervacie' ),
				__( 'Price from', 'rezervacie' ),
				__( 'Deposit', 'rezervacie' ),
				__( 'Capacity', 'rezervacie' ),
				__( 'Staff members', 'rezervacie' ),
				__( 'Add-ons', 'rezervacie' ),
				__( 'Rooms / equipment', 'rezervacie' ),
				__( 'Questions', 'rezervacie' ),
				__( 'Auto-confirm', 'rezervacie' ),
				__( 'In form', 'rezervacie' ),
				__( 'Active', 'rezervacie' ),
				__( 'Source', 'rezervacie' ),
				__( 'Price list row', 'rezervacie' ),
			),
			';'
		);
		foreach ( Db::all( 'services', '1=1', 'category_id ASC, priority DESC, name ASC' ) as $s ) {
			$cid = (int) $s['category_id'];
			$par = $parents[ $cid ] ?? 0;
			fputcsv(
				$out,
				array(
					$s['id'],
					'rental' === $s['kind'] ? __( 'rental', 'rezervacie' ) : __( 'service', 'rezervacie' ),
					$par ? ( $cats[ $par ] ?? '' ) : ( $cats[ $cid ] ?? '' ),
					$par ? ( $cats[ $cid ] ?? '' ) : '',
					$s['name'],
					$s['description'],
					$s['duration'],
					$s['buffer_before'],
					$s['buffer_after'],
					number_format( (float) $s['price'], 2, ',', '' ),
					$s['price_from'] ? __( 'yes', 'rezervacie' ) : __( 'no', 'rezervacie' ),
					number_format( (float) $s['deposit'], 2, ',', '' ),
					$s['capacity'],
					$pick( $sw[ (int) $s['id'] ] ?? array(), $wn ),
					$pick( $sa[ (int) $s['id'] ] ?? array(), $an ),
					$pick( $sr[ (int) $s['id'] ] ?? array(), $rn ),
					implode( ', ', array_column( \Rezervacie\Fields::for_service( (int) $s['id'] ), 'label' ) ),
					$s['auto_confirm'] ? __( 'yes', 'rezervacie' ) : __( 'no', 'rezervacie' ),
					$s['visible'] ? __( 'yes', 'rezervacie' ) : __( 'no', 'rezervacie' ),
					$s['active'] ? __( 'yes', 'rezervacie' ) : __( 'no', 'rezervacie' ),
					$s['cennik_id'] ? __( 'price list', 'rezervacie' ) : __( 'custom', 'rezervacie' ),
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
		check_admin_referer( 'rzv_import_catalog' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'rezervacie' ) );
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
			$cols = self::repo()->columns( $t );
			foreach ( $rows as $row ) {
				$row = array_intersect_key( (array) $row, array_flip( $cols ) );
				if ( isset( $row['worker_id'] ) && ! in_array( (int) $row['worker_id'], $workers, true ) ) {
					continue; // Pracovník na tomto webe neexistuje.
				}
				if ( $row ) {
					self::repo()->replaceRow( $t, $row );
				}
			}
		}
		foreach ( (array) ( $data['workers'] ?? array() ) as $w ) {
			if ( in_array( (int) ( $w['id'] ?? 0 ), $workers, true ) && isset( Skills::modes()[ $w['skill_mode'] ?? '' ] ) ) {
				self::repo()->setWorkerSkillMode( (int) $w['id'], $w['skill_mode'] );
			}
		}
		Skills::rebuild();
		Tree::bump();
		wp_safe_redirect( $back( 'imported' ) );
		exit;
	}

	/**
	 * Repozitár importu a exportu katalógu.
	 */
	private static function repo(): CatalogAdminRepository {
		return \Rezervacie\Bridge\Wp::repo( CatalogAdminRepository::class );
	}
}
