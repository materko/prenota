<?php
/**
 * Administračná stránka s nastaveniami pluginu.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Admin;

use Rezervacie\Mailer;
use Rezervacie\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Definícia záložiek nastavení, ich vykreslenie a ukladanie.
 */
class SettingsPage {

	/**
	 * Vráti definíciu záložiek nastavení (po úprave filtrom rezervacie_settings_tabs).
	 *
	 * @return array<string,array<int,mixed>> Kľúč záložky => [ názov záložky, zoznam polí ].
	 */
	public static function tabs(): array {
		$pages = array( '0' => '— žiadna —' );
		foreach ( get_pages( array( 'post_status' => 'publish,private' ) ) as $p ) {
			$pages[ $p->ID ] = $p->post_title;
		}
		$tpl  = function ( string $key, string $label ) {
			return array(
				array(
					'key'   => "tpl_{$key}_subject",
					'label' => $label . ' – predmet',
				),
				array(
					'key'   => "tpl_{$key}_body",
					'label' => $label . ' – text',
					'type'  => 'textarea',
					'rows'  => 7,
				),
			);
		};
		$tabs = array(
			'general'  => array(
				'Prevádzka',
				array(
					array(
						'key'   => 'business_name',
						'label' => 'Názov prevádzky',
					),
					array(
						'key'   => 'business_address',
						'label' => 'Adresa',
					),
					array(
						'key'   => 'business_phone',
						'label' => 'Telefón',
					),
					array(
						'key'   => 'business_email',
						'label' => 'E-mail prevádzky',
						'type'  => 'email',
					),
					array(
						'key'     => 'booking_page',
						'label'   => 'Stránka s rezerváciou',
						'type'    => 'select',
						'options' => $pages,
						'help'    => 'Stránka so shortcode <code>[rezervacie]</code>. Sem vedú odkazy z e-mailov.',
					),
					array(
						'key'   => 'currency',
						'label' => 'Mena',
						'class' => 'small-text',
					),
				),
			),
			'booking'  => array(
				'Rezervácie',
				array(
					array(
						'key'    => 'hours_before',
						'label'  => 'Vytvorenie rezervácie najneskôr',
						'type'   => 'number',
						'step'   => '0.5',
						'suffix' => 'hodín pred termínom',
					),
					array(
						'key'    => 'days_ahead',
						'label'  => 'Rezervácie dopredu',
						'type'   => 'number',
						'suffix' => 'dní',
					),
					array(
						'key'     => 'interval',
						'label'   => 'Časový interval',
						'type'    => 'select',
						'options' => array(
							5  => '5 min',
							10 => '10 min',
							15 => '15 min',
							20 => '20 min',
							30 => '30 min',
							45 => '45 min',
							60 => '60 min',
						),
						'help'    => 'Krok, po ktorom sa zákazníkom ponúkajú časy.',
					),
					array(
						'key'      => 'allow_worker_choice',
						'label'    => 'Výber pracovníka',
						'type'     => 'checkbox',
						'cb_label' => 'Zákazník si môže vybrať pracovníka',
					),
					array(
						'key'   => 'require_phone',
						'label' => 'Telefón povinný',
						'type'  => 'checkbox',
					),
					array(
						'key'      => 'waitlist',
						'label'    => 'Čakacia listina (náhradníci)',
						'type'     => 'checkbox',
						'cb_label' => 'Pri plnom dni sa zákazník môže prihlásiť ako náhradník',
					),
					array(
						'key'      => 'auto_complete',
						'label'    => 'Automaticky zrealizované',
						'type'     => 'checkbox',
						'cb_label' => 'Potvrdené rezervácie hodinu po skončení označiť ako zrealizované (neprišiel označíte ručne)',
					),
					array(
						'key'      => 'waitlist_auto',
						'label'    => 'Upozorniť náhradníkov',
						'type'     => 'checkbox',
						'cb_label' => 'Pri zrušení rezervácie automaticky poslať e-mail náhradníkom',
					),
				),
			),
			'hours'    => array(
				'Pracovný čas',
				array(
					array(
						'key'   => 'hours',
						'label' => 'Pracovný čas prevádzky',
						'type'  => 'hours',
						'help'  => 'Určuje dostupné časy pre online rezervácie. Pracovník môže mať vlastný čas. Prestávky a dovolenky zadajte v Blokovaných časoch.',
					),
				),
			),
			'emails'   => array(
				'E-maily',
				array_merge(
					array(
						array(
							'key'   => 'email_from_name',
							'label' => 'Odosielateľ – meno',
						),
						array(
							'key'   => 'email_from',
							'label' => 'Odosielateľ – e-mail',
							'type'  => 'email',
						),
						array(
							'key'      => 'notify_admin',
							'label'    => 'Upozornenia prevádzke',
							'type'     => 'checkbox',
							'cb_label' => 'Posielať e-mail o nových / zrušených rezerváciách',
						),
						array(
							'key'   => 'notify_emails',
							'label' => 'Kópia na e-maily',
							'help'  => 'Oddelené čiarkou. Prázdne = e-mail prevádzky.',
						),
						array(
							'key'   => 'reminder',
							'label' => 'Pripomienka zákazníkovi',
							'type'  => 'checkbox',
						),
						array(
							'key'     => 'reminder_mode',
							'label'   => 'Kedy pripomenúť',
							'type'    => 'select',
							'options' => array(
								'hours' => 'Určený počet hodín pred termínom',
								'days'  => 'Určený počet dní vopred v pevnú hodinu',
							),
						),
						array(
							'key'    => 'reminder_hours',
							'label'  => 'Hodín pred termínom',
							'type'   => 'number',
							'suffix' => 'hodín (pri voľbe „počet hodín“)',
						),
						array(
							'key'    => 'reminder_days',
							'label'  => 'Dní vopred',
							'type'   => 'number',
							'suffix' => 'dní (pri voľbe „počet dní“; 0 = v deň termínu)',
						),
						array(
							'key'   => 'reminder_time',
							'label' => 'O koľkej',
							'class' => 'small-text',
							'help'  => 'Čas odoslania pri voľbe „počet dní“, napr. 08:00. Odosiela sa do 15 minút od tohto času.',
						),
						array(
							'key'      => 'reminder2',
							'label'    => 'Opakovať pripomienku',
							'type'     => 'checkbox',
							'cb_label' => 'Poslať ešte jednu pripomienku krátko pred termínom',
						),
						array(
							'key'    => 'reminder2_hours',
							'label'  => 'Druhá pripomienka',
							'type'   => 'number',
							'suffix' => 'hodín pred termínom',
						),
						array(
							'key'   => 'email_footer',
							'label' => 'Pätička e-mailov',
							'type'  => 'textarea',
							'rows'  => 2,
						),
					),
					$tpl( 'pending', 'Prijatá (čaká)' ),
					$tpl( 'confirmed', 'Potvrdená' ),
					$tpl( 'changed', 'Zmenená' ),
					$tpl( 'cancelled', 'Zrušená' ),
					$tpl( 'reminder', 'Pripomienka' ),
					$tpl( 'waitlist', 'Náhradník – uvoľnený termín' )
				),
			),
			'consents' => array(
				'Súhlasy',
				array(
					array(
						'key'      => 'consent_all',
						'label'    => 'Označiť všetko',
						'type'     => 'checkbox',
						'cb_label' => 'Zobraziť nad súhlasmi voľbu „Označiť všetky možnosti“',
					),
					array(
						'key'   => 'terms_text',
						'label' => 'Všeobecné obchodné podmienky',
						'type'  => 'textarea',
						'rows'  => 16,
						'help'  => 'Zákazník s nimi musí súhlasiť. Vo formulári sa otvoria v okne. Odseky oddeľte prázdnym riadkom, nadpis začnite „## “. Značky: {prevadzka}, {adresa}, {email}, {telefon}, {storno_hodin}, {storno} (text zo záložky Storno). Na samostatnú stránku ich vložíte shortcodom [rezervacie_dokument typ="vop"].',
					),
					array(
						'key'   => 'terms_url',
						'label' => 'Obchodné podmienky – odkaz',
						'type'  => 'url',
						'help'  => 'Nepovinné. Ak je vyplnený, formulár odkazuje na túto adresu (stránka alebo PDF) namiesto textu vyššie.',
					),
					array(
						'key'   => 'privacy_text',
						'label' => 'Zásady ochrany osobných údajov',
						'type'  => 'textarea',
						'rows'  => 16,
						'help'  => 'Rovnaký zápis a značky ako pri podmienkach. Shortcode: [rezervacie_dokument typ="ochrana"].',
					),
					array(
						'key'   => 'privacy_url',
						'label' => 'Ochrana osobných údajov – odkaz',
						'type'  => 'url',
						'help'  => 'Nepovinné. Ak je vyplnený, použije sa namiesto textu vyššie.',
					),
					array(
						'key'      => 'marketing_enabled',
						'label'    => 'Súhlas s marketingom',
						'type'     => 'checkbox',
						'cb_label' => 'Pýtať si vo formulári nepovinný súhlas s marketingom',
					),
					array(
						'key'   => 'marketing_label',
						'label' => 'Súhlas s marketingom – znenie',
						'class' => 'large-text',
					),
					array(
						'key'   => 'marketing_detail',
						'label' => 'Súhlas s marketingom – podrobnosti',
						'type'  => 'textarea',
						'rows'  => 6,
						'help'  => 'Rozbalí sa po kliknutí na „Podrobnosti“. Dátum udelenia súhlasu sa ukladá pri zákazníkovi.',
					),
				),
			),
			'cancel'   => array(
				'Storno',
				array(
					array(
						'key'      => 'cancel_allowed',
						'label'    => 'Online zrušenie',
						'type'     => 'checkbox',
						'cb_label' => 'Zákazník môže zrušiť rezerváciu cez odkaz v e-maile',
					),
					array(
						'key'    => 'cancel_hours_before',
						'label'  => 'Zrušenie najneskôr',
						'type'   => 'number',
						'suffix' => 'hodín pred termínom',
					),
					array(
						'key'   => 'cancel_policy',
						'label' => 'Storno podmienky (text vo formulári)',
						'type'  => 'textarea',
						'rows'  => 3,
					),
				),
			),
			'payments' => array(
				'Platby',
				array(
					array(
						'key'      => 'qr_enabled',
						'label'    => 'QR platby',
						'type'     => 'checkbox',
						'cb_label' => 'Zobrazovať QR kód (PAY by square) a údaje na prevod v potvrdení a e-mailoch',
					),
					array(
						'key'   => 'iban',
						'label' => 'IBAN',
						'help'  => 'Peniaze idú priamo na váš účet. Pripísanie platby si overujete v banke a potvrdíte v zozname Platby.',
					),
					array(
						'key'   => 'bic',
						'label' => 'BIC/SWIFT (nepovinné)',
						'class' => 'small-text',
					),
					array(
						'key'   => 'beneficiary',
						'label' => 'Príjemca (meno na účte)',
					),
					array(
						'key'    => 'qr_due_days',
						'label'  => 'Splatnosť',
						'type'   => 'number',
						'suffix' => 'dní od vytvorenia (0 = deň termínu)',
					),
					array(
						'key'      => 'online_enabled',
						'label'    => 'Online platby kartou',
						'type'     => 'checkbox',
						'cb_label' => 'Stripe Checkout (karta, Apple Pay, Google Pay)',
					),
					array(
						'key'   => 'stripe_secret',
						'label' => 'Stripe Secret key',
						'class' => 'regular-text',
						'help'  => 'sk_test_… na skúšanie, sk_live_… naostro. Stripe → Developers → API keys.',
					),
					array(
						'key'   => 'stripe_webhook_secret',
						'label' => 'Stripe Webhook secret',
						'class' => 'regular-text',
						'help'  => 'whsec_… Webhook URL: <code>' . esc_html( rest_url( 'rzv/v1/stripe/webhook' ) ) . '</code>, udalosti <code>checkout.session.completed</code> a <code>checkout.session.async_payment_succeeded</code>. Bez webhooku sa platba overí pri návrate zákazníka zo Stripe.',
					),
					array(
						'key'     => 'payment_mode',
						'label'   => 'Kedy platiť online',
						'type'    => 'select',
						'options' => array(
							'deposit'  => 'Len služby s nastavenou „platbou vopred“ (záloha)',
							'full'     => 'Vždy celú sumu pri rezervácii',
							'optional' => 'Dobrovoľne – zálohy povinné, ostatné môže zaplatiť online',
						),
					),
					array(
						'key'    => 'payment_timeout',
						'label'  => 'Čas na zaplatenie',
						'type'   => 'number',
						'suffix' => 'minút (potom sa termín uvoľní; Stripe min. 30)',
					),
					array(
						'key'   => 'tpl_payment_text',
						'label' => 'Text platby v e-maile',
						'type'  => 'textarea',
						'rows'  => 5,
						'help'  => 'Premenné: {iban} {suma} {vs} {qr_odkaz} {prijemca}. Do šablón e-mailov sa vkladá ako {platba}.',
					),
				),
			),
			'vouchers' => array(
				'Poukážky',
				array(
					array(
						'key'     => 'voucher_page',
						'label'   => 'Predajná stránka',
						'type'    => 'select',
						'options' => $pages,
						'help'    => 'Stránka so shortcode <code>[rezervacie_poukazky]</code>.',
					),
					array(
						'key'   => 'voucher_prefix',
						'label' => 'Predpona kódu',
						'class' => 'small-text',
						'help'  => 'Napr. DAR → DAR-7KQ2-M9XA',
					),
					array(
						'key'   => 'voucher_intro',
						'label' => 'Úvodný text na predajnej stránke',
						'type'  => 'textarea',
						'rows'  => 2,
					),
					array(
						'key'   => 'voucher_terms',
						'label' => 'Podmienky na poukážke',
						'type'  => 'textarea',
						'rows'  => 3,
					),
					array(
						'key'    => 'voucher_pay_days',
						'label'  => 'Nezaplatené objednávky zrušiť po',
						'type'   => 'number',
						'suffix' => 'dňoch',
					),
					array(
						'key'   => 'tpl_voucher_order_subject',
						'label' => 'Objednávka – predmet',
					),
					array(
						'key'   => 'tpl_voucher_order_body',
						'label' => 'Objednávka – text',
						'type'  => 'textarea',
						'rows'  => 6,
						'help'  => 'Premenné: {meno} {poukazka} {cena} {kod} {platba} {prevadzka}',
					),
					array(
						'key'   => 'tpl_voucher_subject',
						'label' => 'Poukážka – predmet',
					),
					array(
						'key'   => 'tpl_voucher_body',
						'label' => 'Poukážka – text',
						'type'  => 'textarea',
						'rows'  => 6,
						'help'  => 'Premenné: {meno} {poukazka} {kod} {platnost} {odkaz} {prevadzka}',
					),
				),
			),
			'ratings'  => array(
				'Hodnotenia',
				array(
					array(
						'key'      => 'ratings_enabled',
						'label'    => 'Zber hodnotení',
						'type'     => 'checkbox',
						'cb_label' => 'Po návšteve poslať zákazníkovi e-mail so žiadosťou o hodnotenie',
					),
					array(
						'key'     => 'ratings_mode',
						'label'   => 'Kde hodnotiť',
						'type'    => 'select',
						'options' => array(
							'internal' => 'U nás (hviezdičky + komentár)',
							'both'     => 'U nás a pri dobrom hodnotení pozvať aj na verejný portál',
							'external' => 'Priamo na verejnom portáli (napr. Google)',
						),
					),
					array(
						'key'   => 'ratings_external_url',
						'label' => 'Odkaz na verejné recenzie',
						'type'  => 'url',
						'help'  => 'Napr. odkaz „Napísať recenziu“ z Google profilu firmy.',
					),
					array(
						'key'   => 'ratings_external_name',
						'label' => 'Názov portálu',
						'class' => 'small-text',
					),
					array(
						'key'    => 'ratings_threshold',
						'label'  => 'Pozitívne od',
						'type'   => 'number',
						'suffix' => 'hviezdičiek',
					),
					array(
						'key'      => 'ratings_autopublish',
						'label'    => 'Zverejňovanie',
						'type'     => 'checkbox',
						'cb_label' => 'Pozitívne hodnotenia zverejniť automaticky (ostatné čakajú na schválenie)',
					),
					array(
						'key'    => 'ratings_delay_hours',
						'label'  => 'Poslať po',
						'type'   => 'number',
						'step'   => '0.5',
						'suffix' => 'hodinách od konca návštevy',
					),
					array(
						'key'   => 'tpl_rating_subject',
						'label' => 'E-mail – predmet',
					),
					array(
						'key'   => 'tpl_rating_body',
						'label' => 'E-mail – text',
						'type'  => 'textarea',
						'rows'  => 6,
						'help'  => 'Premenné ako pri rezerváciách + {hodnotenie} (odkaz na hodnotenie).',
					),
				),
			),
			'loyalty'  => array(
				'Vernostný program',
				array(
					array(
						'key'      => 'loyalty_enabled',
						'label'    => 'Vernostný program',
						'type'     => 'checkbox',
						'cb_label' => 'Zapnúť – zákazník dostane zľavu podľa úrovne automaticky (rozpozná sa podľa e-mailu)',
					),
					array(
						'key'     => 'loyalty_basis',
						'label'   => 'Úroveň podľa',
						'type'    => 'select',
						'options' => array(
							'visits' => 'Počtu návštev',
							'spend'  => 'Útraty (€)',
						),
					),
					array(
						'key'   => 'loyalty_levels',
						'label' => 'Úrovne',
						'type'  => 'levels',
						'help'  => 'Návšteva = zrealizovaná rezervácia. Prázdny názov = úroveň sa nepoužije.',
					),
					array(
						'key'      => 'loyalty_combine',
						'label'    => 'So zľavovým kódom',
						'type'     => 'checkbox',
						'cb_label' => 'Vernostnú zľavu sčítať so zľavovým kódom (inak sa pri kóde nepoužije)',
					),
				),
			),
			'look'     => array(
				'Vzhľad formulára',
				array(
					array(
						'key'     => 'look_preset',
						'label'   => 'Štýl',
						'type'    => 'select',
						'options' => array(
							'theme'  => 'Podľa témy webu (farby a písma sa preberú zo stránky)',
							'light'  => 'Svetlý (biele pozadie, farba zvýraznenia z témy)',
							'dark'   => 'Tmavý',
							'custom' => 'Vlastné farby (nižšie)',
						),
						'help'    => 'Pre jednu stránku sa dá štýl zmeniť aj v shortcode: <code>[rezervacie preset="dark" accent="#0a7a55" radius="6" buttons="square" class="moja-trieda"]</code>. Téma môže formulár doladiť premennými <code>.rzv-widget { --rzv-accent: …; --rzv-radius: …; }</code> alebo súborom <code>rezervacie/widget.css</code> v priečinku témy.',
					),
					array(
						'key'      => 'look_custom_color',
						'label'    => 'Farba zvýraznenia',
						'type'     => 'checkbox',
						'cb_label' => 'Použiť „Hlavnú farbu“ nižšie namiesto farby z témy',
					),
					array(
						'key'   => 'color_primary',
						'label' => 'Hlavná farba',
						'type'  => 'color',
						'help'  => 'Použije sa pri štýle „Vlastné farby“, pri zaškrtnutej voľbe vyššie a ako náhrada, keď téma farbu neposkytuje. Používa sa aj v e-mailoch a na poukážkach.',
					),
					array(
						'key'   => 'look_color_bg',
						'label' => 'Pozadie (vlastné farby)',
						'type'  => 'color',
					),
					array(
						'key'   => 'look_color_text',
						'label' => 'Text (vlastné farby)',
						'type'  => 'color',
					),
					array(
						'key'    => 'look_radius',
						'label'  => 'Zaoblenie rohov',
						'type'   => 'number',
						'suffix' => 'px (0 = hranaté)',
					),
					array(
						'key'     => 'look_buttons',
						'label'   => 'Tvar tlačidiel',
						'type'    => 'select',
						'options' => array(
							'pill'   => 'Úplne zaoblené',
							'round'  => 'Mierne zaoblené',
							'square' => 'Hranaté',
						),
					),
					array(
						'key'     => 'look_layout',
						'label'   => 'Výber kategórie',
						'type'    => 'select',
						'options' => array(
							'cards' => 'Dlaždice s počtom služieb',
							'chips' => 'Jednoduché štítky v riadku',
						),
					),
					array(
						'key'      => 'look_steps',
						'label'    => 'Ukazovateľ krokov',
						'type'     => 'checkbox',
						'cb_label' => 'Zobraziť priebeh (Služba → Termín → Vaše údaje)',
					),
					array(
						'key'    => 'look_width',
						'label'  => 'Najväčšia šírka',
						'type'   => 'number',
						'suffix' => 'px',
					),
					array(
						'key'   => 'look_css',
						'label' => 'Vlastné CSS',
						'type'  => 'textarea',
						'rows'  => 5,
						'help'  => 'Nepovinné. Napr. <code>.rzv-widget { --rzv-heading-font: Georgia, serif; }</code>',
					),
					array(
						'key'   => 'show_prices',
						'label' => 'Zobrazovať ceny',
						'type'  => 'checkbox',
					),
					array(
						'key'   => 'show_duration',
						'label' => 'Zobrazovať trvanie',
						'type'  => 'checkbox',
					),
				),
			),
		);
		return apply_filters( 'rezervacie_settings_tabs', $tabs );
	}

	/**
	 * Uloží nastavenia zvolenej záložky (POST s overeným nonce) a presmeruje späť na stránku nastavení.
	 */
	public static function save(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- iba zistenie, či ide o odoslanie formulára; nonce sa overuje hneď nižšie cez check_admin_referer().
		if ( 'POST' !== $method || empty( $_POST['rzv_settings_tab'] ) ) {
			return;
		}
		check_admin_referer( 'rzv_settings' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Nedostatočné oprávnenia.' );
		}
		$tab  = sanitize_key( $_POST['rzv_settings_tab'] );
		$tabs = self::tabs();
		if ( ! isset( $tabs[ $tab ] ) ) {
			return;
		}
		$in  = wp_unslash( $_POST['s'] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- každé pole sa nižšie sanitizuje podľa svojho typu.
		$all = Settings::all();
		foreach ( $tabs[ $tab ][1] as $f ) {
			$k = $f['key'];
			$v = $in[ $k ] ?? null;
			switch ( $f['type'] ?? 'text' ) {
				case 'checkbox':
					$all[ $k ] = $v ? 1 : 0;
					break;
				case 'number':
					$num       = (float) $v;
					$all[ $k ] = (float) (int) $num === $num ? (int) $num : $num;
					break;
				case 'textarea':
					$all[ $k ] = sanitize_textarea_field( (string) $v );
					break;
				case 'select':
					$all[ $k ] = isset( $f['options'][ (string) $v ] ) ? (string) $v : (string) array_key_first( $f['options'] );
					break;
				case 'email':
					$all[ $k ] = sanitize_email( (string) $v );
					break;
				case 'url':
					$all[ $k ] = esc_url_raw( (string) $v );
					break;
				case 'color':
					$all[ $k ] = sanitize_hex_color( (string) $v ) ?: '#c2185b';
					break;
				case 'hours':
					$all[ $k ] = Crud::parse_days( (array) ( $v['days'] ?? array() ) );
					break;
				case 'levels':
					$all[ $k ] = array();
					foreach ( (array) $v as $l ) {
						if ( '' !== trim( (string) ( $l['name'] ?? '' ) ) && (float) ( $l['min'] ?? 0 ) > 0 ) {
							$all[ $k ][] = array(
								'name'     => sanitize_text_field( $l['name'] ),
								'min'      => (float) $l['min'],
								'discount' => min( 100, max( 0, (float) ( $l['discount'] ?? 0 ) ) ),
							);
						}
					}
					break;
				default:
					$all[ $k ] = sanitize_text_field( (string) $v );
			}
		}
		if ( 'payments' === $tab ) {
			$all['iban'] = strtoupper( preg_replace( '/\s+/', '', (string) $all['iban'] ) );
			if ( '' !== $all['iban'] && ! \Rezervacie\PayBySquare::iban_valid( $all['iban'] ) ) {
				set_transient( 'rzv_settings_err', 'IBAN nie je platný – skontrolujte ho.', 60 );
				$all['qr_enabled'] = 0;
			}
			if ( $all['online_enabled'] && ! preg_match( '/^(sk|rk)_(test|live)_/', (string) $all['stripe_secret'] ) ) {
				set_transient( 'rzv_settings_err', 'Stripe Secret key musí začínať sk_test_ alebo sk_live_.', 60 );
				$all['online_enabled'] = 0;
			}
		}
		Settings::save( $all );
		do_action( 'rezervacie_settings_saved', $tab, $in );
		wp_safe_redirect( admin_url( 'admin.php?page=rzv-settings&tab=' . $tab . '&saved=1' ) );
		exit;
	}

	/**
	 * Vypíše stránku nastavení so záložkami a formulárom zvolenej záložky.
	 */
	public static function render(): void {
		$tabs = self::tabs();
		$tab  = sanitize_key( wp_unslash( $_GET['tab'] ?? 'general' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- voľba záložky, iba čítanie.
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'general';
		}
		$s = Settings::all();
		echo '<div class="wrap rzv-admin"><h1>Nastavenia rezervácií</h1>';
		if ( ! empty( $_GET['saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- iba zobrazenie hlášky po uložení.
			echo '<div class="notice notice-success is-dismissible"><p>Nastavenia uložené.</p></div>';
		}
		$err = get_transient( 'rzv_settings_err' );
		if ( $err ) {
			delete_transient( 'rzv_settings_err' );
			echo '<div class="notice notice-error"><p>' . esc_html( $err ) . '</p></div>';
		}
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $k => [$label] ) {
			printf( '<a href="%s" class="nav-tab%s">%s</a>', esc_url( admin_url( 'admin.php?page=rzv-settings&tab=' . $k ) ), $k === $tab ? ' nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav><form method="post">';
		wp_nonce_field( 'rzv_settings' );
		echo '<input type="hidden" name="rzv_settings_tab" value="' . esc_attr( $tab ) . '"><table class="form-table" role="presentation"><tbody>';
		foreach ( $tabs[ $tab ][1] as $f ) {
			$k    = $f['key'];
			$name = 's[' . $k . ']';
			$v    = $s[ $k ] ?? '';
			echo '<tr><th scope="row">' . esc_html( $f['label'] ) . '</th><td>';
			switch ( $f['type'] ?? 'text' ) {
				case 'checkbox':
					printf( '<label><input type="checkbox" name="%s" value="1"%s> %s</label>', esc_attr( $name ), checked( (bool) $v, true, false ), esc_html( $f['cb_label'] ?? 'Áno' ) );
					break;
				case 'number':
					printf( '<input type="number" name="%s" value="%s" class="small-text" step="%s" min="0"> %s', esc_attr( $name ), esc_attr( (string) $v ), esc_attr( $f['step'] ?? '1' ), esc_html( $f['suffix'] ?? '' ) );
					break;
				case 'textarea':
					printf( '<textarea name="%s" rows="%d" class="large-text">%s</textarea>', esc_attr( $name ), (int) ( $f['rows'] ?? 4 ), esc_textarea( (string) $v ) );
					break;
				case 'select':
					printf( '<select name="%s">', esc_attr( $name ) );
					foreach ( $f['options'] as $ok => $ol ) {
						printf( '<option value="%s"%s>%s</option>', esc_attr( (string) $ok ), selected( (string) $v, (string) $ok, false ), esc_html( $ol ) );
					}
					echo '</select>';
					break;
				case 'color':
					printf( '<input type="color" name="%s" value="%s">', esc_attr( $name ), esc_attr( (string) $v ) );
					break;
				case 'hours':
					Crud::hours_editor(
						$name,
						array(
							'custom' => true,
							'days'   => $v,
						),
						false
					);
					break;
				case 'levels':
					echo '<table class="rzv-levels"><thead><tr><th>Názov</th><th>Od (návštev / €)</th><th>Zľava %</th></tr></thead><tbody>';
					$levels = array_values( (array) $v );
					for ( $i = 0; $i < 3; $i++ ) {
						$l = $levels[ $i ] ?? array(
							'name'     => '',
							'min'      => '',
							'discount' => '',
						);
						printf(
							'<tr><td><input type="text" name="%1$s[%2$d][name]" value="%3$s"></td><td><input type="number" step="0.01" min="0" class="small-text" name="%1$s[%2$d][min]" value="%4$s"></td><td><input type="number" step="0.5" min="0" max="100" class="small-text" name="%1$s[%2$d][discount]" value="%5$s"></td></tr>',
							esc_attr( $name ),
							(int) $i,
							esc_attr( $l['name'] ),
							esc_attr( (string) $l['min'] ),
							esc_attr( (string) $l['discount'] )
						);
					}
					echo '</tbody></table>';
					break;
				default:
					$type = in_array( $f['type'] ?? '', array( 'email', 'url' ), true ) ? $f['type'] : 'text';
					printf( '<input type="%s" name="%s" value="%s" class="%s">', esc_attr( $type ), esc_attr( $name ), esc_attr( (string) $v ), esc_attr( $f['class'] ?? 'regular-text' ) );
			}
			if ( ! empty( $f['help'] ) ) {
				echo '<p class="description">' . wp_kses_post( $f['help'] ) . '</p>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		if ( 'emails' === $tab ) {
			echo '<h2>Premenné v šablónach</h2><ul class="rzv-placeholders">';
			foreach ( Mailer::PLACEHOLDERS as $k => $l ) {
				echo '<li><code>' . esc_html( $k ) . '</code> ' . esc_html( $l ) . '</li>';
			}
			echo '</ul>';
		}
		if ( 'general' === $tab ) {
			echo '<h2>Vloženie na web</h2><p>Shortcode: <code>[rezervacie]</code>, len kategória: <code>[rezervacie category="ID"]</code>, len služba: <code>[rezervacie service="ID"]</code>, konkrétny pracovník: <code>[rezervacie worker="ID"]</code>.</p>';
		}
		submit_button( 'Uložiť' );
		echo '</form></div>';
	}
}
