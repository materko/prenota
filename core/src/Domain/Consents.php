<?php

/**
 * - Súhlasy vo formulári: obchodné podmienky, zásady ochrany osobných údajov a súhlas s marketingom.
 * - Texty dokumentov sa upravujú v nastaveniach; odseky oddeľuje prázdny riadok, nadpis začína „## “.
 * - Značky {prevadzka}, {adresa}, {email}, {telefon}, {storno_hodin} a {storno} nahradia údaje z nastavení.
 */

declare(strict_types=1);

namespace Prenota\Core\Domain;

use Prenota\Core\Kernel;
use Prenota\Core\Text\Html;
use Prenota\Core\Text\Sanitize;

use function Prenota\Core\__;

final class Consents
{
    /**
     * Typ dokumentu shortcodu => [kľúč nastavenia s textom, popis pre programátora].
     */
    public const DOCS = [
        'vop'       => ['terms_text', 'Terms and conditions'],
        'ochrana'   => ['privacy_text', 'Privacy policy'],
        'marketing' => ['marketing_detail', 'Marketing consent'],
    ];

    public function __construct(private Kernel $k)
    {
    }

    /**
     * Predvolené hodnoty nastavení (vzorové texty na úpravu).
     *
     * @return array<string,mixed> Kľúč => hodnota.
     */
    public function defaults(): array
    {
        return [
            'consent_all'       => 1,
            /* translators: Keep the {tokens} unchanged. Lines starting with "## " are headings. */
            'terms_text'        => implode("\n\n", $this->termsParagraphs()),
            /* translators: Keep the {tokens} unchanged. Lines starting with "## " are headings. */
            'privacy_text'      => implode("\n\n", $this->privacyParagraphs()),
            'marketing_enabled' => 1,
            /* translators: Keep the {tokens} unchanged. */
            'marketing_label'   => __(
                'I agree to the processing of my personal data by {prevadzka} for marketing purposes '
                . 'and to its use for direct marketing',
                'rezervacie'
            ),
            /* translators: Keep the {tokens} unchanged. */
            'marketing_detail'  => implode("\n\n", $this->marketingParagraphs()),
        ];
    }

    /**
     * Odseky vzorového textu obchodných podmienok.
     *
     * @return list<string>
     */
    private function termsParagraphs(): array
    {
        return [
            __('## 1. Introductory provisions', 'rezervacie'),
            __(
                'These terms govern online appointment booking at {prevadzka}, {adresa} ("the business"). '
                . 'By submitting a booking, the customer confirms that they have read and agree to these terms.',
                'rezervacie'
            ),
            __('## 2. Booking an appointment', 'rezervacie'),
            __(
                'A booking is created by submitting the booking form. The business confirms it by e-mail '
                . 'to the address the customer provided. The customer must provide true and complete contact details.',
                'rezervacie'
            ),
            __(
                'The business may change or cancel a booking for operational or health reasons. It will inform '
                . 'the customer without undue delay and offer an alternative appointment.',
                'rezervacie'
            ),
            __('## 3. Prices and payment', 'rezervacie'),
            __(
                'Service prices follow the price list valid on the booking date. A price marked "from" is '
                . 'indicative; the business determines the final price based on the scope of the treatment and '
                . 'informs the customer before it begins. Unless stated otherwise, payment is made at the '
                . 'business after the treatment.',
                'rezervacie'
            ),
            __('## 4. Cancelling and changing a booking', 'rezervacie'),
            __(
                'A booking can be cancelled or changed free of charge at least {storno_hodin} hours before '
                . 'the appointment, using the link in the booking e-mail or by phone at {telefon}.',
                'rezervacie'
            ),
            '{storno}',
            __('## 5. Lateness', 'rezervacie'),
            __(
                'If the customer is late, the business may reasonably shorten the treatment or move it to '
                . 'another time, so as not to inconvenience other customers.',
                'rezervacie'
            ),
            __('## 6. Health condition and contraindications', 'rezervacie'),
            __(
                "Before the treatment, the customer must truthfully disclose their health condition, pregnancy, "
                . "medication, and allergies. The business may refuse or stop the treatment if it could endanger "
                . "the customer's health.",
                'rezervacie'
            ),
            __('## 7. Complaints', 'rezervacie'),
            __(
                'A complaint about the service can be made without undue delay in person at the business or by '
                . 'e-mail to {email}. The business will resolve it within 30 days at the latest. The consumer may '
                . 'also contact the Slovak Trade Inspection (www.soi.sk) to request alternative dispute resolution.',
                'rezervacie'
            ),
            __('## 8. Personal data protection', 'rezervacie'),
            __(
                'The processing of personal data is governed by the Privacy Policy, available in the booking form.',
                'rezervacie'
            ),
            __('## 9. Final provisions', 'rezervacie'),
            __(
                'These terms are valid from the date of their publication. The business may change them; the '
                . 'version in effect at the time of submission applies to each booking. Matters not covered by '
                . 'these terms are governed by the laws of the Slovak Republic.',
                'rezervacie'
            ),
        ];
    }

    /**
     * Odseky vzorového textu zásad ochrany osobných údajov.
     *
     * @return list<string>
     */
    private function privacyParagraphs(): array
    {
        return [
            __('## Data controller', 'rezervacie'),
            __('{prevadzka}, {adresa}, e-mail {email}, phone {telefon}.', 'rezervacie'),
            __('## What data we process', 'rezervacie'),
            __(
                'First and last name, e-mail, phone number, booking details (service, appointment, note), and '
                . 'answers to the questions in the booking form. These may also include health information needed '
                . 'to assess whether the treatment is suitable for you.',
                'rezervacie'
            ),
            __('## For what purpose and on what legal basis', 'rezervacie'),
            __(
                'Processing the booking and providing the service, including confirmations and appointment '
                . 'reminders – performance of a contract (GDPR Art. 6(1)(b)).',
                'rezervacie'
            ),
            __(
                'Accounting and tax obligations – compliance with a legal obligation (GDPR Art. 6(1)(c)).',
                'rezervacie'
            ),
            __(
                'Sending news and offers – only based on your consent (GDPR Art. 6(1)(a)), which you can '
                . 'withdraw at any time.',
                'rezervacie'
            ),
            __(
                'Health data – based on your explicit consent, given by entering it in the form (GDPR Art. 9(2)(a)).',
                'rezervacie'
            ),
            __('## How long we keep the data', 'rezervacie'),
            __(
                'Booking data for 3 years from the last visit, accounting records for 10 years, marketing data '
                . 'until consent is withdrawn.',
                'rezervacie'
            ),
            __('## Who we share the data with', 'rezervacie'),
            __(
                'We process the data ourselves. Only providers of the technical services we use to run the '
                . 'booking system (web hosting, e-mail, calendar) may have access to it. We do not sell the data '
                . 'or provide it to third parties for their own purposes.',
                'rezervacie'
            ),
            __('## Your rights', 'rezervacie'),
            __(
                'You have the right to access, correct, erase and restrict the processing of your data, the '
                . 'right to data portability, the right to object to processing, and the right to withdraw '
                . 'consent at any time. Just write to {email}. You also have the right to file a complaint with '
                . 'the Slovak Data Protection Authority (www.dataprotection.gov.sk).',
                'rezervacie'
            ),
        ];
    }

    /**
     * Odseky vzorového textu súhlasu s marketingom.
     *
     * @return list<string>
     */
    private function marketingParagraphs(): array
    {
        return [
            __(
                'You grant consent to {prevadzka} to send news, promotional offers, and information about '
                . 'services by e-mail or SMS to the contact details you provided when booking.',
                'rezervacie'
            ),
            __(
                'Consent is voluntary and the booking does not depend on it. It is valid until withdrawn – you '
                . 'can withdraw it at any time by e-mail at {email} or by phone at {telefon}.',
                'rezervacie'
            ),
            __('You can read more in the Privacy Policy.', 'rezervacie'),
        ];
    }

    /**
     * Text z nastavení s doplnenými údajmi prevádzky.
     *
     * @param string $key Kľúč nastavenia (terms_text, privacy_text, marketing_label, marketing_detail).
     * @return string Text bez značiek.
     */
    public function text(string $key): string
    {
        $c    = $this->k->config();
        $text = strtr(
            (string) $c->get($key, ''),
            [
                '{prevadzka}'    => (string) $c->get('business_name'),
                '{adresa}'       => (string) $c->get('business_address'),
                '{email}'        => (string) $c->get('business_email'),
                '{telefon}'      => (string) $c->get('business_phone'),
                '{storno_hodin}' => (string) (int) $c->get('cancel_hours_before', 24),
                '{storno}'       => trim((string) $c->get('cancel_policy', '')),
            ]
        );
        // Prázdne odseky po nevyplnených značkách vynechať.
        return trim((string) preg_replace("/\n{3,}/", "\n\n", str_replace("\r", '', $text)));
    }

    /**
     * Prevedie text dokumentu na bezpečné HTML (odseky a nadpisy).
     *
     * @param string $text Text dokumentu.
     * @return string HTML.
     */
    public function html(string $text): string
    {
        $out = '';
        foreach (preg_split("/\n\s*\n/", trim($text)) ?: [] as $block) {
            $block = trim($block);
            if ('' === $block) {
                continue;
            }
            $out .= str_starts_with($block, '## ')
                ? '<h3>' . Html::esc(substr($block, 3)) . '</h3>'
                : '<p>' . nl2br(Html::esc($block)) . '</p>';
        }
        return $out;
    }

    /**
     * Údaje o súhlasoch pre verejný formulár.
     *
     * @return array<string,mixed> Texty a prepínače.
     */
    public function publicConfig(): array
    {
        $c = $this->k->config();
        return [
            'all'              => (bool) $c->get('consent_all'),
            'terms_url'        => (string) $c->get('terms_url'),
            'terms_text'       => $c->get('terms_url') ? '' : $this->text('terms_text'),
            'privacy_url'      => (string) $c->get('privacy_url'),
            'privacy_text'     => $c->get('privacy_url') ? '' : $this->text('privacy_text'),
            'marketing'        => (bool) $c->get('marketing_enabled'),
            'marketing_label'  => $this->text('marketing_label'),
            'marketing_detail' => $this->text('marketing_detail'),
        ];
    }

    /**
     * Dokument shortcodu [rezervacie_dokument typ="vop"] – HTML dokumentu daného typu.
     *
     * @param array<string,mixed>|string $atts Atribúty: typ = vop, ochrana alebo marketing.
     * @return string HTML dokumentu, alebo prázdny reťazec pre neznámy typ.
     */
    public function shortcode(array|string $atts): string
    {
        $typ = Sanitize::key(is_array($atts) ? (string) ($atts['typ'] ?? 'vop') : 'vop');
        if (!isset(self::DOCS[$typ])) {
            return '';
        }
        return '<div class="rzv-document">' . $this->html($this->text(self::DOCS[$typ][0])) . '</div>';
    }
}
