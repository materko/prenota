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
			'title'       => __( 'Services', 'rezervacie' ),
			'singular'    => __( 'service', 'rezervacie' ),
			'order'       => 'priority DESC, name ASC',
			'search'      => array( 'name' ),
			'where'       => "kind = 'service'",
			'intro'       => sprintf(
				/* translators: %s: link to the Services & categories page */
				__( 'Quick entry and ordering: %s. This is where you configure the details of a single service.', 'rezervacie' ),
				'<a href="admin.php?page=rzv-catalog">' . __( 'Services & categories', 'rezervacie' ) . '</a>'
			),
			'before_save' => function ( $data, $id ) {
				$data['kind'] = 'service';
				return Catalog::guard_linked( 'services', $data, (int) $id ); },
			'after_save'  => fn( $id ) => Catalog::saved( 'services', (int) $id ),
			'columns'     => array(
				'name'         => array( __( 'Name', 'rezervacie' ), fn( $r ) => esc_html( $r['name'] ) . Catalog::source_badge( $r ) ),
				'category_id'  => array( __( 'Category', 'rezervacie' ), fn( $r ) => esc_html( self::opts( 'categories' )[ $r['category_id'] ] ?? '—' ) ),
				'duration'     => array( __( 'Duration', 'rezervacie' ), fn( $r ) => (int) $r['duration'] ? (int) $r['duration'] . ' min' : '<span style="color:#b32d2e">' . esc_html__( 'missing', 'rezervacie' ) . '</span>' ),
				'price'        => array( __( 'Price', 'rezervacie' ), fn( $r ) => ( $r['price_from'] ? __( 'from', 'rezervacie' ) . ' ' : '' ) . esc_html( Settings::money( $r['price'] ) ) ),
				'capacity'     => __( 'Capacity', 'rezervacie' ),
				'workers'      => array( __( 'Staff', 'rezervacie' ), fn( $r ) => esc_html( implode( ', ', array_intersect_key( self::opts( 'workers' ), array_flip( Db::pivot( 'service_worker', 'service_id', (int) $r['id'], 'worker_id' ) ) ) ) ) ?: '<span style="color:#b32d2e">' . esc_html__( 'none – cannot be booked', 'rezervacie' ) . '</span>' ),
				'auto_confirm' => array( __( 'Auto-confirm', 'rezervacie' ), $yes( 'auto_confirm' ) ),
				'active'       => array( __( 'Active', 'rezervacie' ), $yes( 'active' ) ),
			),
			'fields'      => array(
				array(
					'key'  => 'cennik_info',
					'type' => 'html',
					'html' => fn( $row ) => Catalog::linked_notice( 'services', $row ),
				),
				array(
					'key'      => 'name',
					'label'    => __( 'Name', 'rezervacie' ),
					'required' => true,
				),
				array(
					'key'      => 'category_id',
					'label'    => __( 'Category', 'rezervacie' ),
					'type'     => 'select',
					'nullable' => true,
					'options'  => fn() => Catalog::category_options(),
				),
				array(
					'key'   => 'description',
					'label' => __( 'Description', 'rezervacie' ),
					'type'  => 'textarea',
					'rows'  => 3,
				),
				array(
					'key'     => 'duration',
					'label'   => __( 'Duration', 'rezervacie' ),
					'type'    => 'number',
					'default' => 60,
					'min'     => 0,
					'step'    => 5,
					'suffix'  => 'min',
				),
				array(
					'key'     => 'buffer_before',
					'label'   => __( 'Buffer before', 'rezervacie' ),
					'type'    => 'number',
					'default' => 0,
					'min'     => 0,
					'step'    => 5,
					'suffix'  => 'min',
					'help'    => __( 'Preparation time – the staff member cannot have another booking during this time.', 'rezervacie' ),
				),
				array(
					'key'     => 'buffer_after',
					'label'   => __( 'Buffer after', 'rezervacie' ),
					'type'    => 'number',
					'default' => 0,
					'min'     => 0,
					'step'    => 5,
					'suffix'  => 'min',
					'help'    => __( 'Cleaning / disinfection after the service.', 'rezervacie' ),
				),
				array(
					'key'     => 'price',
					'label'   => __( 'Price', 'rezervacie' ),
					'type'    => 'money',
					'default' => 0,
				),
				array(
					'key'      => 'price_from',
					'label'    => __( '"From" price', 'rezervacie' ),
					'type'     => 'checkbox',
					'cb_label' => __( 'Show as "from …" (final price determined on site)', 'rezervacie' ),
				),
				array(
					'key'     => 'deposit',
					'label'   => __( 'Deposit required', 'rezervacie' ),
					'type'    => 'money',
					'default' => 0,
					'help'    => __( 'Deposit for online bookings (uses the payments module).', 'rezervacie' ),
				),
				array(
					'key'     => 'capacity',
					'label'   => __( 'Capacity', 'rezervacie' ),
					'type'    => 'number',
					'default' => 1,
					'min'     => 1,
					'help'    => __( 'How many customers at once (group lessons, courses). 1 = individual service.', 'rezervacie' ),
				),
				array(
					'key'     => 'workers',
					'label'   => __( 'Staff', 'rezervacie' ),
					'type'    => 'multi',
					'options' => fn() => self::opts( 'workers' ),
					'pivot'   => array( 'service_worker', 'service_id', 'worker_id' ),
					'help'    => __( 'Applies to staff members with manually selected services. Others are assigned services based on the "What they do" rule on their profile.', 'rezervacie' ),
				),
				array(
					'key'     => 'addons',
					'label'   => __( 'Add-ons', 'rezervacie' ),
					'type'    => 'multi',
					'options' => fn() => self::opts( 'addons' ),
					'pivot'   => array( 'service_addon', 'service_id', 'addon_id' ),
					'help'    => __( 'Add-ons scoped to "all services" are offered even without being checked.', 'rezervacie' ),
				),
				array(
					'key'     => 'resources',
					'label'   => __( 'Rooms / equipment', 'rezervacie' ),
					'type'    => 'multi',
					'options' => fn() => self::opts( 'resources' ),
					'pivot'   => array( 'service_resource', 'service_id', 'resource_id' ),
					'help'    => __( 'The service occupies one unit of each selected resource.', 'rezervacie' ),
				),
				array(
					'key'     => 'fields',
					'label'   => __( 'Form questions', 'rezervacie' ),
					'type'    => 'multi',
					'options' => fn() => self::opts( 'fields', 'label', "applies = 'selected'" ),
					'pivot'   => array( 'service_field', 'service_id', 'field_id' ),
					'help'    => __( 'Questions scoped to "all services" are always shown.', 'rezervacie' ),
				),
				array(
					'key'      => 'auto_confirm',
					'label'    => __( 'Automatic confirmation', 'rezervacie' ),
					'type'     => 'checkbox',
					'default'  => 1,
					'cb_label' => __( 'The booking is confirmed immediately (otherwise it awaits approval)', 'rezervacie' ),
				),
				array(
					'key'   => 'color',
					'label' => __( 'Calendar color', 'rezervacie' ),
					'type'  => 'color',
				),
				array(
					'key'     => 'priority',
					'label'   => __( 'Priority (order)', 'rezervacie' ),
					'type'    => 'number',
					'default' => 0,
					'help'    => __( 'Higher number = higher in the list.', 'rezervacie' ),
				),
				array(
					'key'     => 'visible',
					'label'   => __( 'Show in online form', 'rezervacie' ),
					'type'    => 'checkbox',
					'default' => 1,
				),
				array(
					'key'     => 'active',
					'label'   => __( 'Active', 'rezervacie' ),
					'type'    => 'checkbox',
					'default' => 1,
				),
			),
		);

		$defs['rzv-categories'] = array(
			'table'       => 'categories',
			'title'       => __( 'Categories', 'rezervacie' ),
			'singular'    => __( 'category', 'rezervacie' ),
			'order'       => 'priority DESC, name ASC',
			'intro'       => sprintf(
				/* translators: %s: link to the Services & categories page */
				__( 'Order and quick edits: %s.', 'rezervacie' ),
				'<a href="admin.php?page=rzv-catalog">' . __( 'Services & categories', 'rezervacie' ) . '</a>'
			),
			'after_save'  => fn() => Catalog::saved( 'categories', 0 ),
			'columns'     => array(
				'name'      => array( __( 'Name', 'rezervacie' ), fn( $r ) => ( $r['parent_id'] ? '— ' : '' ) . esc_html( $r['name'] ) . ( $r['cennik_ref'] ? sprintf( ' <span class="rzv-src" title="%s">%s</span>', esc_attr__( 'Linked to the price list', 'rezervacie' ), esc_html__( 'price list', 'rezervacie' ) ) : '' ) ),
				'parent_id' => array( __( 'Parent', 'rezervacie' ), fn( $r ) => esc_html( $r['parent_id'] ? ( self::opts( 'categories' )[ $r['parent_id'] ] ?? '?' ) : '—' ) ),
				'priority'  => __( 'Priority', 'rezervacie' ),
				'visible'   => array( __( 'Show in form', 'rezervacie' ), $yes( 'visible' ) ),
				'services'  => array( __( 'Services', 'rezervacie' ), fn( $r ) => esc_html( implode( ', ', array_column( Db::all( 'services', 'category_id = ' . (int) $r['id'] ), 'name' ) ) ) ),
			),
			'fields'      => array(
				array(
					'key'      => 'name',
					'label'    => __( 'Name', 'rezervacie' ),
					'required' => true,
				),
				array(
					'key'      => 'parent_id',
					'label'    => __( 'Parent category', 'rezervacie' ),
					'type'     => 'select',
					'nullable' => true,
					'options'  => fn() => self::opts( 'categories', 'name', 'parent_id IS NULL OR parent_id = 0' ),
					'help'     => __( 'Empty = main category. Filled in = subcategory (shown in the form as a group heading for services).', 'rezervacie' ),
				),
				array(
					'key'   => 'description',
					'label' => __( 'Description', 'rezervacie' ),
					'type'  => 'textarea',
					'rows'  => 2,
				),
				array(
					'key'     => 'priority',
					'label'   => __( 'Priority', 'rezervacie' ),
					'type'    => 'number',
					'default' => 0,
				),
				array(
					'key'     => 'visible',
					'label'   => __( 'Show in online form', 'rezervacie' ),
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
			'title'      => __( 'Staff', 'rezervacie' ),
			'singular'   => __( 'staff member', 'rezervacie' ),
			'order'      => 'priority DESC, name ASC',
			'search'     => array( 'name', 'email', 'phone' ),
			'columns'    => array(
				'name'     => __( 'Name', 'rezervacie' ),
				'email'    => __( 'Email', 'rezervacie' ),
				'phone'    => __( 'Phone', 'rezervacie' ),
				'services' => array( __( 'What they do', 'rezervacie' ), fn( $r ) => esc_html( Skills::describe( $r ) ) ),
				'hours'    => array( __( 'Working hours', 'rezervacie' ), fn( $r ) => ! empty( json_decode( (string) $r['hours'], true )['custom'] ) ? __( 'custom', 'rezervacie' ) : __( 'business', 'rezervacie' ) ),
				'active'   => array( __( 'Active', 'rezervacie' ), $yes( 'active' ) ),
			),
			'fields'     => array(
				array(
					'key'      => 'name',
					'label'    => __( 'Full name', 'rezervacie' ),
					'required' => true,
				),
				array(
					'key'   => 'email',
					'label' => __( 'Email', 'rezervacie' ),
					'type'  => 'email',
				),
				array(
					'key'   => 'phone',
					'label' => __( 'Phone', 'rezervacie' ),
					'type'  => 'tel',
				),
				array(
					'key'   => 'description',
					'label' => __( 'Description (shown to customers)', 'rezervacie' ),
					'type'  => 'textarea',
					'rows'  => 2,
				),
				array(
					'key'   => 'photo',
					'label' => __( 'Photo', 'rezervacie' ),
					'type'  => 'media',
				),
				array(
					'key'      => 'user_id',
					'label'    => __( 'WordPress user', 'rezervacie' ),
					'type'     => 'select',
					'nullable' => true,
					'options'  => fn() => self::users(),
					'help'     => __( 'A user with the "Staff member (bookings)" role sees only their own calendar and bookings after logging in.', 'rezervacie' ),
				),
				array(
					'key'     => 'skill_mode',
					'label'   => __( 'What they do', 'rezervacie' ),
					'type'    => 'select',
					'options' => Skills::modes(),
					'default' => 'all',
					'help'    => __( '"Only selected" = whitelist, "Everything except" = blacklist. A checked category also applies to services added to it later (e.g. from the price list).', 'rezervacie' ),
				),
				array(
					'key'  => 'rules',
					'type' => 'html',
					'html' => fn( $row ) => Catalog::skills_tree( $row ),
				),
				array(
					'key'     => 'services',
					'label'   => __( 'Services (manual selection)', 'rezervacie' ),
					'type'    => 'multi',
					'options' => fn() => self::opts( 'services', 'name', "kind = 'service'" ),
					'pivot'   => array( 'service_worker', 'worker_id', 'service_id' ),
				),
				array(
					'key'   => 'hours',
					'label' => __( 'Working hours', 'rezervacie' ),
					'type'  => 'hours',
				),
				array(
					'key'   => 'color',
					'label' => __( 'Calendar color', 'rezervacie' ),
					'type'  => 'color',
				),
				array(
					'key'     => 'notify',
					'label'   => __( 'Email on new booking', 'rezervacie' ),
					'type'    => 'checkbox',
					'default' => 1,
				),
				array(
					'key'     => 'priority',
					'label'   => __( 'Priority', 'rezervacie' ),
					'type'    => 'number',
					'default' => 0,
					'help'    => __( 'When "anyone" is selected, the booking goes to the staff member with higher priority.', 'rezervacie' ),
				),
				array(
					'key'     => 'visible',
					'label'   => __( 'Show in online form', 'rezervacie' ),
					'type'    => 'checkbox',
					'default' => 1,
				),
				array(
					'key'     => 'active',
					'label'   => __( 'Active', 'rezervacie' ),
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
			'title'       => __( 'Add-ons', 'rezervacie' ),
			'singular'    => __( 'add-on', 'rezervacie' ),
			'order'       => 'priority DESC, name ASC',
			'intro'       => __( 'Customers add add-ons to the main service or rental (they extend the duration and increase the price). They can apply to all services, all rentals, or only selected ones.', 'rezervacie' ),
			'before_save' => fn( $data, $id ) => Catalog::guard_linked( 'addons', $data, (int) $id ),
			'after_save'  => fn( $id ) => Catalog::saved( 'addons', (int) $id ),
			'columns'     => array(
				'name'     => array( __( 'Name', 'rezervacie' ), fn( $r ) => esc_html( $r['name'] ) . Catalog::source_badge( $r ) ),
				'duration' => array( __( 'Duration', 'rezervacie' ), fn( $r ) => '+' . (int) $r['duration'] . ' min' ),
				'price'    => array( __( 'Price', 'rezervacie' ), $money( 'price' ) ),
				'applies'  => array( __( 'Offered', 'rezervacie' ), fn( $r ) => esc_html( 'selected' === $r['applies'] ? implode( ', ', array_intersect_key( self::opts( 'services' ), array_flip( Db::pivot( 'service_addon', 'addon_id', (int) $r['id'], 'service_id' ) ) ) ) ?: __( '— nowhere —', 'rezervacie' ) : Addons::applies()[ $r['applies'] ] ?? $r['applies'] ) ),
				'active'   => array( __( 'Active', 'rezervacie' ), $yes( 'active' ) ),
			),
			'fields'      => array(
				array(
					'key'  => 'cennik_info',
					'type' => 'html',
					'html' => fn( $row ) => Catalog::linked_notice( 'addons', $row ),
				),
				array(
					'key'      => 'name',
					'label'    => __( 'Name', 'rezervacie' ),
					'required' => true,
				),
				array(
					'key'   => 'description',
					'label' => __( 'Description', 'rezervacie' ),
					'type'  => 'textarea',
					'rows'  => 2,
				),
				array(
					'key'     => 'applies',
					'label'   => __( 'Offered', 'rezervacie' ),
					'type'    => 'select',
					'options' => Addons::applies(),
					'default' => 'selected',
				),
				array(
					'key'     => 'duration',
					'label'   => __( 'Extension', 'rezervacie' ),
					'type'    => 'number',
					'default' => 0,
					'min'     => 0,
					'step'    => 5,
					'suffix'  => 'min',
				),
				array(
					'key'     => 'price',
					'label'   => __( 'Price', 'rezervacie' ),
					'type'    => 'money',
					'default' => 0,
				),
				array(
					'key'     => 'services',
					'label'   => __( 'Selected services and rentals', 'rezervacie' ),
					'type'    => 'multi',
					'options' => fn() => self::opts( 'services' ),
					'pivot'   => array( 'service_addon', 'addon_id', 'service_id' ),
				),
				array(
					'key'     => 'priority',
					'label'   => __( 'Priority', 'rezervacie' ),
					'type'    => 'number',
					'default' => 0,
				),
				array(
					'key'     => 'active',
					'label'   => __( 'Active', 'rezervacie' ),
					'type'    => 'checkbox',
					'default' => 1,
				),
			),
		);

		$defs['rzv-resources'] = array(
			'table'    => 'resources',
			'title'    => __( 'Rooms, equipment and rental items', 'rezervacie' ),
			'singular' => __( 'room / equipment / item', 'rezervacie' ),
			'order'    => 'name ASC',
			'intro'    => __( 'Service blocking: if two services use the same piece of equipment (e.g. 1 laser), they cannot be booked at the same time, even with different staff members.', 'rezervacie' ),
			'columns'  => array(
				'name'     => __( 'Name', 'rezervacie' ),
				'quantity' => __( 'Quantity', 'rezervacie' ),
				'services' => array( __( 'Services', 'rezervacie' ), fn( $r ) => esc_html( implode( ', ', array_intersect_key( self::opts( 'services' ), array_flip( Db::pivot( 'service_resource', 'resource_id', (int) $r['id'], 'service_id' ) ) ) ) ) ),
				'active'   => array( __( 'Active', 'rezervacie' ), $yes( 'active' ) ),
			),
			'fields'   => array(
				array(
					'key'      => 'name',
					'label'    => __( 'Name', 'rezervacie' ),
					'required' => true,
				),
				array(
					'key'     => 'quantity',
					'label'   => __( 'Quantity', 'rezervacie' ),
					'type'    => 'number',
					'default' => 1,
					'min'     => 1,
				),
				array(
					'key'     => 'services',
					'label'   => __( 'Services', 'rezervacie' ),
					'type'    => 'multi',
					'options' => fn() => self::opts( 'services' ),
					'pivot'   => array( 'service_resource', 'resource_id', 'service_id' ),
				),
				array(
					'key'     => 'active',
					'label'   => __( 'Active', 'rezervacie' ),
					'type'    => 'checkbox',
					'default' => 1,
				),
			),
		);

		$defs['rzv-fields'] = array(
			'table'       => 'fields',
			'title'       => __( 'Form questions', 'rezervacie' ),
			'singular'    => __( 'question', 'rezervacie' ),
			'order'       => 'priority DESC, id ASC',
			'intro'       => __( 'Questions the customer fills in when booking a service or rental: open-ended (text, number, date), choice-based (list, radio, checkbox, yes/no), and verification questions – confirmation via checkbox, or a choice question with a required answer (a different answer stops the booking and shows the customer your message).', 'rezervacie' ),
			'before_save' => function ( $data ) {
				$data['all_services'] = 'selected' === $data['applies'] ? 0 : 1;
				return $data;
			},
			'columns'     => array(
				'label'    => __( 'Question', 'rezervacie' ),
				'type'     => array( __( 'Type', 'rezervacie' ), fn( $r ) => esc_html( Fields::types()[ $r['type'] ] ?? $r['type'] ) . ( '' !== (string) $r['expect'] || 'confirm' === $r['type'] ? sprintf( ' <span class="rzv-src rzv-src--verify">%s</span>', esc_html__( 'verification', 'rezervacie' ) ) : '' ) ),
				'required' => array( __( 'Required', 'rezervacie' ), fn( $r ) => $r['required'] || 'confirm' === $r['type'] ? '✓' : '—' ),
				'applies'  => array( __( 'Shown', 'rezervacie' ), fn( $r ) => esc_html( Fields::applies()[ $r['applies'] ] ?? $r['applies'] ) ),
				'active'   => array( __( 'Active', 'rezervacie' ), $yes( 'active' ) ),
			),
			'fields'      => array(
				array(
					'key'      => 'label',
					'label'    => __( 'Question', 'rezervacie' ),
					'required' => true,
				),
				array(
					'key'     => 'type',
					'label'   => __( 'Type', 'rezervacie' ),
					'type'    => 'select',
					'options' => Fields::types(),
				),
				array(
					'key'   => 'options',
					'label' => __( 'Options', 'rezervacie' ),
					'type'  => 'textarea',
					'rows'  => 4,
					'help'  => __( 'For choice-based questions – one option per line.', 'rezervacie' ),
				),
				array(
					'key'   => 'help',
					'label' => __( 'Explanation', 'rezervacie' ),
					'help'  => __( 'Small text below the question (optional).', 'rezervacie' ),
				),
				array(
					'key'   => 'required',
					'label' => __( 'Required', 'rezervacie' ),
					'type'  => 'checkbox',
					'help'  => __( 'The "Checkbox confirmation" type is always required.', 'rezervacie' ),
				),
				array(
					'key'   => 'expect',
					'label' => __( 'Required answer (verification)', 'rezervacie' ),
					'help'  => sprintf(
						/* translators: %s: example answer formatted as code, illustrating the required-answer format */
						__( 'Optional, for choice / radio / yes-no types. Enter exactly one of the options (e.g. %s). A different answer stops the online booking.', 'rezervacie' ),
						'<code>' . __( 'No', 'rezervacie' ) . '</code>'
					),
				),
				array(
					'key'   => 'fail_message',
					'label' => __( 'Message for incorrect answer', 'rezervacie' ),
					'help'  => __( 'For example: "We don\'t perform this treatment during pregnancy. Please call us and we\'ll suggest another option."', 'rezervacie' ),
				),
				array(
					'key'     => 'applies',
					'label'   => __( 'Shown', 'rezervacie' ),
					'type'    => 'select',
					'options' => Fields::applies(),
					'default' => 'all',
				),
				array(
					'key'     => 'services',
					'label'   => __( 'Selected services and rentals', 'rezervacie' ),
					'type'    => 'multi',
					'options' => fn() => self::opts( 'services' ),
					'pivot'   => array( 'service_field', 'field_id', 'service_id' ),
				),
				array(
					'key'     => 'priority',
					'label'   => __( 'Priority', 'rezervacie' ),
					'type'    => 'number',
					'default' => 0,
				),
				array(
					'key'     => 'active',
					'label'   => __( 'Active', 'rezervacie' ),
					'type'    => 'checkbox',
					'default' => 1,
				),
			),
		);

		$defs['rzv-blocked'] = array(
			'table'       => 'blocked',
			'title'       => __( 'Blocked times', 'rezervacie' ),
			'singular'    => __( 'blocked time', 'rezervacie' ),
			'order'       => 'start_at DESC',
			'where'       => '(end_at >= NOW() - INTERVAL 30 DAY OR repeat_weekly = 1)',
			'intro'       => __( 'Vacations, holidays, lunch breaks, training. No staff member = blocks the whole business. Weekly repeat repeats the time slot every week on the same day.', 'rezervacie' ),
			'columns'     => array(
				'start_at'      => array( __( 'From', 'rezervacie' ), fn( $r ) => esc_html( \Rezervacie\Mailer::date( $r['start_at'] ) ) ),
				'end_at'        => array( __( 'To', 'rezervacie' ), fn( $r ) => esc_html( \Rezervacie\Mailer::date( $r['end_at'] ) ) ),
				'worker_id'     => array( __( 'Staff member', 'rezervacie' ), fn( $r ) => esc_html( $r['worker_id'] ? ( self::opts( 'workers' )[ $r['worker_id'] ] ?? '?' ) : __( 'Whole business', 'rezervacie' ) ) ),
				'resource_id'   => array( __( 'Room/equipment', 'rezervacie' ), fn( $r ) => esc_html( $r['resource_id'] ? ( self::opts( 'resources' )[ $r['resource_id'] ] ?? '?' ) : '—' ) ),
				'repeat_weekly' => array(
					__( 'Repeat', 'rezervacie' ),
					fn( $r ) => $r['repeat_weekly']
						? __( 'every week', 'rezervacie' ) . ( $r['repeat_until'] ? ' ' . sprintf(
							/* translators: %s: date when the weekly repeat ends */
							__( 'until %s', 'rezervacie' ),
							esc_html( $r['repeat_until'] )
						) : '' )
						: '—',
				),
				'note'          => __( 'Note', 'rezervacie' ),
			),
			'fields'      => array(
				array(
					'key'      => 'worker_id',
					'label'    => __( 'Staff member', 'rezervacie' ),
					'type'     => 'select',
					'nullable' => true,
					'options'  => fn() => self::opts( 'workers' ),
					'help'     => __( 'Empty = whole business.', 'rezervacie' ),
				),
				array(
					'key'      => 'resource_id',
					'label'    => __( 'Room / equipment', 'rezervacie' ),
					'type'     => 'select',
					'nullable' => true,
					'options'  => fn() => self::opts( 'resources' ),
					'help'     => __( 'E.g. equipment servicing – blocks only the services that use it.', 'rezervacie' ),
				),
				array(
					'key'      => 'start_at',
					'label'    => __( 'From', 'rezervacie' ),
					'type'     => 'datetime',
					'required' => true,
				),
				array(
					'key'      => 'end_at',
					'label'    => __( 'To', 'rezervacie' ),
					'type'     => 'datetime',
					'required' => true,
				),
				array(
					'key'   => 'repeat_weekly',
					'label' => __( 'Repeat every week', 'rezervacie' ),
					'type'  => 'checkbox',
				),
				array(
					'key'   => 'repeat_until',
					'label' => __( 'Repeat until', 'rezervacie' ),
					'type'  => 'date',
				),
				array(
					'key'   => 'note',
					'label' => __( 'Note', 'rezervacie' ),
				),
			),
			'before_save' => function ( $data ) {
				if ( ! $data['start_at'] || ! $data['end_at'] || $data['end_at'] <= $data['start_at'] ) {
					return new \WP_Error( 'rzv', __( 'The end must be after the start.', 'rezervacie' ) );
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
			'title'       => __( 'Customers', 'rezervacie' ),
			'singular'    => __( 'customer', 'rezervacie' ),
			'order'       => 'last_name ASC, first_name ASC',
			'search'      => array( 'first_name', 'last_name', 'email', 'phone' ),
			'header_html' => fn() => ' <a class="page-title-action" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=rzv_export&what=customers' ), 'rzv_export' ) ) . '">' . esc_html__( 'Export CSV', 'rezervacie' ) . '</a>',
			'columns'     => array(
				'name'      => array( __( 'Name', 'rezervacie' ), fn( $r ) => esc_html( trim( $r['first_name'] . ' ' . $r['last_name'] ) ) . ( $r['blocked'] ? sprintf( ' <span class="rzv-badge rzv-badge--cancelled">%s</span>', esc_html__( 'blocked', 'rezervacie' ) ) : '' ) ),
				'email'     => __( 'Email', 'rezervacie' ),
				'phone'     => __( 'Phone', 'rezervacie' ),
				'tags'      => array( __( 'Tags', 'rezervacie' ), fn( $r ) => Tags::badges( Tags::for_customer( (int) $r['id'] ) ) ),
				'visits'    => array(
					__( 'Bookings', 'rezervacie' ),
					function ( $r ) {
								$s = Customers::stats( (int) $r['id'] );
								return (int) $s['total'] . ( $s['no_show'] ? ' <span class="rzv-badge rzv-badge--no_show">' . sprintf(
									/* translators: %d: number of no-shows */
									esc_html__( '%d× no-show', 'rezervacie' ),
									(int) $s['no_show']
								) . '</span>' : '' ); },
				),
				'marketing' => array( __( 'Marketing', 'rezervacie' ), $yes( 'marketing' ) ),
			),
			'row_actions' => fn( $r ) => '<a class="button button-small" href="' . esc_url( admin_url( 'admin.php?page=rzv-bookings&customer_id=' . $r['id'] . '&from=2000-01-01' ) ) . '">' . esc_html__( 'History', 'rezervacie' ) . '</a> ',
			'fields'      => array(
				array(
					'key'      => 'first_name',
					'label'    => __( 'First name', 'rezervacie' ),
					'required' => true,
				),
				array(
					'key'   => 'last_name',
					'label' => __( 'Last name', 'rezervacie' ),
				),
				array(
					'key'   => 'email',
					'label' => __( 'Email', 'rezervacie' ),
					'type'  => 'email',
				),
				array(
					'key'   => 'phone',
					'label' => __( 'Phone', 'rezervacie' ),
					'type'  => 'tel',
				),
				array(
					'key'     => 'tag_ids',
					'label'   => __( 'Tags', 'rezervacie' ),
					'type'    => 'multi',
					'options' => fn() => array_column( Tags::all(), 'name', 'id' ),
					'pivot'   => array( 'customer_tag', 'customer_id', 'tag_id' ),
					'help'    => sprintf(
						/* translators: %s: link to the Customer tags page */
						__( 'Manage the list of tags on %s.', 'rezervacie' ),
						'<a href="admin.php?page=rzv-tags">' . __( 'Bookings → Customer tags', 'rezervacie' ) . '</a>'
					),
				),
				array(
					'key'   => 'note',
					'label' => __( 'Internal note', 'rezervacie' ),
					'type'  => 'textarea',
					'rows'  => 3,
				),
				array(
					'key'   => 'marketing',
					'label' => __( 'Marketing consent', 'rezervacie' ),
					'type'  => 'checkbox',
				),
				array(
					'key'   => 'blocked',
					'label' => __( 'Block online bookings', 'rezervacie' ),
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
							/* translators: 1: total bookings 2: completed count 3: no-show count 4: cancelled count 5: revenue amount 6: last visit date */
							__( '<p><strong>Bookings:</strong> %1$d · completed %2$d · no-show %3$d · cancelled %4$d · revenue %5$s · last visit %6$s</p>', 'rezervacie' ), // phpcs:ignore WordPress.WP.I18n.NoHtmlWrappedStrings -- jeden blok s hodnotami.
							$s['total'],
							$s['completed'],
							$s['no_show'],
							$s['cancelled'],
							esc_html( Settings::money( $s['revenue'] ?? 0 ) ),
							esc_html( $s['last_visit'] ? \Rezervacie\Mailer::date( $s['last_visit'] ) : '—' )
						)
							. ( \Rezervacie\Loyalty::enabled() ? sprintf(
								/* translators: %s: loyalty program description */
								__( '<p><strong>Loyalty program:</strong> %s</p>', 'rezervacie' ), // phpcs:ignore WordPress.WP.I18n.NoHtmlWrappedStrings -- jeden blok s hodnotami.
								esc_html( \Rezervacie\Loyalty::describe( \Rezervacie\Loyalty::for_customer( (int) $row['id'] ) ) )
							) : '' );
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
			'title'        => __( 'Customer tags', 'rezervacie' ),
			'singular'     => __( 'tag', 'rezervacie' ),
			'order'        => 'priority DESC, name ASC',
			'intro'        => __( 'Assign tags on the customer\'s profile (VIP, forgetful, allergy…). They appear in the calendar and when booking; a tag with an alert is highlighted.', 'rezervacie' ),
			'after_save'   => fn() => Tags::flush(),
			'after_delete' => function ( $id ) {
				// Zmaže väzby tagu na zákazníkov (bez náhrady – prázdny nový zoznam).
				Db::set_pivot( 'customer_tag', 'tag_id', (int) $id, 'customer_id', array() );
			},
			'columns'      => array(
				'name'  => array(
					__( 'Tag', 'rezervacie' ),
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
				'note'  => __( 'Note', 'rezervacie' ),
				'alert' => array( __( 'Alert', 'rezervacie' ), $yes( 'alert' ) ),
				'count' => array( __( 'Customers', 'rezervacie' ), fn( $r ) => count( Db::pivot( 'customer_tag', 'tag_id', (int) $r['id'], 'customer_id' ) ) ),
			),
			'fields'       => array(
				array(
					'key'      => 'name',
					'label'    => __( 'Name', 'rezervacie' ),
					'required' => true,
				),
				array(
					'key'   => 'color',
					'label' => __( 'Color', 'rezervacie' ),
					'type'  => 'color',
				),
				array(
					'key'      => 'alert',
					'label'    => __( 'Alert', 'rezervacie' ),
					'type'     => 'checkbox',
					'cb_label' => __( 'Highlight when booking (warning tag)', 'rezervacie' ),
				),
				array(
					'key'   => 'note',
					'label' => __( 'Note', 'rezervacie' ),
					'help'  => __( 'What the tag means – shown on hover.', 'rezervacie' ),
				),
				array(
					'key'     => 'priority',
					'label'   => __( 'Priority', 'rezervacie' ),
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
				add_menu_page( __( 'My calendar', 'rezervacie' ), __( 'My calendar', 'rezervacie' ), 'rzv_worker', 'rzv-calendar', array( Calendar::class, 'render' ), 'dashicons-calendar-alt', 26 );
			}
			return;
		}
		$cap = 'rzv_manage';
		add_menu_page( __( 'Bookings', 'rezervacie' ), __( 'Bookings', 'rezervacie' ), $cap, 'rzv-calendar', array( Calendar::class, 'render' ), 'dashicons-calendar-alt', 26 );
		add_submenu_page( 'rzv-calendar', __( 'Calendar', 'rezervacie' ), __( 'Calendar', 'rezervacie' ), $cap, 'rzv-calendar', array( Calendar::class, 'render' ) );
		add_submenu_page( 'rzv-calendar', __( 'Bookings', 'rezervacie' ), __( 'All bookings', 'rezervacie' ), $cap, 'rzv-bookings', array( Bookings::class, 'render' ) );
		Catalog::menu( 'top' );

		$labels = array(
			'rzv-customers'     => __( 'Customers', 'rezervacie' ),
			'rzv-tags'          => __( 'Customer tags', 'rezervacie' ),
			'rzv-services'      => __( 'Services – details', 'rezervacie' ),
			'rzv-categories'    => __( 'Categories – details', 'rezervacie' ),
			'rzv-addons'        => __( 'Add-ons', 'rezervacie' ),
			'rzv-workers'       => __( 'Staff', 'rezervacie' ),
			'rzv-blocked'       => __( 'Blocked times', 'rezervacie' ),
			'rzv-resources'     => __( 'Rooms, equipment, items', 'rezervacie' ),
			'rzv-fields'        => __( 'Form questions', 'rezervacie' ),
			'rzv-rentals'       => __( 'Rentals', 'rezervacie' ),
			'rzv-coupons'       => __( 'Discount codes', 'rezervacie' ),
			'rzv-voucher-types' => __( 'Vouchers – offering', 'rezervacie' ),
			'rzv-vouchers'      => __( 'Sold vouchers', 'rezervacie' ),
		);
		foreach ( self::cruds() as $slug => $crud ) {
			$hook = add_submenu_page( 'rzv-calendar', $crud->d['title'], $labels[ $slug ] ?? $crud->d['title'], $crud->d['cap'], $slug, array( $crud, 'render' ) );
			add_action( 'load-' . $hook, array( $crud, 'handle' ) );
		}
		add_submenu_page( 'rzv-calendar', __( 'Waitlist', 'rezervacie' ), __( 'Waitlist', 'rezervacie' ), $cap, 'rzv-waitlist', array( Bookings::class, 'render_waitlist' ) );
		add_submenu_page( 'rzv-calendar', __( 'Payments', 'rezervacie' ), __( 'Payments', 'rezervacie' ), $cap, 'rzv-payments', array( Commerce::class, 'render_payments' ) );
		$hook = add_submenu_page( 'rzv-calendar', __( 'Ratings', 'rezervacie' ), __( 'Ratings', 'rezervacie' ), $cap, 'rzv-ratings', array( Extras::class, 'render_ratings' ) );
		add_action( 'load-' . $hook, array( Extras::class, 'handle_ratings' ) );
		add_submenu_page( 'rzv-calendar', __( 'Statistics', 'rezervacie' ), __( 'Statistics', 'rezervacie' ), $cap, 'rzv-stats', array( Stats::class, 'render' ) );
		Catalog::menu( 'bottom' );
		do_action( 'rezervacie_admin_menu', 'rzv-calendar' );
		$hook = add_submenu_page( 'rzv-calendar', __( 'Settings', 'rezervacie' ), __( 'Settings', 'rezervacie' ), 'manage_options', 'rzv-settings', array( SettingsPage::class, 'render' ) );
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
		wp_enqueue_script( 'rzv-admin', REZERVACIE_URL . 'assets/admin.js', array( 'wp-i18n' ), REZERVACIE_VERSION, true );
		wp_set_script_translations( 'rzv-admin', 'rezervacie', REZERVACIE_DIR . 'languages' );
		$workers = array_map(
			fn( $w ) => array(
				'id'     => (int) $w['id'],
				'name'   => $w['name'],
				'color'  => $w['color'] ?: '',
				'active' => (int) $w['active'],
			),
			Db::all( 'workers' )
		);
		$me      = Access::worker_id();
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
				'statuses' => Booking::statuses(),
				'hours'    => Settings::get( 'hours' ),
				'interval' => (int) Settings::get( 'interval' ),
				'currency' => Settings::get( 'currency' ),
				'methods'  => array_diff_key(
					\Rezervacie\Payments::methods(),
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
			wp_die( esc_html__( 'Insufficient permissions.', 'rezervacie' ) );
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
			wp_die( esc_html__( 'Insufficient permissions.', 'rezervacie' ) );
		}
		$what = sanitize_key( wp_unslash( $_GET['what'] ?? 'bookings' ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=rezervacie-' . $what . '-' . wp_date( 'Y-m-d' ) . '.csv' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CSV export sa zapisuje priamo do výstupného prúdu php://output, nie do súboru.
		if ( 'customers' === $what ) {
			fputcsv( $out, array( __( 'ID', 'rezervacie' ), __( 'First name', 'rezervacie' ), __( 'Last name', 'rezervacie' ), __( 'Email', 'rezervacie' ), __( 'Phone', 'rezervacie' ), __( 'Tags', 'rezervacie' ), __( 'Marketing', 'rezervacie' ), __( 'Created', 'rezervacie' ) ), ';' );
			foreach ( Db::all( 'customers', '1=1', 'id ASC' ) as $c ) {
				fputcsv( $out, array( $c['id'], $c['first_name'], $c['last_name'], $c['email'], $c['phone'], implode( ', ', array_column( Tags::for_customer( (int) $c['id'] ), 'name' ) ), $c['marketing'] ? __( 'yes', 'rezervacie' ) : __( 'no', 'rezervacie' ), $c['created_at'] ), ';' );
			}
		} else {
			$f = Bookings::filters();
			fputcsv( $out, array( __( 'ID', 'rezervacie' ), __( 'Start', 'rezervacie' ), __( 'End', 'rezervacie' ), __( 'Service', 'rezervacie' ), __( 'Add-ons', 'rezervacie' ), __( 'Staff member', 'rezervacie' ), __( 'Customer', 'rezervacie' ), __( 'Email', 'rezervacie' ), __( 'Phone', 'rezervacie' ), __( 'Status', 'rezervacie' ), __( 'Price', 'rezervacie' ), __( 'Discount', 'rezervacie' ), __( 'Paid', 'rezervacie' ), __( 'Note', 'rezervacie' ), __( 'Answers', 'rezervacie' ), __( 'Source', 'rezervacie' ), __( 'Created', 'rezervacie' ) ), ';' );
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
