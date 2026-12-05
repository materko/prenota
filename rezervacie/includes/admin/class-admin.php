<?php
/**
 * Administrácia pluginu – menu, definície CRUD stránok, assety a export CSV.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Admin;

use Rezervacie\Access;
use Rezervacie\Booking;
use Rezervacie\Customers;
use Rezervacie\Db;
use Rezervacie\Addons;
use Rezervacie\Fields;
use Rezervacie\Settings;
use Rezervacie\Skills;
use Rezervacie\Tags;

defined( 'ABSPATH' ) || exit;

/**
 * Registrácia administrácie rezervačného systému.
 */
class Admin {

	/**
	 * Vytvorené CRUD stránky podľa slugu (cache).
	 *
	 * @var array<string,Crud>
	 */
	private static array $cruds = array();

	/**
	 * Pripojí hooky administrácie (menu, assety, akcie admin-post) a inicializuje Commerce.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'admin_post_rzv_status', array( self::class, 'post_status' ) );
		add_action( 'admin_post_rzv_export', array( self::class, 'export_csv' ) );
		Commerce::init();
	}

	/**
	 * Vráti zoznam možností (ID => text) z tabuľky pre výberové polia.
	 *
	 * @param string $table Názov tabuľky (bez prefixu).
	 * @param string $label Stĺpec použitý ako text možnosti.
	 * @param string $where Pevná podmienka WHERE z kódu.
	 * @return array<int,string> Možnosti ID => text.
	 */
	private static function opts( string $table, string $label = 'name', string $where = '1=1' ): array {
		$out = array();
		foreach ( Db::all( $table, $where, $label . ' ASC, id ASC' ) as $r ) {
			$out[ $r['id'] ] = $r[ $label ];
		}
		return $out;
	}

	/**
	 * Vráti (a pri prvom volaní zostaví) všetky CRUD stránky pluginu.
	 *
	 * @return array<string,Crud> CRUD stránky podľa slugu.
	 */
	public static function cruds(): array {
		if ( self::$cruds ) {
			return self::$cruds;
		}
		$yes   = fn( $k ) => fn( $r ) => $r[ $k ] ? '✓' : '—';
		$money = fn( $k ) => fn( $r ) => esc_html( Settings::money( $r[ $k ] ) );

		$defs = array();

		$defs['rzv-services'] = array(
			'table'       => 'services',
			'title'       => 'Služby',
			'singular'    => 'služba',
			'order'       => 'priority DESC, name ASC',
			'search'      => array( 'name' ),
			'where'       => "kind = 'service'",
			'intro'       => 'Rýchle zadávanie a poradie: <a href="admin.php?page=rzv-catalog">Služby a kategórie</a>. Tu sú podrobné nastavenia jednej služby.',
			'before_save' => function ( $data, $id ) {
				$data['kind'] = 'service';
				return Catalog::guard_linked( 'services', $data, (int) $id ); },
			'after_save'  => fn( $id ) => Catalog::saved( 'services', (int) $id ),
			'columns'     => array(
				'name'         => array( 'Názov', fn( $r ) => esc_html( $r['name'] ) . Catalog::source_badge( $r ) ),
				'category_id'  => array( 'Kategória', fn( $r ) => esc_html( self::opts( 'categories' )[ $r['category_id'] ] ?? '—' ) ),
				'duration'     => array( 'Trvanie', fn( $r ) => (int) $r['duration'] ? (int) $r['duration'] . ' min' : '<span style="color:#b32d2e">chýba</span>' ),
				'price'        => array( 'Cena', fn( $r ) => ( $r['price_from'] ? 'od ' : '' ) . esc_html( Settings::money( $r['price'] ) ) ),
				'capacity'     => 'Kapacita',
				'workers'      => array( 'Pracovníci', fn( $r ) => esc_html( implode( ', ', array_intersect_key( self::opts( 'workers' ), array_flip( Db::pivot( 'service_worker', 'service_id', (int) $r['id'], 'worker_id' ) ) ) ) ) ?: '<span style="color:#b32d2e">žiadny – nedá sa rezervovať</span>' ),
				'auto_confirm' => array( 'Autom. potvrdenie', $yes( 'auto_confirm' ) ),
				'active'       => array( 'Aktívna', $yes( 'active' ) ),
			),
			'fields'      => array(
				array(
					'key'  => 'cennik_info',
					'type' => 'html',
					'html' => fn( $row ) => Catalog::linked_notice( 'services', $row ),
				),
				array(
					'key'      => 'name',
					'label'    => 'Názov',
					'required' => true,
				),
				array(
					'key'      => 'category_id',
					'label'    => 'Kategória',
					'type'     => 'select',
					'nullable' => true,
					'options'  => fn() => Catalog::category_options(),
				),
				array(
					'key'   => 'description',
					'label' => 'Popis',
					'type'  => 'textarea',
					'rows'  => 3,
				),
				array(
					'key'     => 'duration',
					'label'   => 'Trvanie',
					'type'    => 'number',
					'default' => 60,
					'min'     => 0,
					'step'    => 5,
					'suffix'  => 'min',
				),
				array(
					'key'     => 'buffer_before',
					'label'   => 'Prestávka pred',
					'type'    => 'number',
					'default' => 0,
					'min'     => 0,
					'step'    => 5,
					'suffix'  => 'min',
					'help'    => 'Príprava – v tomto čase nemôže mať pracovník inú rezerváciu.',
				),
				array(
					'key'     => 'buffer_after',
					'label'   => 'Prestávka po',
					'type'    => 'number',
					'default' => 0,
					'min'     => 0,
					'step'    => 5,
					'suffix'  => 'min',
					'help'    => 'Upratanie / dezinfekcia po službe.',
				),
				array(
					'key'     => 'price',
					'label'   => 'Cena',
					'type'    => 'money',
					'default' => 0,
				),
				array(
					'key'      => 'price_from',
					'label'    => 'Cena „od“',
					'type'     => 'checkbox',
					'cb_label' => 'Zobrazovať ako „od …“ (konečná cena sa určí na mieste)',
				),
				array(
					'key'     => 'deposit',
					'label'   => 'Požadovaná platba vopred',
					'type'    => 'money',
					'default' => 0,
					'help'    => 'Záloha pri online rezervácii (použije modul platieb).',
				),
				array(
					'key'     => 'capacity',
					'label'   => 'Kapacita',
					'type'    => 'number',
					'default' => 1,
					'min'     => 1,
					'help'    => 'Koľko zákazníkov naraz (skupinové lekcie, kurzy). 1 = individuálna služba.',
				),
				array(
					'key'     => 'workers',
					'label'   => 'Pracovníci',
					'type'    => 'multi',
					'options' => fn() => self::opts( 'workers' ),
					'pivot'   => array( 'service_worker', 'service_id', 'worker_id' ),
					'help'    => 'Platí pre pracovníkov s ručným výberom služieb. Ostatným sa služby prideľujú podľa pravidla „Čo robí“ v karte pracovníka.',
				),
				array(
					'key'     => 'addons',
					'label'   => 'Doplnkové služby',
					'type'    => 'multi',
					'options' => fn() => self::opts( 'addons' ),
					'pivot'   => array( 'service_addon', 'service_id', 'addon_id' ),
					'help'    => 'Doplnky s rozsahom „pri všetkých službách“ sa ponúknu aj bez zaškrtnutia.',
				),
				array(
					'key'     => 'resources',
					'label'   => 'Miestnosti / prístroje',
					'type'    => 'multi',
					'options' => fn() => self::opts( 'resources' ),
					'pivot'   => array( 'service_resource', 'service_id', 'resource_id' ),
					'help'    => 'Služba obsadí jednu jednotku každého zvoleného zdroja.',
				),
				array(
					'key'     => 'fields',
					'label'   => 'Otázky vo formulári',
					'type'    => 'multi',
					'options' => fn() => self::opts( 'fields', 'label', "applies = 'selected'" ),
					'pivot'   => array( 'service_field', 'service_id', 'field_id' ),
					'help'    => 'Otázky s rozsahom „pri všetkých službách“ sa zobrazia vždy.',
				),
				array(
					'key'      => 'auto_confirm',
					'label'    => 'Automatické potvrdenie',
					'type'     => 'checkbox',
					'default'  => 1,
					'cb_label' => 'Rezervácia sa potvrdí hneď (inak čaká na schválenie)',
				),
				array(
					'key'   => 'color',
					'label' => 'Farba v kalendári',
					'type'  => 'color',
				),
				array(
					'key'     => 'priority',
					'label'   => 'Priorita (poradie)',
					'type'    => 'number',
					'default' => 0,
					'help'    => 'Vyššie číslo = vyššie v zozname.',
				),
				array(
					'key'     => 'visible',
					'label'   => 'Zobraziť v online formulári',
					'type'    => 'checkbox',
					'default' => 1,
				),
				array(
					'key'     => 'active',
					'label'   => 'Aktívna',
					'type'    => 'checkbox',
					'default' => 1,
				),
			),
		);

		$defs['rzv-categories'] = array(
			'table'       => 'categories',
			'title'       => 'Kategórie',
			'singular'    => 'kategória',
			'order'       => 'priority DESC, name ASC',
			'intro'       => 'Poradie a rýchle úpravy: <a href="admin.php?page=rzv-catalog">Služby a kategórie</a>.',
			'after_save'  => fn() => Catalog::saved( 'categories', 0 ),
			'columns'     => array(
				'name'      => array( 'Názov', fn( $r ) => ( $r['parent_id'] ? '— ' : '' ) . esc_html( $r['name'] ) . ( $r['cennik_ref'] ? ' <span class="rzv-src" title="Prepojené s cenníkom">cenník</span>' : '' ) ),
				'parent_id' => array( 'Nadradená', fn( $r ) => esc_html( $r['parent_id'] ? ( self::opts( 'categories' )[ $r['parent_id'] ] ?? '?' ) : '—' ) ),
				'priority'  => 'Priorita',
				'visible'   => array( 'Zobraziť vo formulári', $yes( 'visible' ) ),
				'services'  => array( 'Služby', fn( $r ) => esc_html( implode( ', ', array_column( Db::all( 'services', 'category_id = ' . (int) $r['id'] ), 'name' ) ) ) ),
			),
			'fields'      => array(
				array(
					'key'      => 'name',
					'label'    => 'Názov',
					'required' => true,
				),
				array(
					'key'      => 'parent_id',
					'label'    => 'Nadradená kategória',
					'type'     => 'select',
					'nullable' => true,
					'options'  => fn() => self::opts( 'categories', 'name', 'parent_id IS NULL OR parent_id = 0' ),
					'help'     => 'Prázdne = hlavná kategória. Vyplnené = podkategória (vo formulári sa zobrazí ako nadpis skupiny služieb).',
				),
				array(
					'key'   => 'description',
					'label' => 'Popis',
					'type'  => 'textarea',
					'rows'  => 2,
				),
				array(
					'key'     => 'priority',
					'label'   => 'Priorita',
					'type'    => 'number',
					'default' => 0,
				),
				array(
					'key'     => 'visible',
					'label'   => 'Zobraziť v online formulári',
					'type'    => 'checkbox',
					'default' => 1,
				),
			),
			'before_save' => function ( $data, $id ) {
				$data['parent_id'] = (int) $data['parent_id'] && (int) $data['parent_id'] !== (int) $id ? (int) $data['parent_id'] : null;
				return $data;
			},
		);

		$defs['rzv-workers'] = array(
			'table'      => 'workers',
			'title'      => 'Pracovníci',
			'singular'   => 'pracovník',
			'order'      => 'priority DESC, name ASC',
			'search'     => array( 'name', 'email', 'phone' ),
			'columns'    => array(
				'name'     => 'Meno',
				'email'    => 'E-mail',
				'phone'    => 'Telefón',
				'services' => array( 'Čo robí', fn( $r ) => esc_html( Skills::describe( $r ) ) ),
				'hours'    => array( 'Pracovný čas', fn( $r ) => ! empty( json_decode( (string) $r['hours'], true )['custom'] ) ? 'vlastný' : 'prevádzky' ),
				'active'   => array( 'Aktívny', $yes( 'active' ) ),
			),
			'fields'     => array(
				array(
					'key'      => 'name',
					'label'    => 'Meno a priezvisko',
					'required' => true,
				),
				array(
					'key'   => 'email',
					'label' => 'E-mail',
					'type'  => 'email',
				),
				array(
					'key'   => 'phone',
					'label' => 'Telefón',
					'type'  => 'tel',
				),
				array(
					'key'   => 'description',
					'label' => 'Popis (zobrazí sa zákazníkom)',
					'type'  => 'textarea',
					'rows'  => 2,
				),
				array(
					'key'   => 'photo',
					'label' => 'Fotka',
					'type'  => 'media',
				),
				array(
					'key'      => 'user_id',
					'label'    => 'WP používateľ',
					'type'     => 'select',
					'nullable' => true,
					'options'  => fn() => self::users(),
					'help'     => 'Používateľ s rolou „Pracovník (rezervácie)“ uvidí po prihlásení len svoj kalendár a svoje rezervácie.',
				),
				array(
					'key'     => 'skill_mode',
					'label'   => 'Čo robí',
					'type'    => 'select',
					'options' => Skills::MODES,
					'default' => 'all',
					'help'    => '„Len vybrané“ = whitelist, „všetko okrem“ = blacklist. Zaškrtnutá kategória platí aj pre služby, ktoré do nej pribudnú neskôr (napr. z cenníka).',
				),
				array(
					'key'  => 'rules',
					'type' => 'html',
					'html' => fn( $row ) => Catalog::skills_tree( $row ),
				),
				array(
					'key'     => 'services',
					'label'   => 'Služby (ručný výber)',
					'type'    => 'multi',
					'options' => fn() => self::opts( 'services', 'name', "kind = 'service'" ),
					'pivot'   => array( 'service_worker', 'worker_id', 'service_id' ),
				),
				array(
					'key'   => 'hours',
					'label' => 'Pracovný čas',
					'type'  => 'hours',
				),
				array(
					'key'   => 'color',
					'label' => 'Farba v kalendári',
					'type'  => 'color',
				),
				array(
					'key'     => 'notify',
					'label'   => 'E-mail pri novej rezervácii',
					'type'    => 'checkbox',
					'default' => 1,
				),
				array(
					'key'     => 'priority',
					'label'   => 'Priorita',
					'type'    => 'number',
					'default' => 0,
					'help'    => 'Pri voľbe "ktokoľvek" dostane rezerváciu pracovník s vyššou prioritou.',
				),
				array(
					'key'     => 'visible',
					'label'   => 'Zobraziť v online formulári',
					'type'    => 'checkbox',
					'default' => 1,
				),
				array(
					'key'     => 'active',
					'label'   => 'Aktívny',
					'type'    => 'checkbox',
					'default' => 1,
				),
			),
			'after_save' => function ( $id, $data, $in ) {
				$rules = (array) ( $in['rules'] ?? array() );
				Skills::set_rules( (int) $id, (array) ( $rules['cat'] ?? array() ), (array) ( $rules['svc'] ?? array() ) );
				Catalog::saved( 'workers', (int) $id );
			},
		);

		$defs['rzv-addons'] = array(
			'table'       => 'addons',
			'title'       => 'Doplnkové služby',
			'singular'    => 'doplnková služba',
			'order'       => 'priority DESC, name ASC',
			'intro'       => 'Doplnky si zákazník pridá k hlavnej službe alebo prenájmu (predĺžia trvanie a zvýšia cenu). Môžu platiť pre všetky služby, všetky prenájmy, alebo len pre vybrané.',
			'before_save' => fn( $data, $id ) => Catalog::guard_linked( 'addons', $data, (int) $id ),
			'after_save'  => fn( $id ) => Catalog::saved( 'addons', (int) $id ),
			'columns'     => array(
				'name'     => array( 'Názov', fn( $r ) => esc_html( $r['name'] ) . Catalog::source_badge( $r ) ),
				'duration' => array( 'Trvanie', fn( $r ) => '+' . (int) $r['duration'] . ' min' ),
				'price'    => array( 'Cena', $money( 'price' ) ),
				'applies'  => array( 'Ponúka sa', fn( $r ) => esc_html( 'selected' === $r['applies'] ? implode( ', ', array_intersect_key( self::opts( 'services' ), array_flip( Db::pivot( 'service_addon', 'addon_id', (int) $r['id'], 'service_id' ) ) ) ) ?: '— nikde —' : Addons::APPLIES[ $r['applies'] ] ?? $r['applies'] ) ),
				'active'   => array( 'Aktívna', $yes( 'active' ) ),
			),
			'fields'      => array(
				array(
					'key'  => 'cennik_info',
					'type' => 'html',
					'html' => fn( $row ) => Catalog::linked_notice( 'addons', $row ),
				),
				array(
					'key'      => 'name',
					'label'    => 'Názov',
					'required' => true,
				),
				array(
					'key'   => 'description',
					'label' => 'Popis',
					'type'  => 'textarea',
					'rows'  => 2,
				),
				array(
					'key'     => 'applies',
					'label'   => 'Ponúka sa',
					'type'    => 'select',
					'options' => Addons::APPLIES,
					'default' => 'selected',
				),
				array(
					'key'     => 'duration',
					'label'   => 'Predĺženie',
					'type'    => 'number',
					'default' => 0,
					'min'     => 0,
					'step'    => 5,
					'suffix'  => 'min',
				),
				array(
					'key'     => 'price',
					'label'   => 'Cena',
					'type'    => 'money',
					'default' => 0,
				),
				array(
					'key'     => 'services',
					'label'   => 'Vybrané služby a prenájmy',
					'type'    => 'multi',
					'options' => fn() => self::opts( 'services' ),
					'pivot'   => array( 'service_addon', 'addon_id', 'service_id' ),
				),
				array(
					'key'     => 'priority',
					'label'   => 'Priorita',
					'type'    => 'number',
					'default' => 0,
				),
				array(
					'key'     => 'active',
					'label'   => 'Aktívna',
					'type'    => 'checkbox',
					'default' => 1,
				),
			),
		);

		$defs['rzv-resources'] = array(
			'table'    => 'resources',
			'title'    => 'Miestnosti, prístroje a predmety prenájmu',
			'singular' => 'miestnosť / prístroj / predmet',
			'order'    => 'name ASC',
			'intro'    => 'Blokácia služieb: ak dve služby používajú ten istý prístroj (napr. 1 laser), nedajú sa rezervovať naraz, ani keď ich robia rôzni pracovníci.',
			'columns'  => array(
				'name'     => 'Názov',
				'quantity' => 'Počet kusov',
				'services' => array( 'Služby', fn( $r ) => esc_html( implode( ', ', array_intersect_key( self::opts( 'services' ), array_flip( Db::pivot( 'service_resource', 'resource_id', (int) $r['id'], 'service_id' ) ) ) ) ) ),
				'active'   => array( 'Aktívna', $yes( 'active' ) ),
			),
			'fields'   => array(
				array(
					'key'      => 'name',
					'label'    => 'Názov',
					'required' => true,
				),
				array(
					'key'     => 'quantity',
					'label'   => 'Počet kusov',
					'type'    => 'number',
					'default' => 1,
					'min'     => 1,
				),
				array(
					'key'     => 'services',
					'label'   => 'Služby',
					'type'    => 'multi',
					'options' => fn() => self::opts( 'services' ),
					'pivot'   => array( 'service_resource', 'resource_id', 'service_id' ),
				),
				array(
					'key'     => 'active',
					'label'   => 'Aktívna',
					'type'    => 'checkbox',
					'default' => 1,
				),
			),
		);

		$defs['rzv-fields'] = array(
			'table'       => 'fields',
			'title'       => 'Otázky vo formulári',
			'singular'    => 'otázka',
			'order'       => 'priority DESC, id ASC',
			'intro'       => 'Otázky, ktoré zákazník vyplní pri rezervácii služby alebo prenájmu: otvorené (text, číslo, dátum), výberové (zoznam, prepínač, zaškrtávacie, áno/nie) a overovacie – potvrdenie zaškrtnutím, alebo výberová otázka s požadovanou odpoveďou (pri inej odpovedi sa rezervácia nedokončí a zákazník uvidí vašu správu).',
			'before_save' => function ( $data ) {
				$data['all_services'] = 'selected' === $data['applies'] ? 0 : 1;
				return $data;
			},
			'columns'     => array(
				'label'    => 'Otázka',
				'type'     => array( 'Typ', fn( $r ) => esc_html( Fields::TYPES[ $r['type'] ] ?? $r['type'] ) . ( '' !== (string) $r['expect'] || 'confirm' === $r['type'] ? ' <span class="rzv-src rzv-src--verify">overovacia</span>' : '' ) ),
				'required' => array( 'Povinná', fn( $r ) => $r['required'] || 'confirm' === $r['type'] ? '✓' : '—' ),
				'applies'  => array( 'Zobrazí sa', fn( $r ) => esc_html( Fields::APPLIES[ $r['applies'] ] ?? $r['applies'] ) ),
				'active'   => array( 'Aktívna', $yes( 'active' ) ),
			),
			'fields'      => array(
				array(
					'key'      => 'label',
					'label'    => 'Otázka',
					'required' => true,
				),
				array(
					'key'     => 'type',
					'label'   => 'Typ',
					'type'    => 'select',
					'options' => Fields::TYPES,
				),
				array(
					'key'   => 'options',
					'label' => 'Možnosti',
					'type'  => 'textarea',
					'rows'  => 4,
					'help'  => 'Pri výberových otázkach – jedna možnosť na riadok.',
				),
				array(
					'key'   => 'help',
					'label' => 'Vysvetlivka',
					'help'  => 'Malý text pod otázkou (nepovinné).',
				),
				array(
					'key'   => 'required',
					'label' => 'Povinná',
					'type'  => 'checkbox',
					'help'  => 'Typ „Potvrdenie zaškrtnutím“ je povinný vždy.',
				),
				array(
					'key'   => 'expect',
					'label' => 'Požadovaná odpoveď (overenie)',
					'help'  => 'Nepovinné, pre typy výber / prepínač / áno-nie. Napíšte presne jednu z možností (napr. <code>Nie</code>). Pri inej odpovedi sa online rezervácia nedokončí.',
				),
				array(
					'key'   => 'fail_message',
					'label' => 'Správa pri nesprávnej odpovedi',
					'help'  => 'Napr. „Pri tehotenstve ošetrenie nevykonávame. Zavolajte nám, poradíme inú procedúru.“',
				),
				array(
					'key'     => 'applies',
					'label'   => 'Zobrazí sa',
					'type'    => 'select',
					'options' => Fields::APPLIES,
					'default' => 'all',
				),
				array(
					'key'     => 'services',
					'label'   => 'Vybrané služby a prenájmy',
					'type'    => 'multi',
					'options' => fn() => self::opts( 'services' ),
					'pivot'   => array( 'service_field', 'field_id', 'service_id' ),
				),
				array(
					'key'     => 'priority',
					'label'   => 'Priorita',
					'type'    => 'number',
					'default' => 0,
				),
				array(
					'key'     => 'active',
					'label'   => 'Aktívna',
					'type'    => 'checkbox',
					'default' => 1,
				),
			),
		);

		$defs['rzv-blocked'] = array(
			'table'       => 'blocked',
			'title'       => 'Blokované časy',
			'singular'    => 'blokovaný čas',
			'order'       => 'start_at DESC',
			'where'       => '(end_at >= NOW() - INTERVAL 30 DAY OR repeat_weekly = 1)',
			'intro'       => 'Dovolenky, sviatky, obedy, školenia. Bez pracovníka = blokuje celú prevádzku. Týždenné opakovanie zopakuje časový úsek každý týždeň v rovnaký deň.',
			'columns'     => array(
				'start_at'      => array( 'Od', fn( $r ) => esc_html( \Rezervacie\Mailer::date( $r['start_at'] ) ) ),
				'end_at'        => array( 'Do', fn( $r ) => esc_html( \Rezervacie\Mailer::date( $r['end_at'] ) ) ),
				'worker_id'     => array( 'Pracovník', fn( $r ) => esc_html( $r['worker_id'] ? ( self::opts( 'workers' )[ $r['worker_id'] ] ?? '?' ) : 'Celá prevádzka' ) ),
				'resource_id'   => array( 'Miestnosť/prístroj', fn( $r ) => esc_html( $r['resource_id'] ? ( self::opts( 'resources' )[ $r['resource_id'] ] ?? '?' ) : '—' ) ),
				'repeat_weekly' => array( 'Opakovanie', fn( $r ) => $r['repeat_weekly'] ? 'každý týždeň' . ( $r['repeat_until'] ? ' do ' . esc_html( $r['repeat_until'] ) : '' ) : '—' ),
				'note'          => 'Poznámka',
			),
			'fields'      => array(
				array(
					'key'      => 'worker_id',
					'label'    => 'Pracovník',
					'type'     => 'select',
					'nullable' => true,
					'options'  => fn() => self::opts( 'workers' ),
					'help'     => 'Prázdne = celá prevádzka.',
				),
				array(
					'key'      => 'resource_id',
					'label'    => 'Miestnosť / prístroj',
					'type'     => 'select',
					'nullable' => true,
					'options'  => fn() => self::opts( 'resources' ),
					'help'     => 'Napr. servis prístroja – zablokuje len služby, ktoré ho používajú.',
				),
				array(
					'key'      => 'start_at',
					'label'    => 'Od',
					'type'     => 'datetime',
					'required' => true,
				),
				array(
					'key'      => 'end_at',
					'label'    => 'Do',
					'type'     => 'datetime',
					'required' => true,
				),
				array(
					'key'   => 'repeat_weekly',
					'label' => 'Opakovať každý týždeň',
					'type'  => 'checkbox',
				),
				array(
					'key'   => 'repeat_until',
					'label' => 'Opakovať do',
					'type'  => 'date',
				),
				array(
					'key'   => 'note',
					'label' => 'Poznámka',
				),
			),
			'before_save' => function ( $data ) {
				if ( ! $data['start_at'] || ! $data['end_at'] || $data['end_at'] <= $data['start_at'] ) {
					return new \WP_Error( 'rzv', 'Koniec musí byť po začiatku.' );
				}
				if ( '' === $data['resource_id'] || null === $data['resource_id'] ) {
					$data['resource_id'] = null; }
				if ( '' === $data['worker_id'] || null === $data['worker_id'] ) {
					$data['worker_id'] = null; }
				return $data;
			},
		);

		$defs['rzv-customers'] = array(
			'table'       => 'customers',
			'title'       => 'Zákazníci',
			'singular'    => 'zákazník',
			'order'       => 'last_name ASC, first_name ASC',
			'search'      => array( 'first_name', 'last_name', 'email', 'phone' ),
			'header_html' => fn() => ' <a class="page-title-action" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rzv_export&what=customers' ), 'rzv_export' ) ) . '">Export CSV</a>',
			'columns'     => array(
				'name'      => array( 'Meno', fn( $r ) => esc_html( trim( $r['first_name'] . ' ' . $r['last_name'] ) ) . ( $r['blocked'] ? ' <span class="rzv-badge rzv-badge--cancelled">blokovaný</span>' : '' ) ),
				'email'     => 'E-mail',
				'phone'     => 'Telefón',
				'tags'      => array( 'Štítky', fn( $r ) => Tags::badges( Tags::for_customer( (int) $r['id'] ) ) ),
				'visits'    => array(
					'Rezervácie',
					function ( $r ) {
								$s = Customers::stats( (int) $r['id'] );
								return (int) $s['total'] . ( $s['no_show'] ? ' <span class="rzv-badge rzv-badge--no_show">' . (int) $s['no_show'] . '× neprišiel</span>' : '' ); },
				),
				'marketing' => array( 'Marketing', $yes( 'marketing' ) ),
			),
			'row_actions' => fn( $r ) => '<a class="button button-small" href="' . esc_url( admin_url( 'admin.php?page=rzv-bookings&customer_id=' . $r['id'] . '&from=2000-01-01' ) ) . '">História</a> ',
			'fields'      => array(
				array(
					'key'      => 'first_name',
					'label'    => 'Meno',
					'required' => true,
				),
				array(
					'key'   => 'last_name',
					'label' => 'Priezvisko',
				),
				array(
					'key'   => 'email',
					'label' => 'E-mail',
					'type'  => 'email',
				),
				array(
					'key'   => 'phone',
					'label' => 'Telefón',
					'type'  => 'tel',
				),
				array(
					'key'     => 'tag_ids',
					'label'   => 'Štítky',
					'type'    => 'multi',
					'options' => fn() => array_column( Tags::all(), 'name', 'id' ),
					'pivot'   => array( 'customer_tag', 'customer_id', 'tag_id' ),
					'help'    => 'Zoznam štítkov upravíte v <a href="admin.php?page=rzv-tags">Rezervácie → Štítky zákazníkov</a>.',
				),
				array(
					'key'   => 'note',
					'label' => 'Interná poznámka',
					'type'  => 'textarea',
					'rows'  => 3,
				),
				array(
					'key'   => 'marketing',
					'label' => 'Súhlas s marketingom',
					'type'  => 'checkbox',
				),
				array(
					'key'   => 'blocked',
					'label' => 'Blokovať online rezervácie',
					'type'  => 'checkbox',
				),
				array(
					'key'  => 'stats',
					'type' => 'html',
					'html' => function ( $row ) {
						if ( empty( $row['id'] ) ) {
							return ''; }
						$s = Customers::stats( (int) $row['id'] );
						return sprintf(
							'<p><strong>Rezervácie:</strong> %d · zrealizované %d · neprišiel %d · zrušené %d · tržba %s · posledná %s</p>',
							$s['total'],
							$s['completed'],
							$s['no_show'],
							$s['cancelled'],
							esc_html( Settings::money( $s['revenue'] ?? 0 ) ),
							esc_html( $s['last_visit'] ? \Rezervacie\Mailer::date( $s['last_visit'] ) : '—' )
						)
							. ( \Rezervacie\Loyalty::enabled() ? '<p><strong>Vernostný program:</strong> ' . esc_html( \Rezervacie\Loyalty::describe( \Rezervacie\Loyalty::for_customer( (int) $row['id'] ) ) ) . '</p>' : '' );
					},
				),
			),
			'before_save' => function ( $data, $id ) {
				$data['phone'] = Customers::phone( $data['phone'] );
				if ( ! $id ) {
					$data['created_at'] = Db::now(); }
				return $data;
			},
		);

		$defs['rzv-tags'] = array(
			'table'        => 'tags',
			'title'        => 'Štítky zákazníkov',
			'singular'     => 'štítok',
			'order'        => 'priority DESC, name ASC',
			'intro'        => 'Štítky si priradíte v karte zákazníka (VIP, zábudlivý, alergia…). Zobrazujú sa v kalendári a pri rezervácii; štítok s upozornením je zvýraznený.',
			'after_save'   => fn() => Tags::flush(),
			'after_delete' => function ( $id ) {
				global $wpdb;
				$wpdb->delete( Db::t( 'customer_tag' ), array( 'tag_id' => (int) $id ) );
			},
			'columns'      => array(
				'name'  => array(
					'Štítok',
					fn( $r ) => Tags::badges(
						array(
							Tags::all()[ (int) $r['id'] ] ?? array(
								'name'  => $r['name'],
								'color' => $r['color'] ?: '#646970',
								'alert' => (bool) $r['alert'],
								'note'  => '',
							),
						)
					),
				),
				'note'  => 'Poznámka',
				'alert' => array( 'Upozornenie', $yes( 'alert' ) ),
				'count' => array( 'Zákazníkov', fn( $r ) => count( Db::pivot( 'customer_tag', 'tag_id', (int) $r['id'], 'customer_id' ) ) ),
			),
			'fields'       => array(
				array(
					'key'      => 'name',
					'label'    => 'Názov',
					'required' => true,
				),
				array(
					'key'   => 'color',
					'label' => 'Farba',
					'type'  => 'color',
				),
				array(
					'key'      => 'alert',
					'label'    => 'Upozornenie',
					'type'     => 'checkbox',
					'cb_label' => 'Zvýrazniť pri rezervácii (výstražný štítok)',
				),
				array(
					'key'   => 'note',
					'label' => 'Poznámka',
					'help'  => 'Čo štítok znamená – zobrazí sa po prejdení myšou.',
				),
				array(
					'key'     => 'priority',
					'label'   => 'Priorita',
					'type'    => 'number',
					'default' => 0,
				),
			),
		);

		$defs += Commerce::cruds( $yes, $money );
		$defs += Extras::cruds( $yes, $money );
		$defs  = apply_filters( 'rezervacie_admin_cruds', $defs );
		foreach ( $defs as $slug => $def ) {
			self::$cruds[ $slug ] = new Crud( $def + array( 'slug' => $slug ) );
		}
		return self::$cruds;
	}

	/**
	 * Vráti používateľov WordPressu (max. 300) pre výber priradenia pracovníka.
	 *
	 * @return array<int,string> ID používateľa => „meno (e-mail)“.
	 */
	private static function users(): array {
		$out = array();
		foreach ( get_users(
			array(
				'fields' => array( 'ID', 'display_name', 'user_email' ),
				'number' => 300,
			)
		) as $u ) {
			$out[ $u->ID ] = $u->display_name . ' (' . $u->user_email . ')';
		}
		return $out;
	}

	/**
	 * Zaregistruje hlavné menu a podstránky administrácie.
	 */
	public static function menu(): void {
		if ( ! Access::manager() ) {
			if ( Access::is_worker() ) {
				// Pracovník: len vlastný kalendár, bez ostatných stránok.
				add_menu_page( 'Môj kalendár', 'Môj kalendár', 'rzv_worker', 'rzv-calendar', array( Calendar::class, 'render' ), 'dashicons-calendar-alt', 26 );
			}
			return;
		}
		$cap = 'rzv_manage';
		add_menu_page( 'Rezervácie', 'Rezervácie', $cap, 'rzv-calendar', array( Calendar::class, 'render' ), 'dashicons-calendar-alt', 26 );
		add_submenu_page( 'rzv-calendar', 'Kalendár', 'Kalendár', $cap, 'rzv-calendar', array( Calendar::class, 'render' ) );
		add_submenu_page( 'rzv-calendar', 'Rezervácie', 'Zoznam rezervácií', $cap, 'rzv-bookings', array( Bookings::class, 'render' ) );
		Catalog::menu( 'top' );

		$labels = array(
			'rzv-customers'     => 'Zákazníci',
			'rzv-tags'          => 'Štítky zákazníkov',
			'rzv-services'      => 'Služby – podrobnosti',
			'rzv-categories'    => 'Kategórie – podrobnosti',
			'rzv-addons'        => 'Doplnkové služby',
			'rzv-workers'       => 'Pracovníci',
			'rzv-blocked'       => 'Blokované časy',
			'rzv-resources'     => 'Miestnosti, prístroje, predmety',
			'rzv-fields'        => 'Otázky vo formulári',
			'rzv-rentals'       => 'Prenájmy',
			'rzv-coupons'       => 'Zľavové kódy',
			'rzv-voucher-types' => 'Poukážky – ponuka',
			'rzv-vouchers'      => 'Predané poukážky',
		);
		foreach ( self::cruds() as $slug => $crud ) {
			$hook = add_submenu_page( 'rzv-calendar', $crud->d['title'], $labels[ $slug ] ?? $crud->d['title'], $crud->d['cap'], $slug, array( $crud, 'render' ) );
			add_action( 'load-' . $hook, array( $crud, 'handle' ) );
		}
		add_submenu_page( 'rzv-calendar', 'Čakacia listina', 'Čakacia listina', $cap, 'rzv-waitlist', array( Bookings::class, 'render_waitlist' ) );
		add_submenu_page( 'rzv-calendar', 'Platby', 'Platby', $cap, 'rzv-payments', array( Commerce::class, 'render_payments' ) );
		$hook = add_submenu_page( 'rzv-calendar', 'Hodnotenia', 'Hodnotenia', $cap, 'rzv-ratings', array( Extras::class, 'render_ratings' ) );
		add_action( 'load-' . $hook, array( Extras::class, 'handle_ratings' ) );
		add_submenu_page( 'rzv-calendar', 'Štatistiky', 'Štatistiky', $cap, 'rzv-stats', array( Stats::class, 'render' ) );
		Catalog::menu( 'bottom' );
		do_action( 'rezervacie_admin_menu', 'rzv-calendar' );
		$hook = add_submenu_page( 'rzv-calendar', 'Nastavenia', 'Nastavenia', 'manage_options', 'rzv-settings', array( SettingsPage::class, 'render' ) );
		add_action( 'load-' . $hook, array( SettingsPage::class, 'save' ) );
	}

	/**
	 * Zaradí štýly a skripty administrácie a odovzdá JS dáta (RZV) na stránkach pluginu.
	 *
	 * @param string $hook Hook aktuálnej stránky (nepoužitý, vyžaduje ho podpis hooku admin_enqueue_scripts).
	 */
	public static function assets( $hook ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- podpis hooku admin_enqueue_scripts.
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- iba zistenie aktuálnej stránky administrácie.
		if ( 0 !== strpos( $page, 'rzv-' ) ) {
			return;
		}
		wp_enqueue_style( 'rzv-admin', REZERVACIE_URL . 'assets/admin.css', array(), REZERVACIE_VERSION );
		wp_enqueue_media();
		wp_enqueue_script( 'rzv-admin', REZERVACIE_URL . 'assets/admin.js', array(), REZERVACIE_VERSION, true );
		$workers   = array_map(
			fn( $w ) => array(
				'id'     => (int) $w['id'],
				'name'   => $w['name'],
				'color'  => $w['color'] ?: '',
				'active' => (int) $w['active'],
			),
			Db::all( 'workers' )
		);
		$me        = Access::worker_id();
		if ( $me > 0 ) {
			$workers = array_values( array_filter( $workers, fn( $w ) => $w['id'] === $me ) );
		}
		$addon_map = Addons::map();
		$services  = array_map(
			fn( $s ) => array(
				'id'       => (int) $s['id'],
				'name'     => $s['name'],
				'duration' => (int) $s['duration'],
				'price'    => (float) $s['price'],
				'active'   => (int) $s['active'],
				'kind'     => $s['kind'],
				'workers'  => Db::pivot( 'service_worker', 'service_id', (int) $s['id'], 'worker_id' ),
				'addons'   => $addon_map[ (int) $s['id'] ] ?? array(),
			),
			Db::all( 'services' )
		);
		$addons    = array_map(
			fn( $a ) => array(
				'id'       => (int) $a['id'],
				'name'     => $a['name'],
				'price'    => (float) $a['price'],
				'duration' => (int) $a['duration'],
			),
			Db::all( 'addons' )
		);
		wp_localize_script(
			'rzv-admin',
			'RZV',
			array(
				'api'      => esc_url_raw( rest_url( 'rzv/v1' ) ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'me'       => max( 0, $me ), // 0 = správca, inak ID prihláseného pracovníka.
				'workers'  => $workers,
				'services' => $services,
				'addons'   => $addons,
				'statuses' => Booking::STATUSES,
				'hours'    => Settings::get( 'hours' ),
				'interval' => (int) Settings::get( 'interval' ),
				'currency' => Settings::get( 'currency' ),
				'methods'  => array_diff_key(
					\Rezervacie\Payments::METHODS,
					array(
						'pending' => 1,
						'stripe'  => 1,
						'voucher' => 1,
					)
				),
			)
		);
	}

	/**
	 * Zmení stav rezervácie (admin-post, overený nonce) a presmeruje späť.
	 */
	public static function post_status(): void {
		$id = absint( wp_unslash( $_GET['id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce sa overuje hneď nižšie cez check_admin_referer().
		check_admin_referer( 'rzv_status_' . $id );
		if ( ! current_user_can( 'rzv_manage' ) ) {
			wp_die( 'Nedostatočné oprávnenia.' );
		}
		Booking::set_status( $id, sanitize_key( wp_unslash( $_GET['status'] ?? '' ) ), ! empty( $_GET['notify'] ) );
		wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=rzv-bookings' ) );
		exit;
	}

	/**
	 * Exportuje rezervácie alebo zákazníkov do CSV (admin-post, overený nonce).
	 */
	public static function export_csv(): void {
		check_admin_referer( 'rzv_export' );
		if ( ! current_user_can( 'rzv_manage' ) ) {
			wp_die( 'Nedostatočné oprávnenia.' );
		}
		$what = sanitize_key( wp_unslash( $_GET['what'] ?? 'bookings' ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=rezervacie-' . $what . '-' . wp_date( 'Y-m-d' ) . '.csv' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CSV export sa zapisuje priamo do výstupného prúdu php://output, nie do súboru.
		if ( 'customers' === $what ) {
			fputcsv( $out, array( 'ID', 'Meno', 'Priezvisko', 'E-mail', 'Telefón', 'Štítky', 'Marketing', 'Vytvorený' ), ';' );
			foreach ( Db::all( 'customers', '1=1', 'id ASC' ) as $c ) {
				fputcsv( $out, array( $c['id'], $c['first_name'], $c['last_name'], $c['email'], $c['phone'], implode( ', ', array_column( Tags::for_customer( (int) $c['id'] ), 'name' ) ), $c['marketing'] ? 'áno' : 'nie', $c['created_at'] ), ';' );
			}
		} else {
			$f = Bookings::filters();
			fputcsv( $out, array( 'ID', 'Začiatok', 'Koniec', 'Služba', 'Doplnky', 'Pracovník', 'Zákazník', 'E-mail', 'Telefón', 'Stav', 'Cena', 'Zľava', 'Zaplatené', 'Poznámka', 'Odpovede', 'Zdroj', 'Vytvorená' ), ';' );
			foreach ( Booking::query( $f ) as $b ) {
				fputcsv(
					$out,
					array(
						$b['id'],
						$b['start_at'],
						$b['end_at'],
						$b['service_name'],
						implode( ', ', array_column( $b['addons_list'], 'name' ) ),
						$b['worker_name'],
						$b['customer_name'],
						$b['email'],
						$b['phone'],
						$b['status_label'],
						number_format( (float) $b['price'], 2, ',', '' ),
						number_format( (float) $b['discount'], 2, ',', '' ),
						number_format( (float) $b['paid'], 2, ',', '' ),
						$b['note'],
						implode( ' | ', array_map( fn( $a ) => $a['label'] . ': ' . $a['value'], $b['answers_list'] ) ),
						$b['source'],
						$b['created_at'],
					),
					';'
				);
			}
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- uzatvorenie výstupného prúdu php://output.
		exit;
	}
}
