<?php
/**
 * Súhlasy vo formulári: obchodné podmienky, zásady ochrany osobných údajov a súhlas s marketingom.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Texty dokumentov sa upravujú v Nastavenia → Súhlasy. Sú to obyčajné texty: odseky oddeľuje prázdny riadok,
 * riadok začínajúci „## “ je nadpis. Značky {prevadzka}, {adresa}, {email}, {telefon}, {storno_hodin} a {storno}
 * sa nahradia údajmi z nastavení.
 */
class Consents {

	const DOCS = array(
		'vop'       => array( 'terms_text', 'Všeobecné obchodné podmienky' ),
		'ochrana'   => array( 'privacy_text', 'Zásady ochrany osobných údajov' ),
		'marketing' => array( 'marketing_detail', 'Súhlas s marketingom' ),
	);

	/**
	 * Zaregistruje shortcode [rezervacie_dokument typ="vop|ochrana|marketing"].
	 */
	public static function init(): void {
		add_shortcode( 'rezervacie_dokument', array( self::class, 'shortcode' ) );
	}

	/**
	 * Predvolené hodnoty nastavení (vzorové texty na úpravu).
	 *
	 * @return array<string,mixed> Kľúč => hodnota.
	 */
	public static function defaults(): array {
		return array(
			'consent_all'       => 1,
			'terms_text'        => implode(
				"\n\n",
				array(
					'## 1. Úvodné ustanovenia',
					'Tieto podmienky upravujú online rezerváciu termínov v prevádzke {prevadzka}, {adresa} (ďalej len „prevádzka“). Odoslaním rezervácie zákazník potvrdzuje, že sa s nimi oboznámil a súhlasí s nimi.',
					'## 2. Rezervácia termínu',
					'Rezervácia vzniká odoslaním rezervačného formulára. Prevádzka ju potvrdí e-mailom na adresu, ktorú zákazník uviedol. Zákazník je povinný uviesť pravdivé a úplné kontaktné údaje.',
					'Prevádzka môže rezerváciu z prevádzkových alebo zdravotných dôvodov zmeniť alebo zrušiť. Zákazníka o tom bez zbytočného odkladu informuje a ponúkne mu náhradný termín.',
					'## 3. Ceny a platba',
					'Ceny služieb sa riadia cenníkom platným v deň rezervácie. Cena označená „od“ je orientačná; konečnú cenu určí prevádzka podľa rozsahu ošetrenia a zákazníkovi ju oznámi pred jeho začatím. Ak nie je uvedené inak, platí sa na prevádzke po ošetrení.',
					'## 4. Zrušenie a zmena rezervácie',
					'Rezerváciu možno bezplatne zrušiť alebo zmeniť najneskôr {storno_hodin} hodín pred termínom, a to odkazom v rezervačnom e-maile alebo telefonicky na čísle {telefon}.',
					'{storno}',
					'## 5. Meškanie',
					'Ak zákazník mešká, prevádzka môže ošetrenie primerane skrátiť alebo ho presunúť na iný termín, aby neobmedzila ďalších zákazníkov.',
					'## 6. Zdravotný stav a kontraindikácie',
					'Zákazník je povinný pred ošetrením pravdivo informovať o svojom zdravotnom stave, tehotenstve, užívaných liekoch a alergiách. Prevádzka môže ošetrenie odmietnuť alebo prerušiť, ak by mohlo ohroziť zdravie zákazníka.',
					'## 7. Reklamácie',
					'Reklamáciu služby možno uplatniť bez zbytočného odkladu osobne na prevádzke alebo e-mailom na {email}. Prevádzka ju vybaví najneskôr do 30 dní. Spotrebiteľ sa môže obrátiť aj na Slovenskú obchodnú inšpekciu (www.soi.sk) so žiadosťou o alternatívne riešenie sporu.',
					'## 8. Ochrana osobných údajov',
					'Spracúvanie osobných údajov sa riadi Zásadami ochrany osobných údajov, ktoré sú dostupné v rezervačnom formulári.',
					'## 9. Záverečné ustanovenia',
					'Tieto podmienky sú platné odo dňa ich zverejnenia. Prevádzka ich môže meniť; pre rezerváciu platí znenie účinné v čase jej odoslania. Vzťahy neupravené týmito podmienkami sa riadia právnym poriadkom Slovenskej republiky.',
				)
			),
			'privacy_text'      => implode(
				"\n\n",
				array(
					'## Prevádzkovateľ',
					'{prevadzka}, {adresa}, e-mail {email}, telefón {telefon}.',
					'## Aké údaje spracúvame',
					'Meno a priezvisko, e-mail, telefónne číslo, údaje o rezervácii (služba, termín, poznámka) a odpovede na otázky v rezervačnom formulári. Tie môžu obsahovať aj údaje o zdravotnom stave potrebné na posúdenie, či je ošetrenie pre vás vhodné.',
					'## Na aký účel a na akom právnom základe',
					'Vybavenie rezervácie a poskytnutie služby vrátane potvrdení a pripomienok termínu – plnenie zmluvy (čl. 6 ods. 1 písm. b) GDPR).',
					'Účtovné a daňové povinnosti – plnenie zákonnej povinnosti (čl. 6 ods. 1 písm. c) GDPR).',
					'Zasielanie noviniek a ponúk – len na základe vášho súhlasu (čl. 6 ods. 1 písm. a) GDPR), ktorý môžete kedykoľvek odvolať.',
					'Údaje o zdravotnom stave – na základe vášho výslovného súhlasu, ktorý dávate ich uvedením vo formulári (čl. 9 ods. 2 písm. a) GDPR).',
					'## Ako dlho údaje uchovávame',
					'Údaje o rezerváciách 3 roky od poslednej návštevy, účtovné doklady 10 rokov, údaje na marketing do odvolania súhlasu.',
					'## Komu údaje poskytujeme',
					'Údaje spracúvame sami. Prístup k nim môžu mať len poskytovatelia technických služieb, ktoré na prevádzku rezervačného systému používame (webhosting, e-mail, kalendár). Údaje nepredávame a neposkytujeme tretím stranám na ich vlastné účely.',
					'## Vaše práva',
					'Máte právo na prístup k údajom, ich opravu, vymazanie, obmedzenie spracúvania a prenosnosť, právo namietať proti spracúvaniu a právo kedykoľvek odvolať súhlas. Stačí napísať na {email}. Máte tiež právo podať sťažnosť na Úrad na ochranu osobných údajov SR (www.dataprotection.gov.sk).',
				)
			),
			'marketing_enabled' => 1,
			'marketing_label'   => 'Súhlasím so spracovaním osobných údajov pre {prevadzka} na marketingové účely a s ich použitím na účely priameho marketingu',
			'marketing_detail'  => implode(
				"\n\n",
				array(
					'Súhlas udeľujete prevádzke {prevadzka} na zasielanie noviniek, akciových ponúk a informácií o službách e-mailom alebo SMS na kontakty, ktoré ste uviedli pri rezervácii.',
					'Súhlas je dobrovoľný a rezervácia od neho nezávisí. Platí do odvolania – odvolať ho môžete kedykoľvek e-mailom na {email} alebo telefonicky na čísle {telefon}.',
					'Viac sa dočítate v Zásadách ochrany osobných údajov.',
				)
			),
		);
	}

	/**
	 * Text z nastavení s doplnenými údajmi prevádzky.
	 *
	 * @param string $key Kľúč nastavenia (terms_text, privacy_text, marketing_label, marketing_detail).
	 * @return string Text bez značiek.
	 */
	public static function text( string $key ): string {
		$text = strtr(
			(string) Settings::get( $key, '' ),
			array(
				'{prevadzka}'    => (string) Settings::get( 'business_name' ),
				'{adresa}'       => (string) Settings::get( 'business_address' ),
				'{email}'        => (string) Settings::get( 'business_email' ),
				'{telefon}'      => (string) Settings::get( 'business_phone' ),
				'{storno_hodin}' => (string) (int) Settings::get( 'cancel_hours_before', 24 ),
				'{storno}'       => trim( (string) Settings::get( 'cancel_policy', '' ) ),
			)
		);
		// Prázdne odseky po nevyplnených značkách vynechať.
		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", str_replace( "\r", '', $text ) ) );
	}

	/**
	 * Prevedie text dokumentu na bezpečné HTML (odseky a nadpisy).
	 *
	 * @param string $text Text dokumentu.
	 * @return string HTML.
	 */
	public static function html( string $text ): string {
		$out = '';
		foreach ( preg_split( "/\n\s*\n/", trim( $text ) ) ?: array() as $block ) {
			$block = trim( $block );
			if ( '' === $block ) {
				continue;
			}
			$out .= str_starts_with( $block, '## ' )
				? '<h3>' . esc_html( substr( $block, 3 ) ) . '</h3>'
				: '<p>' . nl2br( esc_html( $block ) ) . '</p>';
		}
		return $out;
	}

	/**
	 * Údaje o súhlasoch pre verejný formulár.
	 *
	 * @return array<string,mixed> Texty a prepínače.
	 */
	public static function public_config(): array {
		return array(
			'all'              => (bool) Settings::get( 'consent_all' ),
			'terms_url'        => (string) Settings::get( 'terms_url' ),
			'terms_text'       => Settings::get( 'terms_url' ) ? '' : self::text( 'terms_text' ),
			'privacy_url'      => (string) Settings::get( 'privacy_url' ),
			'privacy_text'     => Settings::get( 'privacy_url' ) ? '' : self::text( 'privacy_text' ),
			'marketing'        => (bool) Settings::get( 'marketing_enabled' ),
			'marketing_label'  => self::text( 'marketing_label' ),
			'marketing_detail' => self::text( 'marketing_detail' ),
		);
	}

	/**
	 * Shortcode [rezervacie_dokument typ="vop"] – vypíše dokument na samostatnej stránke.
	 *
	 * @param array<string,mixed>|string $atts Atribúty: typ = vop, ochrana alebo marketing.
	 * @return string HTML dokumentu.
	 */
	public static function shortcode( $atts ): string {
		$typ = sanitize_key( is_array( $atts ) ? ( $atts['typ'] ?? 'vop' ) : 'vop' );
		if ( ! isset( self::DOCS[ $typ ] ) ) {
			return '';
		}
		return '<div class="rzv-document">' . self::html( self::text( self::DOCS[ $typ ][0] ) ) . '</div>';
	}
}
