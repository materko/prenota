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
		$pages = array( '0' => __( '— None —', 'rezervacie' ) );
		foreach ( get_pages( array( 'post_status' => 'publish,private' ) ) as $p ) {
			$pages[ $p->ID ] = $p->post_title;
		}
		$tpl  = function ( string $key, string $label ) {
			return array(
				array(
					'key'   => "tpl_{$key}_subject",
					/* translators: %s: name of the email template, e.g. "Confirmed" */
					'label' => sprintf( __( '%s – Subject', 'rezervacie' ), $label ),
				),
				array(
					'key'   => "tpl_{$key}_body",
					/* translators: %s: name of the email template, e.g. "Confirmed" */
					'label' => sprintf( __( '%s – Body', 'rezervacie' ), $label ),
					'type'  => 'textarea',
					'rows'  => 7,
				),
			);
		};
		$tabs = array(
			'general'  => array(
				__( 'Business', 'rezervacie' ),
				array(
					array(
						'key'   => 'business_name',
						'label' => __( 'Business name', 'rezervacie' ),
					),
					array(
						'key'   => 'business_address',
						'label' => __( 'Address', 'rezervacie' ),
					),
					array(
						'key'   => 'business_phone',
						'label' => __( 'Phone', 'rezervacie' ),
					),
					array(
						'key'   => 'business_email',
						'label' => __( 'Business email', 'rezervacie' ),
						'type'  => 'email',
					),
					array(
						'key'     => 'booking_page',
						'label'   => __( 'Booking page', 'rezervacie' ),
						'type'    => 'select',
						'options' => $pages,
						'help'    => __( 'Page with the shortcode <code>[rezervacie]</code>. Email links point here.', 'rezervacie' ),
					),
					array(
						'key'   => 'currency',
						'label' => __( 'Currency', 'rezervacie' ),
						'class' => 'small-text',
					),
				),
			),
			'booking'  => array(
				__( 'Bookings', 'rezervacie' ),
				array(
					array(
						'key'    => 'hours_before',
						'label'  => __( 'Create booking at the latest', 'rezervacie' ),
						'type'   => 'number',
						'step'   => '0.5',
						'suffix' => __( 'hours before the appointment', 'rezervacie' ),
					),
					array(
						'key'    => 'days_ahead',
						'label'  => __( 'Bookings in advance', 'rezervacie' ),
						'type'   => 'number',
						'suffix' => __( 'days', 'rezervacie' ),
					),
					array(
						'key'     => 'interval',
						'label'   => __( 'Time interval', 'rezervacie' ),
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
						'help'    => __( 'The step at which times are offered to customers.', 'rezervacie' ),
					),
					array(
						'key'      => 'allow_worker_choice',
						'label'    => __( 'Staff member selection', 'rezervacie' ),
						'type'     => 'checkbox',
						'cb_label' => __( 'Customer can choose a staff member', 'rezervacie' ),
					),
					array(
						'key'   => 'require_phone',
						'label' => __( 'Phone required', 'rezervacie' ),
						'type'  => 'checkbox',
					),
					array(
						'key'      => 'waitlist',
						'label'    => __( 'Waitlist (substitutes)', 'rezervacie' ),
						'type'     => 'checkbox',
						'cb_label' => __( 'When a day is full, the customer can join the waitlist', 'rezervacie' ),
					),
					array(
						'key'      => 'auto_complete',
						'label'    => __( 'Automatically completed', 'rezervacie' ),
						'type'     => 'checkbox',
						'cb_label' => __( 'Mark confirmed bookings as completed one hour after the end time (mark no-shows manually)', 'rezervacie' ),
					),
					array(
						'key'      => 'waitlist_auto',
						'label'    => __( 'Notify waitlist', 'rezervacie' ),
						'type'     => 'checkbox',
						'cb_label' => __( 'Automatically email the waitlist when a booking is cancelled', 'rezervacie' ),
					),
				),
			),
			'hours'    => array(
				__( 'Business hours', 'rezervacie' ),
				array(
					array(
						'key'   => 'hours',
						'label' => __( 'Business hours', 'rezervacie' ),
						'type'  => 'hours',
						'help'  => __( 'Sets the available times for online bookings. A staff member can have their own hours. Enter breaks and holidays in Blocked times.', 'rezervacie' ),
					),
				),
			),
			'emails'   => array(
				__( 'Emails', 'rezervacie' ),
				array_merge(
					array(
						array(
							'key'   => 'email_from_name',
							'label' => __( 'Sender name', 'rezervacie' ),
						),
						array(
							'key'   => 'email_from',
							'label' => __( 'Sender email', 'rezervacie' ),
							'type'  => 'email',
						),
						array(
							'key'      => 'notify_admin',
							'label'    => __( 'Notifications to business', 'rezervacie' ),
							'type'     => 'checkbox',
							'cb_label' => __( 'Send an email about new / cancelled bookings', 'rezervacie' ),
						),
						array(
							'key'   => 'notify_emails',
							'label' => __( 'Copy to emails', 'rezervacie' ),
							'help'  => __( 'Comma-separated. Leave empty to use the business email.', 'rezervacie' ),
						),
						array(
							'key'   => 'reminder',
							'label' => __( 'Reminder to customer', 'rezervacie' ),
							'type'  => 'checkbox',
						),
						array(
							'key'     => 'reminder_mode',
							'label'   => __( 'When to remind', 'rezervacie' ),
							'type'    => 'select',
							'options' => array(
								'hours' => __( 'A set number of hours before the appointment', 'rezervacie' ),
								'days'  => __( 'A set number of days in advance, at a fixed time', 'rezervacie' ),
							),
						),
						array(
							'key'    => 'reminder_hours',
							'label'  => __( 'Hours before the appointment', 'rezervacie' ),
							'type'   => 'number',
							'suffix' => __( 'hours (for the "number of hours" option)', 'rezervacie' ),
						),
						array(
							'key'    => 'reminder_days',
							'label'  => __( 'Days in advance', 'rezervacie' ),
							'type'   => 'number',
							'suffix' => __( 'days (for the "number of days" option; 0 = on the day of the appointment)', 'rezervacie' ),
						),
						array(
							'key'   => 'reminder_time',
							'label' => __( 'At what time', 'rezervacie' ),
							'class' => 'small-text',
							'help'  => __( 'Send time for the "number of days" option, e.g. 08:00. Sent within 15 minutes of this time.', 'rezervacie' ),
						),
						array(
							'key'      => 'reminder2',
							'label'    => __( 'Repeat reminder', 'rezervacie' ),
							'type'     => 'checkbox',
							'cb_label' => __( 'Send another reminder shortly before the appointment', 'rezervacie' ),
						),
						array(
							'key'    => 'reminder2_hours',
							'label'  => __( 'Second reminder', 'rezervacie' ),
							'type'   => 'number',
							'suffix' => __( 'hours before the appointment', 'rezervacie' ),
						),
						array(
							'key'   => 'email_footer',
							'label' => __( 'Email footer', 'rezervacie' ),
							'type'  => 'textarea',
							'rows'  => 2,
						),
					),
					$tpl( 'pending', __( 'Pending (awaiting)', 'rezervacie' ) ),
					$tpl( 'confirmed', __( 'Confirmed', 'rezervacie' ) ),
					$tpl( 'changed', __( 'Changed', 'rezervacie' ) ),
					$tpl( 'cancelled', __( 'Cancelled', 'rezervacie' ) ),
					$tpl( 'reminder', __( 'Reminder', 'rezervacie' ) ),
					$tpl( 'waitlist', __( 'Waitlist – slot available', 'rezervacie' ) )
				),
			),
			'consents' => array(
				__( 'Consents', 'rezervacie' ),
				array(
					array(
						'key'      => 'consent_all',
						'label'    => __( 'Select all', 'rezervacie' ),
						'type'     => 'checkbox',
						'cb_label' => __( 'Show a "Select all" option above the consents', 'rezervacie' ),
					),
					array(
						'key'   => 'terms_text',
						'label' => __( 'Terms and conditions', 'rezervacie' ),
						'type'  => 'textarea',
						'rows'  => 16,
						'help'  => __( 'The customer must agree to this. It opens in a popup in the form. Separate paragraphs with a blank line, start a heading with "## ". Tokens: {prevadzka}, {adresa}, {email}, {telefon}, {storno_hodin}, {storno} (text from the Cancellation tab). Insert it on its own page with the shortcode [rezervacie_dokument typ="vop"].', 'rezervacie' ),
					),
					array(
						'key'   => 'terms_url',
						'label' => __( 'Terms and conditions – link', 'rezervacie' ),
						'type'  => 'url',
						'help'  => __( 'Optional. If filled in, the form links to this address (page or PDF) instead of the text above.', 'rezervacie' ),
					),
					array(
						'key'   => 'privacy_text',
						'label' => __( 'Privacy policy', 'rezervacie' ),
						'type'  => 'textarea',
						'rows'  => 16,
						'help'  => __( 'Same format and tokens as the terms and conditions. Shortcode: [rezervacie_dokument typ="ochrana"].', 'rezervacie' ),
					),
					array(
						'key'   => 'privacy_url',
						'label' => __( 'Privacy policy – link', 'rezervacie' ),
						'type'  => 'url',
						'help'  => __( 'Optional. If filled in, it is used instead of the text above.', 'rezervacie' ),
					),
					array(
						'key'      => 'marketing_enabled',
						'label'    => __( 'Marketing consent', 'rezervacie' ),
						'type'     => 'checkbox',
						'cb_label' => __( 'Ask for optional marketing consent in the form', 'rezervacie' ),
					),
					array(
						'key'   => 'marketing_label',
						'label' => __( 'Marketing consent – wording', 'rezervacie' ),
						'class' => 'large-text',
					),
					array(
						'key'   => 'marketing_detail',
						'label' => __( 'Marketing consent – details', 'rezervacie' ),
						'type'  => 'textarea',
						'rows'  => 6,
						'help'  => __( 'Expands when "Details" is clicked. The consent date is stored with the customer.', 'rezervacie' ),
					),
				),
			),
			'cancel'   => array(
				__( 'Cancellation', 'rezervacie' ),
				array(
					array(
						'key'      => 'cancel_allowed',
						'label'    => __( 'Online cancellation', 'rezervacie' ),
						'type'     => 'checkbox',
						'cb_label' => __( 'Customer can cancel the booking via the link in the email', 'rezervacie' ),
					),
					array(
						'key'    => 'cancel_hours_before',
						'label'  => __( 'Cancel at the latest', 'rezervacie' ),
						'type'   => 'number',
						'suffix' => __( 'hours before the appointment', 'rezervacie' ),
					),
					array(
						'key'   => 'cancel_policy',
						'label' => __( 'Cancellation policy (text shown in the form)', 'rezervacie' ),
						'type'  => 'textarea',
						'rows'  => 3,
					),
				),
			),
			'payments' => array(
				__( 'Payments', 'rezervacie' ),
				array(
					array(
						'key'      => 'qr_enabled',
						'label'    => __( 'QR payments', 'rezervacie' ),
						'type'     => 'checkbox',
						'cb_label' => __( 'Show the QR code (PAY by square) and transfer details in the confirmation and emails', 'rezervacie' ),
					),
					array(
						'key'   => 'iban',
						'label' => __( 'IBAN', 'rezervacie' ),
						'help'  => __( 'Money goes directly to your account. Check your bank for the payment and confirm it in the Payments list.', 'rezervacie' ),
					),
					array(
						'key'   => 'bic',
						'label' => __( 'BIC/SWIFT (optional)', 'rezervacie' ),
						'class' => 'small-text',
					),
					array(
						'key'   => 'beneficiary',
						'label' => __( 'Beneficiary (name on account)', 'rezervacie' ),
					),
					array(
						'key'    => 'qr_due_days',
						'label'  => __( 'Due date', 'rezervacie' ),
						'type'   => 'number',
						'suffix' => __( 'days from creation (0 = day of the appointment)', 'rezervacie' ),
					),
					array(
						'key'      => 'online_enabled',
						'label'    => __( 'Online card payments', 'rezervacie' ),
						'type'     => 'checkbox',
						'cb_label' => __( 'Stripe Checkout (card, Apple Pay, Google Pay)', 'rezervacie' ),
					),
					array(
						'key'   => 'stripe_secret',
						'label' => __( 'Stripe Secret key', 'rezervacie' ),
						'class' => 'regular-text',
						'help'  => __( 'sk_test_… for testing, sk_live_… for production. Stripe → Developers → API keys.', 'rezervacie' ),
					),
					array(
						'key'   => 'stripe_webhook_secret',
						'label' => __( 'Stripe Webhook secret', 'rezervacie' ),
						'class' => 'regular-text',
						/* translators: %s: webhook URL */
						'help'  => sprintf( __( 'whsec_… Webhook URL: <code>%s</code>, events <code>checkout.session.completed</code> and <code>checkout.session.async_payment_succeeded</code>. Without a webhook, the payment is verified when the customer returns from Stripe.', 'rezervacie' ), esc_html( rest_url( 'rzv/v1/stripe/webhook' ) ) ),
					),
					array(
						'key'     => 'payment_mode',
						'label'   => __( 'When to pay online', 'rezervacie' ),
						'type'    => 'select',
						'options' => array(
							'deposit'  => __( 'Only services set to "pay in advance" (deposit)', 'rezervacie' ),
							'full'     => __( 'Always the full amount at booking', 'rezervacie' ),
							'optional' => __( 'Optional – deposits are required, the rest can be paid online', 'rezervacie' ),
						),
					),
					array(
						'key'    => 'payment_timeout',
						'label'  => __( 'Time to pay', 'rezervacie' ),
						'type'   => 'number',
						'suffix' => __( 'minutes (the slot is then released; Stripe minimum 30)', 'rezervacie' ),
					),
					array(
						'key'   => 'tpl_payment_text',
						'label' => __( 'Payment text in email', 'rezervacie' ),
						'type'  => 'textarea',
						'rows'  => 5,
						'help'  => __( 'Variables: {iban} {suma} {vs} {qr_odkaz} {prijemca}. Inserted into email templates as {platba}.', 'rezervacie' ),
					),
				),
			),
			'vouchers' => array(
				__( 'Vouchers', 'rezervacie' ),
				array(
					array(
						'key'     => 'voucher_page',
						'label'   => __( 'Sales page', 'rezervacie' ),
						'type'    => 'select',
						'options' => $pages,
						'help'    => __( 'Page with the shortcode <code>[rezervacie_poukazky]</code>.', 'rezervacie' ),
					),
					array(
						'key'   => 'voucher_prefix',
						'label' => __( 'Code prefix', 'rezervacie' ),
						'class' => 'small-text',
						'help'  => __( 'E.g. DAR → DAR-7KQ2-M9XA', 'rezervacie' ),
					),
					array(
						'key'   => 'voucher_intro',
						'label' => __( 'Intro text on the sales page', 'rezervacie' ),
						'type'  => 'textarea',
						'rows'  => 2,
					),
					array(
						'key'   => 'voucher_terms',
						'label' => __( 'Terms on the voucher', 'rezervacie' ),
						'type'  => 'textarea',
						'rows'  => 3,
					),
					array(
						'key'    => 'voucher_pay_days',
						'label'  => __( 'Cancel unpaid orders after', 'rezervacie' ),
						'type'   => 'number',
						'suffix' => __( 'days', 'rezervacie' ),
					),
					array(
						'key'   => 'tpl_voucher_order_subject',
						'label' => __( 'Order – subject', 'rezervacie' ),
					),
					array(
						'key'   => 'tpl_voucher_order_body',
						'label' => __( 'Order – body', 'rezervacie' ),
						'type'  => 'textarea',
						'rows'  => 6,
						'help'  => __( 'Variables: {meno} {poukazka} {cena} {kod} {platba} {prevadzka}', 'rezervacie' ),
					),
					array(
						'key'   => 'tpl_voucher_subject',
						'label' => __( 'Voucher – subject', 'rezervacie' ),
					),
					array(
						'key'   => 'tpl_voucher_body',
						'label' => __( 'Voucher – body', 'rezervacie' ),
						'type'  => 'textarea',
						'rows'  => 6,
						'help'  => __( 'Variables: {meno} {poukazka} {kod} {platnost} {odkaz} {prevadzka}', 'rezervacie' ),
					),
				),
			),
			'ratings'  => array(
				__( 'Ratings', 'rezervacie' ),
				array(
					array(
						'key'      => 'ratings_enabled',
						'label'    => __( 'Collect ratings', 'rezervacie' ),
						'type'     => 'checkbox',
						'cb_label' => __( 'Send the customer an email requesting a rating after the visit', 'rezervacie' ),
					),
					array(
						'key'     => 'ratings_mode',
						'label'   => __( 'Where to rate', 'rezervacie' ),
						'type'    => 'select',
						'options' => array(
							'internal' => __( 'On our site (stars + comment)', 'rezervacie' ),
							'both'     => __( 'On our site, and invite to a public portal for a good rating', 'rezervacie' ),
							'external' => __( 'Directly on a public portal (e.g. Google)', 'rezervacie' ),
						),
					),
					array(
						'key'   => 'ratings_external_url',
						'label' => __( 'Link to public reviews', 'rezervacie' ),
						'type'  => 'url',
						'help'  => __( 'E.g. the "Write a review" link from the Google Business Profile.', 'rezervacie' ),
					),
					array(
						'key'   => 'ratings_external_name',
						'label' => __( 'Portal name', 'rezervacie' ),
						'class' => 'small-text',
					),
					array(
						'key'    => 'ratings_threshold',
						'label'  => __( 'Positive from', 'rezervacie' ),
						'type'   => 'number',
						'suffix' => __( 'stars', 'rezervacie' ),
					),
					array(
						'key'      => 'ratings_autopublish',
						'label'    => __( 'Publishing', 'rezervacie' ),
						'type'     => 'checkbox',
						'cb_label' => __( 'Automatically publish positive ratings (others wait for approval)', 'rezervacie' ),
					),
					array(
						'key'    => 'ratings_delay_hours',
						'label'  => __( 'Send after', 'rezervacie' ),
						'type'   => 'number',
						'step'   => '0.5',
						'suffix' => __( 'hours after the end of the visit', 'rezervacie' ),
					),
					array(
						'key'   => 'tpl_rating_subject',
						'label' => __( 'Email – subject', 'rezervacie' ),
					),
					array(
						'key'   => 'tpl_rating_body',
						'label' => __( 'Email – body', 'rezervacie' ),
						'type'  => 'textarea',
						'rows'  => 6,
						'help'  => __( 'Same variables as for bookings, plus {hodnotenie} (link to the rating).', 'rezervacie' ),
					),
				),
			),
			'loyalty'  => array(
				__( 'Loyalty program', 'rezervacie' ),
				array(
					array(
						'key'      => 'loyalty_enabled',
						'label'    => __( 'Loyalty program', 'rezervacie' ),
						'type'     => 'checkbox',
						'cb_label' => __( 'Enable – the customer automatically gets a discount based on their level (recognized by email)', 'rezervacie' ),
					),
					array(
						'key'     => 'loyalty_basis',
						'label'   => __( 'Level based on', 'rezervacie' ),
						'type'    => 'select',
						'options' => array(
							'visits' => __( 'Number of visits', 'rezervacie' ),
							'spend'  => __( 'Spending (€)', 'rezervacie' ),
						),
					),
					array(
						'key'   => 'loyalty_levels',
						'label' => __( 'Levels', 'rezervacie' ),
						'type'  => 'levels',
						'help'  => __( 'A visit = a completed booking. An empty name means the level is not used.', 'rezervacie' ),
					),
					array(
						'key'      => 'loyalty_combine',
						'label'    => __( 'With discount code', 'rezervacie' ),
						'type'     => 'checkbox',
						'cb_label' => __( 'Add the loyalty discount to the discount code (otherwise it is not used together with a code)', 'rezervacie' ),
					),
				),
			),
			'look'     => array(
				__( 'Form appearance', 'rezervacie' ),
				array(
					array(
						'key'     => 'look_preset',
						'label'   => __( 'Style', 'rezervacie' ),
						'type'    => 'select',
						'options' => array(
							'theme'  => __( 'Match the site theme (colors and fonts are taken from the site)', 'rezervacie' ),
							'light'  => __( 'Light (white background, accent color from the theme)', 'rezervacie' ),
							'dark'   => __( 'Dark', 'rezervacie' ),
							'custom' => __( 'Custom colors (below)', 'rezervacie' ),
						),
						'help'    => __( 'For a single page, the style can also be changed in the shortcode: <code>[rezervacie preset="dark" accent="#0a7a55" radius="6" buttons="square" class="my-class"]</code>. The theme can fine-tune the form with the variables <code>.rzv-widget { --rzv-accent: …; --rzv-radius: …; }</code> or the file <code>rezervacie/widget.css</code> in the theme folder.', 'rezervacie' ),
					),
					array(
						'key'      => 'look_custom_color',
						'label'    => __( 'Accent color', 'rezervacie' ),
						'type'     => 'checkbox',
						'cb_label' => __( 'Use the "Primary color" below instead of the theme color', 'rezervacie' ),
					),
					array(
						'key'   => 'color_primary',
						'label' => __( 'Primary color', 'rezervacie' ),
						'type'  => 'color',
						'help'  => __( 'Used with the "Custom colors" style, when the option above is checked, and as a fallback when the theme does not provide a color. Also used in emails and on vouchers.', 'rezervacie' ),
					),
					array(
						'key'   => 'look_color_bg',
						'label' => __( 'Background (custom colors)', 'rezervacie' ),
						'type'  => 'color',
					),
					array(
						'key'   => 'look_color_text',
						'label' => __( 'Text (custom colors)', 'rezervacie' ),
						'type'  => 'color',
					),
					array(
						'key'    => 'look_radius',
						'label'  => __( 'Corner radius', 'rezervacie' ),
						'type'   => 'number',
						'suffix' => __( 'px (0 = square)', 'rezervacie' ),
					),
					array(
						'key'     => 'look_buttons',
						'label'   => __( 'Button shape', 'rezervacie' ),
						'type'    => 'select',
						'options' => array(
							'pill'   => __( 'Fully rounded', 'rezervacie' ),
							'round'  => __( 'Slightly rounded', 'rezervacie' ),
							'square' => __( 'Square', 'rezervacie' ),
						),
					),
					array(
						'key'     => 'look_layout',
						'label'   => __( 'Category selection', 'rezervacie' ),
						'type'    => 'select',
						'options' => array(
							'cards' => __( 'Tiles with service count', 'rezervacie' ),
							'chips' => __( 'Simple tags in a row', 'rezervacie' ),
						),
					),
					array(
						'key'      => 'look_steps',
						'label'    => __( 'Step indicator', 'rezervacie' ),
						'type'     => 'checkbox',
						'cb_label' => __( 'Show progress (Service → Time → Your details)', 'rezervacie' ),
					),
					array(
						'key'    => 'look_width',
						'label'  => __( 'Maximum width', 'rezervacie' ),
						'type'   => 'number',
						'suffix' => 'px',
					),
					array(
						'key'   => 'look_css',
						'label' => __( 'Custom CSS', 'rezervacie' ),
						'type'  => 'textarea',
						'rows'  => 5,
						'help'  => __( 'Optional. E.g. <code>.rzv-widget { --rzv-heading-font: Georgia, serif; }</code>', 'rezervacie' ),
					),
					array(
						'key'   => 'show_prices',
						'label' => __( 'Show prices', 'rezervacie' ),
						'type'  => 'checkbox',
					),
					array(
						'key'   => 'show_duration',
						'label' => __( 'Show duration', 'rezervacie' ),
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
			wp_die( esc_html__( 'Insufficient permissions.', 'rezervacie' ) );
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
				set_transient( 'rzv_settings_err', __( 'The IBAN is not valid – please check it.', 'rezervacie' ), 60 );
				$all['qr_enabled'] = 0;
			}
			if ( $all['online_enabled'] && ! preg_match( '/^(sk|rk)_(test|live)_/', (string) $all['stripe_secret'] ) ) {
				set_transient( 'rzv_settings_err', __( 'The Stripe Secret key must start with sk_test_ or sk_live_.', 'rezervacie' ), 60 );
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
		echo '<div class="wrap rzv-admin"><h1>' . esc_html__( 'Booking settings', 'rezervacie' ) . '</h1>';
		if ( ! empty( $_GET['saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- iba zobrazenie hlášky po uložení.
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'rezervacie' ) . '</p></div>';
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
					printf( '<label><input type="checkbox" name="%s" value="1"%s> %s</label>', esc_attr( $name ), checked( (bool) $v, true, false ), esc_html( $f['cb_label'] ?? __( 'Yes', 'rezervacie' ) ) );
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
					echo '<table class="rzv-levels"><thead><tr><th>' . esc_html__( 'Name', 'rezervacie' ) . '</th><th>' . esc_html__( 'From (visits / €)', 'rezervacie' ) . '</th><th>' . esc_html__( 'Discount %', 'rezervacie' ) . '</th></tr></thead><tbody>';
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
			echo '<h2>' . esc_html__( 'Template variables', 'rezervacie' ) . '</h2><ul class="rzv-placeholders">';
			foreach ( Mailer::placeholders() as $k => $l ) {
				echo '<li><code>' . esc_html( $k ) . '</code> ' . esc_html( $l ) . '</li>';
			}
			echo '</ul>';
		}
		if ( 'general' === $tab ) {
			echo '<h2>' . esc_html__( 'Embedding on the site', 'rezervacie' ) . '</h2><p>' . sprintf(
				/* translators: 1: base shortcode, 2: category shortcode, 3: service shortcode, 4: staff member shortcode */
				esc_html__( 'Shortcode: %1$s, category only: %2$s, service only: %3$s, specific staff member: %4$s.', 'rezervacie' ),
				'<code>[rezervacie]</code>',
				'<code>[rezervacie category="ID"]</code>',
				'<code>[rezervacie service="ID"]</code>',
				'<code>[rezervacie worker="ID"]</code>'
			) . '</p>';
		}
		submit_button( __( 'Save', 'rezervacie' ) );
		echo '</form></div>';
	}
}
