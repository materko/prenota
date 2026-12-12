<?php

/**
 * - Záložky a polia obrazovky Nastavenia s rovnakými kľúčmi, textami a typmi ako SettingsPage::tabs() pluginu.
 * - Filter rezervacie_settings_tabs dostane a vráti pôvodný tvar: kľúč => [názov, polia], možnosti hodnota => text.
 * - forApi() vráti zoznam {key, label, fields} a možnosti výberu ako zoznam dvojíc [hodnota, text].
 * - Zoznam stránok pre výber stránky dodá vrstva cez SettingsExtras::pages().
 * - Typy polí: text (predvolený), email, url, number, checkbox, textarea, select, color, hours, levels.
 */

declare(strict_types=1);

namespace Prenota\Core\Settings;

use Prenota\Core\Kernel;

use function Prenota\Core\__;

final class Tabs
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Záložky po filtri rezervacie_settings_tabs v pôvodnom tvare.
     *
     * @return array<string,array{0:string,1:list<array<string,mixed>>}>
     */
    public function all(): array
    {
        $tabs = $this->k->events()->filter('rezervacie_settings_tabs', $this->defaults());
        /** @var array<string,array{0:string,1:list<array<string,mixed>>}> */
        return is_array($tabs) ? $tabs : [];
    }

    /**
     * Záložky pre API: zoznam {key, label, fields}, možnosti výberu ako dvojice [hodnota, text].
     *
     * @return list<array{key:string,label:string,fields:list<array<string,mixed>>}>
     */
    public function forApi(): array
    {
        $out = [];
        foreach ($this->all() as $key => $tab) {
            $fields = [];
            foreach ($tab[1] as $f) {
                if (isset($f['options']) && is_array($f['options'])) {
                    $pairs = [];
                    foreach ($f['options'] as $value => $label) {
                        $pairs[] = [(string) $value, is_scalar($label) ? (string) $label : ''];
                    }
                    $f['options'] = $pairs;
                }
                $fields[] = $f;
            }
            $out[] = ['key' => (string) $key, 'label' => $tab[0], 'fields' => $fields];
        }
        return $out;
    }

    /**
     * Pole s definíciou záložky alebo null, ak záložka neexistuje.
     *
     * @return list<array<string,mixed>>|null
     */
    public function fields(string $tab): ?array
    {
        $tabs = $this->all();
        return isset($tabs[$tab]) ? $tabs[$tab][1] : null;
    }

    /**
     * Predmet a telo jednej e-mailovej šablóny.
     *
     * @return list<array<string,mixed>>
     */
    private function template(string $key, string $label): array
    {
        return [
            [
                'key'   => "tpl_{$key}_subject",
                /* translators: %s: name of the email template, e.g. "Confirmed" */
                'label' => sprintf(__('%s – Subject', 'rezervacie'), $label),
            ],
            [
                'key'   => "tpl_{$key}_body",
                /* translators: %s: name of the email template, e.g. "Confirmed" */
                'label' => sprintf(__('%s – Body', 'rezervacie'), $label),
                'type'  => 'textarea',
                'rows'  => 7,
            ],
        ];
    }

    /**
     * Záložky pred filtrom.
     *
     * @return array<string,array{0:string,1:list<array<string,mixed>>}>
     */
    private function defaults(): array
    {
        $pages   = $this->k->get(SettingsExtras::class)->pages();
        $webhook = htmlspecialchars($this->k->urls()->rest('stripe/webhook'), ENT_QUOTES, 'UTF-8', false);
        return [
            'general'  => [
                __('Business', 'rezervacie'),
                [
                    [
                        'key'   => 'business_name',
                        'label' => __('Business name', 'rezervacie'),
                    ],
                    [
                        'key'   => 'business_address',
                        'label' => __('Address', 'rezervacie'),
                    ],
                    [
                        'key'   => 'business_phone',
                        'label' => __('Phone', 'rezervacie'),
                    ],
                    [
                        'key'   => 'business_email',
                        'label' => __('Business email', 'rezervacie'),
                        'type'  => 'email',
                    ],
                    [
                        'key'     => 'booking_page',
                        'label'   => __('Booking page', 'rezervacie'),
                        'type'    => 'select',
                        'options' => $pages,
                        'help'    => __(
                            'Page with the shortcode <code>[rezervacie]</code>. Email links point here.',
                            'rezervacie'
                        ),
                    ],
                    [
                        'key'   => 'currency',
                        'label' => __('Currency', 'rezervacie'),
                        'class' => 'small-text',
                    ],
                ],
            ],
            'booking'  => [
                __('Bookings', 'rezervacie'),
                [
                    [
                        'key'    => 'hours_before',
                        'label'  => __('Create booking at the latest', 'rezervacie'),
                        'type'   => 'number',
                        'step'   => '0.5',
                        'suffix' => __('hours before the appointment', 'rezervacie'),
                    ],
                    [
                        'key'    => 'days_ahead',
                        'label'  => __('Bookings in advance', 'rezervacie'),
                        'type'   => 'number',
                        'suffix' => __('days', 'rezervacie'),
                    ],
                    [
                        'key'     => 'interval',
                        'label'   => __('Time interval', 'rezervacie'),
                        'type'    => 'select',
                        'options' => [
                            5  => '5 min',
                            10 => '10 min',
                            15 => '15 min',
                            20 => '20 min',
                            30 => '30 min',
                            45 => '45 min',
                            60 => '60 min',
                        ],
                        'help'    => __('The step at which times are offered to customers.', 'rezervacie'),
                    ],
                    [
                        'key'    => 'calendar_buffer_before',
                        'label'  => __('Buffer before a calendar event', 'rezervacie'),
                        'type'   => 'number',
                        'suffix' => 'min',
                        'help'   => __(
                            'Free time before a busy time from a synced calendar, e.g. travel. '
                            . 'A blocked time can set its own value.',
                            'rezervacie'
                        ),
                    ],
                    [
                        'key'    => 'calendar_buffer_after',
                        'label'  => __('Buffer after a calendar event', 'rezervacie'),
                        'type'   => 'number',
                        'suffix' => 'min',
                    ],
                    [
                        'key'      => 'allow_worker_choice',
                        'label'    => __('Staff member selection', 'rezervacie'),
                        'type'     => 'checkbox',
                        'cb_label' => __('Customer can choose a staff member', 'rezervacie'),
                    ],
                    [
                        'key'   => 'require_phone',
                        'label' => __('Phone required', 'rezervacie'),
                        'type'  => 'checkbox',
                    ],
                    [
                        'key'      => 'waitlist',
                        'label'    => __('Waitlist (substitutes)', 'rezervacie'),
                        'type'     => 'checkbox',
                        'cb_label' => __('When a day is full, the customer can join the waitlist', 'rezervacie'),
                    ],
                    [
                        'key'      => 'auto_complete',
                        'label'    => __('Automatically completed', 'rezervacie'),
                        'type'     => 'checkbox',
                        'cb_label' => __(
                            'Mark confirmed bookings as completed one hour after the end time (mark no-shows '
                            . 'manually)',
                            'rezervacie'
                        ),
                    ],
                    [
                        'key'      => 'waitlist_auto',
                        'label'    => __('Notify waitlist', 'rezervacie'),
                        'type'     => 'checkbox',
                        'cb_label' => __('Automatically email the waitlist when a booking is cancelled', 'rezervacie'),
                    ],
                ],
            ],
            'hours'    => [
                __('Business hours', 'rezervacie'),
                [
                    [
                        'key'   => 'hours',
                        'label' => __('Business hours', 'rezervacie'),
                        'type'  => 'hours',
                        'help'  => __(
                            'Sets the available times for online bookings. A staff member can have their own hours. '
                            . 'Enter breaks and holidays in Blocked times.',
                            'rezervacie'
                        ),
                    ],
                ],
            ],
            'emails'   => [
                __('Emails', 'rezervacie'),
                array_merge(
                    [
                        [
                            'key'   => 'email_from_name',
                            'label' => __('Sender name', 'rezervacie'),
                        ],
                        [
                            'key'   => 'email_from',
                            'label' => __('Sender email', 'rezervacie'),
                            'type'  => 'email',
                        ],
                        [
                            'key'      => 'notify_admin',
                            'label'    => __('Notifications to business', 'rezervacie'),
                            'type'     => 'checkbox',
                            'cb_label' => __('Send an email about new / cancelled bookings', 'rezervacie'),
                        ],
                        [
                            'key'   => 'notify_emails',
                            'label' => __('Copy to emails', 'rezervacie'),
                            'help'  => __('Comma-separated. Leave empty to use the business email.', 'rezervacie'),
                        ],
                        [
                            'key'   => 'reminder',
                            'label' => __('Reminder to customer', 'rezervacie'),
                            'type'  => 'checkbox',
                        ],
                        [
                            'key'     => 'reminder_mode',
                            'label'   => __('When to remind', 'rezervacie'),
                            'type'    => 'select',
                            'options' => [
                                'hours' => __('A set number of hours before the appointment', 'rezervacie'),
                                'days'  => __('A set number of days in advance, at a fixed time', 'rezervacie'),
                            ],
                        ],
                        [
                            'key'    => 'reminder_hours',
                            'label'  => __('Hours before the appointment', 'rezervacie'),
                            'type'   => 'number',
                            'suffix' => __('hours (for the "number of hours" option)', 'rezervacie'),
                        ],
                        [
                            'key'    => 'reminder_days',
                            'label'  => __('Days in advance', 'rezervacie'),
                            'type'   => 'number',
                            'suffix' => __(
                                'days (for the "number of days" option; 0 = on the day of the appointment)',
                                'rezervacie'
                            ),
                        ],
                        [
                            'key'   => 'reminder_time',
                            'label' => __('At what time', 'rezervacie'),
                            'class' => 'small-text',
                            'help'  => __(
                                'Send time for the "number of days" option, e.g. 08:00. Sent within 15 minutes of '
                                . 'this time.',
                                'rezervacie'
                            ),
                        ],
                        [
                            'key'      => 'reminder2',
                            'label'    => __('Repeat reminder', 'rezervacie'),
                            'type'     => 'checkbox',
                            'cb_label' => __('Send another reminder shortly before the appointment', 'rezervacie'),
                        ],
                        [
                            'key'    => 'reminder2_hours',
                            'label'  => __('Second reminder', 'rezervacie'),
                            'type'   => 'number',
                            'suffix' => __('hours before the appointment', 'rezervacie'),
                        ],
                        [
                            'key'   => 'email_footer',
                            'label' => __('Email footer', 'rezervacie'),
                            'type'  => 'textarea',
                            'rows'  => 2,
                        ],
                    ],
                    $this->template('pending', __('Pending (awaiting)', 'rezervacie')),
                    $this->template('confirmed', __('Confirmed', 'rezervacie')),
                    $this->template('changed', __('Changed', 'rezervacie')),
                    $this->template('cancelled', __('Cancelled', 'rezervacie')),
                    $this->template('reminder', __('Reminder', 'rezervacie')),
                    $this->template('waitlist', __('Waitlist – slot available', 'rezervacie'))
                ),
            ],
            'consents' => [
                __('Consents', 'rezervacie'),
                [
                    [
                        'key'      => 'consent_all',
                        'label'    => __('Select all', 'rezervacie'),
                        'type'     => 'checkbox',
                        'cb_label' => __('Show a "Select all" option above the consents', 'rezervacie'),
                    ],
                    [
                        'key'   => 'terms_text',
                        'label' => __('Terms and conditions', 'rezervacie'),
                        'type'  => 'textarea',
                        'rows'  => 16,
                        'help'  => __(
                            'The customer must agree to this. It opens in a popup in the form. Separate paragraphs '
                            . 'with a blank line, start a heading with "## ". Tokens: {prevadzka}, {adresa}, {email}, '
                            . '{telefon}, {storno_hodin}, {storno} (text from the Cancellation tab). Insert it on its '
                            . 'own page with the shortcode [rezervacie_dokument typ="vop"].',
                            'rezervacie'
                        ),
                    ],
                    [
                        'key'   => 'terms_url',
                        'label' => __('Terms and conditions – link', 'rezervacie'),
                        'type'  => 'url',
                        'help'  => __(
                            'Optional. If filled in, the form links to this address (page or PDF) instead of the '
                            . 'text above.',
                            'rezervacie'
                        ),
                    ],
                    [
                        'key'   => 'privacy_text',
                        'label' => __('Privacy policy', 'rezervacie'),
                        'type'  => 'textarea',
                        'rows'  => 16,
                        'help'  => __(
                            'Same format and tokens as the terms and conditions. Shortcode: [rezervacie_dokument '
                            . 'typ="ochrana"].',
                            'rezervacie'
                        ),
                    ],
                    [
                        'key'   => 'privacy_url',
                        'label' => __('Privacy policy – link', 'rezervacie'),
                        'type'  => 'url',
                        'help'  => __('Optional. If filled in, it is used instead of the text above.', 'rezervacie'),
                    ],
                    [
                        'key'      => 'marketing_enabled',
                        'label'    => __('Marketing consent', 'rezervacie'),
                        'type'     => 'checkbox',
                        'cb_label' => __('Ask for optional marketing consent in the form', 'rezervacie'),
                    ],
                    [
                        'key'   => 'marketing_label',
                        'label' => __('Marketing consent – wording', 'rezervacie'),
                        'class' => 'large-text',
                    ],
                    [
                        'key'   => 'marketing_detail',
                        'label' => __('Marketing consent – details', 'rezervacie'),
                        'type'  => 'textarea',
                        'rows'  => 6,
                        'help'  => __(
                            'Expands when "Details" is clicked. The consent date is stored with the customer.',
                            'rezervacie'
                        ),
                    ],
                ],
            ],
            'cancel'   => [
                __('Cancellation', 'rezervacie'),
                [
                    [
                        'key'      => 'cancel_allowed',
                        'label'    => __('Online cancellation', 'rezervacie'),
                        'type'     => 'checkbox',
                        'cb_label' => __('Customer can cancel the booking via the link in the email', 'rezervacie'),
                    ],
                    [
                        'key'    => 'cancel_hours_before',
                        'label'  => __('Cancel at the latest', 'rezervacie'),
                        'type'   => 'number',
                        'suffix' => __('hours before the appointment', 'rezervacie'),
                    ],
                    [
                        'key'   => 'cancel_policy',
                        'label' => __('Cancellation policy (text shown in the form)', 'rezervacie'),
                        'type'  => 'textarea',
                        'rows'  => 3,
                    ],
                ],
            ],
            'payments' => [
                __('Payments', 'rezervacie'),
                [
                    [
                        'key'      => 'qr_enabled',
                        'label'    => __('QR payments', 'rezervacie'),
                        'type'     => 'checkbox',
                        'cb_label' => __(
                            'Show the QR code (PAY by square) and transfer details in the confirmation and emails',
                            'rezervacie'
                        ),
                    ],
                    [
                        'key'   => 'iban',
                        'label' => __('IBAN', 'rezervacie'),
                        'help'  => __(
                            'Money goes directly to your account. Check your bank for the payment and confirm it in '
                            . 'the Payments list.',
                            'rezervacie'
                        ),
                    ],
                    [
                        'key'   => 'bic',
                        'label' => __('BIC/SWIFT (optional)', 'rezervacie'),
                        'class' => 'small-text',
                    ],
                    [
                        'key'   => 'beneficiary',
                        'label' => __('Beneficiary (name on account)', 'rezervacie'),
                    ],
                    [
                        'key'    => 'qr_due_days',
                        'label'  => __('Due date', 'rezervacie'),
                        'type'   => 'number',
                        'suffix' => __('days from creation (0 = day of the appointment)', 'rezervacie'),
                    ],
                    [
                        'key'      => 'online_enabled',
                        'label'    => __('Online card payments', 'rezervacie'),
                        'type'     => 'checkbox',
                        'cb_label' => __('Stripe Checkout (card, Apple Pay, Google Pay)', 'rezervacie'),
                    ],
                    [
                        'key'   => 'stripe_secret',
                        'label' => __('Stripe Secret key', 'rezervacie'),
                        'class' => 'regular-text',
                        'help'  => __(
                            'sk_test_… for testing, sk_live_… for production. Stripe → Developers → API keys.',
                            'rezervacie'
                        ),
                    ],
                    [
                        'key'   => 'stripe_webhook_secret',
                        'label' => __('Stripe Webhook secret', 'rezervacie'),
                        'class' => 'regular-text',
                        'help'  => sprintf(
                            /* translators: %s: webhook URL */
                            __(
                                'whsec_… Webhook URL: <code>%s</code>, events <code>checkout.session.completed</code>'
                                . ' and <code>checkout.session.async_payment_succeeded</code>. Without a webhook, the'
                                . ' payment is verified when the customer returns from Stripe.',
                                'rezervacie'
                            ),
                            $webhook
                        ),
                    ],
                    [
                        'key'     => 'payment_mode',
                        'label'   => __('When to pay online', 'rezervacie'),
                        'type'    => 'select',
                        'options' => [
                            'deposit'  => __('Only services set to "pay in advance" (deposit)', 'rezervacie'),
                            'full'     => __('Always the full amount at booking', 'rezervacie'),
                            'optional' => __(
                                'Optional – deposits are required, the rest can be paid online',
                                'rezervacie'
                            ),
                        ],
                    ],
                    [
                        'key'    => 'payment_timeout',
                        'label'  => __('Time to pay', 'rezervacie'),
                        'type'   => 'number',
                        'suffix' => __('minutes (the slot is then released; Stripe minimum 30)', 'rezervacie'),
                    ],
                    [
                        'key'   => 'tpl_payment_text',
                        'label' => __('Payment text in email', 'rezervacie'),
                        'type'  => 'textarea',
                        'rows'  => 5,
                        'help'  => __(
                            'Variables: {iban} {suma} {vs} {qr_odkaz} {prijemca}. Inserted into email templates as '
                            . '{platba}.',
                            'rezervacie'
                        ),
                    ],
                ],
            ],
            'vouchers' => [
                __('Vouchers', 'rezervacie'),
                [
                    [
                        'key'     => 'voucher_page',
                        'label'   => __('Sales page', 'rezervacie'),
                        'type'    => 'select',
                        'options' => $pages,
                        'help'    => __('Page with the shortcode <code>[rezervacie_poukazky]</code>.', 'rezervacie'),
                    ],
                    [
                        'key'   => 'voucher_prefix',
                        'label' => __('Code prefix', 'rezervacie'),
                        'class' => 'small-text',
                        'help'  => __('E.g. DAR → DAR-7KQ2-M9XA', 'rezervacie'),
                    ],
                    [
                        'key'   => 'voucher_intro',
                        'label' => __('Intro text on the sales page', 'rezervacie'),
                        'type'  => 'textarea',
                        'rows'  => 2,
                    ],
                    [
                        'key'   => 'voucher_terms',
                        'label' => __('Terms on the voucher', 'rezervacie'),
                        'type'  => 'textarea',
                        'rows'  => 3,
                    ],
                    [
                        'key'    => 'voucher_pay_days',
                        'label'  => __('Cancel unpaid orders after', 'rezervacie'),
                        'type'   => 'number',
                        'suffix' => __('days', 'rezervacie'),
                    ],
                    [
                        'key'   => 'tpl_voucher_order_subject',
                        'label' => __('Order – subject', 'rezervacie'),
                    ],
                    [
                        'key'   => 'tpl_voucher_order_body',
                        'label' => __('Order – body', 'rezervacie'),
                        'type'  => 'textarea',
                        'rows'  => 6,
                        'help'  => __('Variables: {meno} {poukazka} {cena} {kod} {platba} {prevadzka}', 'rezervacie'),
                    ],
                    [
                        'key'   => 'tpl_voucher_subject',
                        'label' => __('Voucher – subject', 'rezervacie'),
                    ],
                    [
                        'key'   => 'tpl_voucher_body',
                        'label' => __('Voucher – body', 'rezervacie'),
                        'type'  => 'textarea',
                        'rows'  => 6,
                        'help'  => __(
                            'Variables: {meno} {poukazka} {kod} {platnost} {odkaz} {prevadzka}',
                            'rezervacie'
                        ),
                    ],
                ],
            ],
            'ratings'  => [
                __('Ratings', 'rezervacie'),
                [
                    [
                        'key'      => 'ratings_enabled',
                        'label'    => __('Collect ratings', 'rezervacie'),
                        'type'     => 'checkbox',
                        'cb_label' => __(
                            'Send the customer an email requesting a rating after the visit',
                            'rezervacie'
                        ),
                    ],
                    [
                        'key'     => 'ratings_mode',
                        'label'   => __('Where to rate', 'rezervacie'),
                        'type'    => 'select',
                        'options' => [
                            'internal' => __('On our site (stars + comment)', 'rezervacie'),
                            'both'     => __(
                                'On our site, and invite to a public portal for a good rating',
                                'rezervacie'
                            ),
                            'external' => __('Directly on a public portal (e.g. Google)', 'rezervacie'),
                        ],
                    ],
                    [
                        'key'   => 'ratings_external_url',
                        'label' => __('Link to public reviews', 'rezervacie'),
                        'type'  => 'url',
                        'help'  => __('E.g. the "Write a review" link from the Google Business Profile.', 'rezervacie'),
                    ],
                    [
                        'key'   => 'ratings_external_name',
                        'label' => __('Portal name', 'rezervacie'),
                        'class' => 'small-text',
                    ],
                    [
                        'key'    => 'ratings_threshold',
                        'label'  => __('Positive from', 'rezervacie'),
                        'type'   => 'number',
                        'suffix' => __('stars', 'rezervacie'),
                    ],
                    [
                        'key'      => 'ratings_autopublish',
                        'label'    => __('Publishing', 'rezervacie'),
                        'type'     => 'checkbox',
                        'cb_label' => __(
                            'Automatically publish positive ratings (others wait for approval)',
                            'rezervacie'
                        ),
                    ],
                    [
                        'key'    => 'ratings_delay_hours',
                        'label'  => __('Send after', 'rezervacie'),
                        'type'   => 'number',
                        'step'   => '0.5',
                        'suffix' => __('hours after the end of the visit', 'rezervacie'),
                    ],
                    [
                        'key'   => 'tpl_rating_subject',
                        'label' => __('Email – subject', 'rezervacie'),
                    ],
                    [
                        'key'   => 'tpl_rating_body',
                        'label' => __('Email – body', 'rezervacie'),
                        'type'  => 'textarea',
                        'rows'  => 6,
                        'help'  => __(
                            'Same variables as for bookings, plus {hodnotenie} (link to the rating).',
                            'rezervacie'
                        ),
                    ],
                ],
            ],
            'loyalty'  => [
                __('Loyalty program', 'rezervacie'),
                [
                    [
                        'key'      => 'loyalty_enabled',
                        'label'    => __('Loyalty program', 'rezervacie'),
                        'type'     => 'checkbox',
                        'cb_label' => __(
                            'Enable – the customer automatically gets a discount based on their level (recognized '
                            . 'by email)',
                            'rezervacie'
                        ),
                    ],
                    [
                        'key'     => 'loyalty_basis',
                        'label'   => __('Level based on', 'rezervacie'),
                        'type'    => 'select',
                        'options' => [
                            'visits' => __('Number of visits', 'rezervacie'),
                            'spend'  => __('Spending (€)', 'rezervacie'),
                        ],
                    ],
                    [
                        'key'   => 'loyalty_levels',
                        'label' => __('Levels', 'rezervacie'),
                        'type'  => 'levels',
                        'help'  => __(
                            'A visit = a completed booking. An empty name means the level is not used.',
                            'rezervacie'
                        ),
                    ],
                    [
                        'key'      => 'loyalty_combine',
                        'label'    => __('With discount code', 'rezervacie'),
                        'type'     => 'checkbox',
                        'cb_label' => __(
                            'Add the loyalty discount to the discount code (otherwise it is not used together with '
                            . 'a code)',
                            'rezervacie'
                        ),
                    ],
                ],
            ],
            'look'     => [
                __('Form appearance', 'rezervacie'),
                [
                    [
                        'key'     => 'look_preset',
                        'label'   => __('Style', 'rezervacie'),
                        'type'    => 'select',
                        'options' => [
                            'theme'  => __(
                                'Match the site theme (colors and fonts are taken from the site)',
                                'rezervacie'
                            ),
                            'light'  => __('Light (white background, accent color from the theme)', 'rezervacie'),
                            'dark'   => __('Dark', 'rezervacie'),
                            'custom' => __('Custom colors (below)', 'rezervacie'),
                        ],
                        'help'    => __(
                            'For a single page, the style can also be changed in the shortcode: <code>[rezervacie '
                            . 'preset="dark" accent="#0a7a55" radius="6" buttons="square" class="my-class"]</code>. '
                            . 'The theme can fine-tune the form with the variables <code>.rzv-widget { --rzv-accent: '
                            . '…; --rzv-radius: …; }</code> or the file <code>rezervacie/widget.css</code> in the '
                            . 'theme folder.',
                            'rezervacie'
                        ),
                    ],
                    [
                        'key'      => 'look_custom_color',
                        'label'    => __('Accent color', 'rezervacie'),
                        'type'     => 'checkbox',
                        'cb_label' => __('Use the "Primary color" below instead of the theme color', 'rezervacie'),
                    ],
                    [
                        'key'   => 'color_primary',
                        'label' => __('Primary color', 'rezervacie'),
                        'type'  => 'color',
                        'help'  => __(
                            'Used with the "Custom colors" style, when the option above is checked, and as a '
                            . 'fallback when the theme does not provide a color. Also used in emails and on vouchers.',
                            'rezervacie'
                        ),
                    ],
                    [
                        'key'   => 'look_color_bg',
                        'label' => __('Background (custom colors)', 'rezervacie'),
                        'type'  => 'color',
                    ],
                    [
                        'key'   => 'look_color_text',
                        'label' => __('Text (custom colors)', 'rezervacie'),
                        'type'  => 'color',
                    ],
                    [
                        'key'    => 'look_radius',
                        'label'  => __('Corner radius', 'rezervacie'),
                        'type'   => 'number',
                        'suffix' => __('px (0 = square)', 'rezervacie'),
                    ],
                    [
                        'key'     => 'look_buttons',
                        'label'   => __('Button shape', 'rezervacie'),
                        'type'    => 'select',
                        'options' => [
                            'pill'   => __('Fully rounded', 'rezervacie'),
                            'round'  => __('Slightly rounded', 'rezervacie'),
                            'square' => __('Square', 'rezervacie'),
                        ],
                    ],
                    [
                        'key'     => 'look_layout',
                        'label'   => __('Category selection', 'rezervacie'),
                        'type'    => 'select',
                        'options' => [
                            'cards' => __('Tiles with service count', 'rezervacie'),
                            'chips' => __('Simple tags in a row', 'rezervacie'),
                        ],
                    ],
                    [
                        'key'      => 'look_steps',
                        'label'    => __('Step indicator', 'rezervacie'),
                        'type'     => 'checkbox',
                        'cb_label' => __('Show progress (Service → Time → Your details)', 'rezervacie'),
                    ],
                    [
                        'key'    => 'look_width',
                        'label'  => __('Maximum width', 'rezervacie'),
                        'type'   => 'number',
                        'suffix' => 'px',
                    ],
                    [
                        'key'   => 'look_css',
                        'label' => __('Custom CSS', 'rezervacie'),
                        'type'  => 'textarea',
                        'rows'  => 5,
                        'help'  => __(
                            'Optional. E.g. <code>.rzv-widget { --rzv-heading-font: Georgia, serif; }</code>',
                            'rezervacie'
                        ),
                    ],
                    [
                        'key'   => 'show_prices',
                        'label' => __('Show prices', 'rezervacie'),
                        'type'  => 'checkbox',
                    ],
                    [
                        'key'   => 'show_duration',
                        'label' => __('Show duration', 'rezervacie'),
                        'type'  => 'checkbox',
                    ],
                ],
            ],
        ];
    }
}
