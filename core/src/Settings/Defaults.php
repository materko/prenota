<?php

/**
 * - Predvolené nastavenia firmy (vo WordPresse Settings::defaults pluginu).
 * - Meno, e-mail a adresu zásad ochrany súkromia dodá vrstva (WordPress z webu, Grav z konfigurácie).
 * - Texty pre zákazníka (textKeys) sú v jazyku textov jadra; nezmenený text sa neukladá (strip).
 * - callbacks() dá funkcie predvolených hodnôt a vynechania textov pre FileConfig (Grav) a OptionsConfig (app).
 */

declare(strict_types=1);

namespace Prenota\Core\Settings;

use Prenota\Core\Domain\Consents;
use Prenota\Core\Kernel;
use Prenota\Core\Support\L10nTranslator;

use function Prenota\Core\__;

final class Defaults
{
    /**
     * Kľúče textov pre zákazníka mimo šablón tpl_*.
     */
    private const TEXTS = [
        'voucher_intro', 'voucher_terms', 'terms_text', 'privacy_text', 'marketing_label', 'marketing_detail',
    ];

    public function __construct(private Kernel $k)
    {
    }

    /**
     * Funkcie pre nastavenia vrstvy: predvolené hodnoty v aktuálnom jazyku a vynechanie predvolených textov
     * vo všetkých jazykoch pred uložením.
     *
     * @param \Closure():Kernel $kernel Jadro (zostaví sa až po nastaveniach).
     * @return array{0:\Closure():array<string,mixed>,1:\Closure(array<string,mixed>):array<string,mixed>}
     */
    public static function callbacks(\Closure $kernel, L10nTranslator $t, string $name, string $email): array
    {
        $defaults = static fn (): array => $kernel()->get(self::class)->all($name, $email, '');
        $strip    = static function (array $all) use ($kernel, $t, $defaults): array {
            $known = [];
            foreach ($t->locales() as $locale) {
                $known[] = $t->withLocale($locale, $defaults);
            }
            return $kernel()->get(self::class)->strip($all, $known);
        };
        return [$defaults, $strip];
    }

    /**
     * Predvolené hodnoty všetkých nastavení v aktuálnom jazyku textov.
     *
     * @param string $name       Meno webu (business_name, email_from_name, beneficiary).
     * @param string $email      E-mail správcu (business_email, email_from).
     * @param string $privacyUrl Adresa zásad ochrany súkromia.
     * @return array<string,mixed>
     */
    public function all(string $name, string $email, string $privacyUrl = ''): array
    {
        $day = [
            'open'      => true,
            'intervals' => [['09:00', '17:00']],
        ];
        $off = [
            'open'      => false,
            'intervals' => [['09:00', '17:00']],
        ];
        return [
            'business_name'             => $name,
            'business_email'            => $email,
            'business_phone'            => '',
            'business_address'          => '',
            'booking_page'              => 0,
            'currency'                  => '€',
            // Rezervačný systém.
            'hours_before'              => 1,     // Najneskôr X hodín vopred.
            'days_ahead'                => 30,    // Koľko dní do budúcnosti.
            'interval'                  => 15,    // Krok časov v minútach.
            'calendar_buffer_before'    => 0,     // Rezerva pred udalosťou z kalendára (min).
            'calendar_buffer_after'     => 0,     // Rezerva po udalosti z kalendára (min).
            'allow_worker_choice'       => 1,     // Zákazník si vyberá pracovníka.
            'waitlist'                  => 0,     // Čakacia listina (náhradníci).
            'waitlist_auto'             => 1,     // Pri uvoľnení automaticky upozorniť.
            'require_phone'             => 1,
            'terms_url'                 => '',
            'privacy_url'               => $privacyUrl,
            // Pracovný čas prevádzky: 1 = pondelok … 7 = nedeľa.
            'hours'                     => [
                1 => $day,
                2 => $day,
                3 => $day,
                4 => $day,
                5 => $day,
                6 => $off,
                7 => $off,
            ],
            // Storno.
            'cancel_allowed'            => 1,
            'cancel_hours_before'       => 24,
            'cancel_policy'             => '',
            // E-maily.
            'email_from_name'           => $name,
            'email_from'                => $email,
            'notify_admin'              => 1,
            'notify_emails'             => '',
            'reminder'                  => 1,
            'reminder_hours'            => 24,
            // Hours = X hodín pred termínom, days = X dní vopred v určenú hodinu.
            'reminder_mode'             => 'hours',
            'reminder_days'             => 1,
            'reminder_time'             => '08:00',
            'reminder2'                 => 0,     // Druhá pripomienka krátko pred termínom.
            'reminder2_hours'           => 2,
            'email_footer'              => '',
            /* translators: Keep the {tokens} unchanged. */
            'tpl_pending_subject'       => __('Booking received – awaiting confirmation', 'rezervacie'),
            /* translators: Keep the {tokens} unchanged. */
            'tpl_pending_body'          => __(
                "Hello {meno},\n\n"
                . "thank you for your booking. Your request is awaiting confirmation.\n\n{detail}\n"
                . "\nManage / cancel: {odkaz}\n\n{prevadzka}",
                'rezervacie'
            ),
            /* translators: Keep the {tokens} unchanged. */
            'tpl_confirmed_subject'     => __('Booking confirmed – {sluzba} {datum} {cas}', 'rezervacie'),
            /* translators: Keep the {tokens} unchanged. */
            'tpl_confirmed_body'        => __(
                "Hello {meno},\n\nyour booking is confirmed.\n\n{detail}\n\n"
                . "Manage / cancel: {odkaz}\n\n{prevadzka}",
                'rezervacie'
            ),
            /* translators: Keep the {tokens} unchanged. */
            'tpl_cancelled_subject'     => __('Booking cancelled – {sluzba} {datum} {cas}', 'rezervacie'),
            /* translators: Keep the {tokens} unchanged. */
            'tpl_cancelled_body'        => __(
                "Hello {meno},\n\nyour booking has been cancelled.\n\n{detail}\n\n{prevadzka}",
                'rezervacie'
            ),
            /* translators: Keep the {tokens} unchanged. */
            'tpl_changed_subject'       => __('Booking changed – {sluzba} {datum} {cas}', 'rezervacie'),
            /* translators: Keep the {tokens} unchanged. */
            'tpl_changed_body'          => __(
                "Hello {meno},\n\nyour booking has been changed.\n\n{detail}\n\n"
                . "Manage / cancel: {odkaz}\n\n{prevadzka}",
                'rezervacie'
            ),
            /* translators: Keep the {tokens} unchanged. */
            'tpl_reminder_subject'      => __('Reminder: {sluzba} {datum} at {cas}', 'rezervacie'),
            /* translators: Keep the {tokens} unchanged. */
            'tpl_reminder_body'         => __(
                "Hello {meno},\n\nthis is a reminder of your booking.\n\n{detail}\n\n"
                . "If you cannot make it, please cancel: {odkaz}\n\n{prevadzka}",
                'rezervacie'
            ),
            /* translators: Keep the {tokens} unchanged. */
            'tpl_waitlist_subject'      => __('A time slot opened up – {sluzba} {datum}', 'rezervacie'),
            /* translators: Keep the {tokens} unchanged. */
            'tpl_waitlist_body'         => __(
                "Hello {meno},\n\n"
                . "a time slot you were interested in has opened up ({sluzba}, {datum}).\n"
                . "Book it as soon as possible: {rezervacia}\n\n{prevadzka}",
                'rezervacie'
            ),
            // Platby.
            'qr_enabled'                => 0,
            'iban'                      => '',
            'bic'                       => '',
            'beneficiary'               => $name,
            'qr_due_days'               => 0,     // Splatnosť: 0 = deň termínu.
            'online_enabled'            => 0,     // Stripe Checkout.
            'stripe_secret'             => '',
            'stripe_webhook_secret'     => '',
            // Deposit = len zálohy pri službách, full = vždy celá suma, optional = dobrovoľne.
            'payment_mode'              => 'deposit',
            'payment_timeout'           => 30,    // Minút na zaplatenie, potom sa termín uvoľní.
            /* translators: Keep the {tokens} unchanged. */
            'tpl_payment_text'          => __(
                "Payment by bank transfer:\nIBAN: {iban}\nAmount: {suma}\nVariable symbol: {vs}\n"
                . "QR payment: {qr_odkaz}",
                'rezervacie'
            ),
            // Poukážky.
            'voucher_page'              => 0,
            'voucher_prefix'            => 'DAR',
            'voucher_intro'             => __(
                'Give the gift of an experience – we will e-mail the voucher as soon as it is '
                . 'paid.',
                'rezervacie'
            ),
            'voucher_terms'             => __(
                'The voucher can be redeemed during online booking by entering the code, or in '
                . 'person at the business.',
                'rezervacie'
            ),
            'voucher_pay_days'          => 7,     // Nezaplatené objednávky po X dňoch zrušiť.
            /* translators: Keep the {tokens} unchanged. */
            'tpl_voucher_order_subject' => __('Voucher order {kod}', 'rezervacie'),
            /* translators: Keep the {tokens} unchanged. */
            'tpl_voucher_order_body'    => __(
                "Hello {meno},\n\nthank you for ordering the voucher \"{poukazka}\" ({cena}).\n"
                . "We will e-mail it to you once the payment is received.\n\n{platba}\n\n"
                . "{prevadzka}",
                'rezervacie'
            ),
            /* translators: Keep the {tokens} unchanged. */
            'tpl_voucher_subject'       => __('Your gift voucher {kod}', 'rezervacie'),
            /* translators: Keep the {tokens} unchanged. */
            'tpl_voucher_body'          => __(
                "Hello {meno},\n\nhere is your voucher \"{poukazka}\".\nCode: {kod}\n"
                . "Valid until: {platnost}\n\nYou can print or forward the voucher: {odkaz}\n\n"
                . "{prevadzka}",
                'rezervacie'
            ),
            // Hodnotenia.
            'ratings_enabled'           => 0,
            'ratings_delay_hours'       => 2,     // Koľko hodín po skončení poslať žiadosť.
            // Internal = u nás, external = priamo na portál,
            // both = u nás + pri dobrom hodnotení pozvánka na portál.
            'ratings_mode'              => 'internal',
            'ratings_external_url'      => '',    // Napr. odkaz na Google recenzie.
            'ratings_external_name'     => 'Google',
            'ratings_threshold'         => 4,     // Od koľkých hviezdičiek je hodnotenie pozitívne.
            'ratings_autopublish'       => 1,     // Pozitívne hodnotenia zverejniť hneď.
            /* translators: Keep the {tokens} unchanged. */
            'tpl_rating_subject'        => __('How satisfied were you? – {sluzba}', 'rezervacie'),
            /* translators: Keep the {tokens} unchanged. */
            'tpl_rating_body'           => __(
                "Hello {meno},\n\n"
                . "thank you for your visit. We would appreciate it if you could let us know how satisfied you were"
                . " – it only takes a few seconds:\n"
                . "{hodnotenie}\n\n{prevadzka}",
                'rezervacie'
            ),
            // Vernostný program.
            'loyalty_enabled'           => 0,
            'loyalty_basis'             => 'visits', // Visits = počet návštev, spend = útrata v €.
            'loyalty_levels'            => [
                [
                    'name'     => 'Bronze',
                    'min'      => 3,
                    'discount' => 5,
                ],
                [
                    'name'     => 'Silver',
                    'min'      => 8,
                    'discount' => 10,
                ],
                [
                    'name'     => 'Gold',
                    'min'      => 15,
                    'discount' => 15,
                ],
            ],
            'loyalty_combine'           => 0,     // 1 = vernostná zľava sa sčíta so zľavovým kódom.
            // Automatické dokončenie.
            'auto_complete'             => 1,     // Potvrdené rezervácie po skončení označiť ako zrealizované.
            // Vzhľad formulára.
            'color_primary'             => '#c2185b',
            'show_prices'               => 1,
            'show_duration'             => 1,
            // Theme = farby a písma z témy, light, dark, custom = vlastné farby.
            'look_preset'               => 'theme',
            'look_custom_color'         => 0,        // 1 = použiť „Hlavnú farbu“ aj pri štýle podľa témy.
            'look_color_bg'             => '#ffffff',
            'look_color_text'           => '#222222',
            'look_radius'               => 14,       // Zaoblenie kariet v px.
            'look_buttons'              => 'pill',   // Pill = zaoblené tlačidlá, round = mierne, square = hranaté.
            'look_layout'               => 'cards',  // Cards = dlaždice kategórií, chips = štítky v riadku.
            'look_steps'                => 1,        // Ukazovateľ krokov nad formulárom.
            'look_width'                => 880,
            'look_css'                  => '',
        ] + $this->k->get(Consents::class)->defaults();
    }

    /**
     * Kľúče nastavení s textom pre zákazníka (šablóny e-mailov, dokumenty, texty poukážok).
     *
     * @return list<string>
     */
    public function textKeys(): array
    {
        $keys = self::TEXTS;
        foreach (array_keys($this->all('', '')) as $k) {
            if (str_starts_with($k, 'tpl_')) {
                $keys[] = $k;
            }
        }
        return $keys;
    }

    /**
     * Odstráni prázdne texty a texty, ktoré sa rovnajú predvolenému textu v niektorom jazyku.
     *
     * @param array<string,mixed>       $all   Nastavenia na uloženie.
     * @param list<array<string,mixed>> $known Predvolené nastavenia v každom jazyku.
     * @return array<string,mixed>
     */
    public function strip(array $all, array $known): array
    {
        foreach (array_intersect($this->textKeys(), array_keys($all)) as $k) {
            $v = str_replace("\r\n", "\n", trim((string) $all[$k]));
            if ('' === $v) {
                unset($all[$k]);
                continue;
            }
            foreach ($known as $d) {
                if (isset($d[$k]) && trim((string) $d[$k]) === $v) {
                    unset($all[$k]);
                    break;
                }
            }
        }
        return $all;
    }
}
