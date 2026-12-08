<?php

/**
 * - Verejný formulár rezervácie (widget.js): triedy a CSS premenné vzhľadu, konfigurácia data-config a texty.
 * - WordPress volá look(), config() a i18n() zo shortcodu [rezervacie] a z vloženia na iný web.
 * - Grav a app zostavia aj HTML kontajnera cez markup().
 * - Filtre rezervacie_widget_style a rezervacie_widget_modules idú cez port Events.
 */

declare(strict_types=1);

namespace Prenota\Core\Page;

use Prenota\Core\Kernel;
use Prenota\Core\Settings\Sanitizer;
use Prenota\Core\Text\Html;
use Prenota\Core\Text\Sanitize;

use function Prenota\Core\__;
use function Prenota\Core\_nx;
use function Prenota\Core\_x;

final class Widget
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Triedy a hodnota atribútu style podľa nastavení a atribútov shortcodu.
     *
     * Štýl „theme“ nič nevnucuje – farby a písma si formulár berie z témy (widget.css).
     *
     * @param array<string,mixed> $atts Atribúty preset, accent, radius, buttons, class.
     * @return array{0:string,1:string} Triedy a hodnota atribútu style.
     */
    public function look(array $atts = []): array
    {
        $s      = $this->k->config()->all();
        $clean  = $this->k->get(Sanitizer::class);
        $preset = in_array($atts['preset'] ?? '', ['theme', 'light', 'dark', 'custom'], true)
            ? (string) $atts['preset'] : (string) $s['look_preset'];
        $btn    = in_array($atts['buttons'] ?? '', ['pill', 'round', 'square'], true)
            ? (string) $atts['buttons'] : (string) $s['look_buttons'];
        $vars   = ['--rzv-fallback' => (string) $s['color_primary']];
        $accent = $clean->hexColor((string) ($atts['accent'] ?? ''));
        if (!$accent && ('custom' === $preset || !empty($s['look_custom_color']))) {
            $accent = $clean->hexColor((string) $s['color_primary']);
        }
        if ($accent) {
            $vars['--rzv-user-accent'] = $accent;
        }
        if ('custom' === $preset) {
            $vars['--rzv-user-bg']   = $clean->hexColor((string) $s['look_color_bg']) ?: '#ffffff';
            $vars['--rzv-user-text'] = $clean->hexColor((string) $s['look_color_text']) ?: '#222222';
        }
        $radius               = isset($atts['radius']) && '' !== $atts['radius']
            ? (int) $atts['radius'] : (int) $s['look_radius'];
        $vars['--rzv-radius'] = max(0, min(40, $radius)) . 'px';
        $vars['--rzv-width']  = max(320, min(1600, (int) $s['look_width'])) . 'px';
        $vars                 = (array) $this->k->events()->filter('rezervacie_widget_style', $vars, $atts);
        $style                = '';
        foreach ($vars as $k => $v) {
            if (preg_match('/^--[a-z0-9-]+$/', (string) $k) && !preg_match('/[;{}<>]/', (string) $v)) {
                $style .= $k . ':' . $v . ';';
            }
        }
        $class = 'rzv-widget rzv-preset--' . $preset . ' rzv-buttons--' . $btn;
        foreach (preg_split('/\s+/', (string) ($atts['class'] ?? '')) ?: [] as $c) {
            $class .= '' !== $c ? ' ' . self::htmlClass($c) : '';
        }
        return [$class, $style];
    }

    /**
     * Konfigurácia widgetu (atribút data-config) pre shortcode, vloženie na iný web aj iframe.
     *
     * @param array<string,mixed> $atts  Atribúty category, service, worker (ID).
     * @param string              $mode  'booking' alebo 'vouchers'.
     * @param array<string,mixed> $query Parametre adresy bez lomítok (rzv_manage, rzv_paid, rzv_pay).
     * @param string              $api   Základ REST, napr. https://web/wp-json/rzv/v1.
     * @param string              $nonce Nonce pre prihláseného používateľa, inak ''.
     * @return array<string,mixed>
     */
    public function config(array $atts, string $mode, array $query, string $api, string $nonce = ''): array
    {
        if ('vouchers' === $mode) {
            return [
                'api'   => $api,
                'nonce' => $nonce,
                'mode'  => 'vouchers',
                'i18n'  => $this->i18n(),
            ];
        }
        $ids   = array_merge(
            ['category' => '', 'service' => '', 'worker' => ''],
            array_intersect_key($atts, array_flip(['category', 'service', 'worker']))
        );
        $clean = $this->k->get(Sanitizer::class);
        if (isset($query['rzv_paid'])) {
            $paid = Sanitize::key(is_scalar($query['rzv_paid']) ? (string) $query['rzv_paid'] : '');
        } else {
            $paid = isset($query['rzv_pay']) ? 'cancel' : '';
        }
        return [
            'api'     => $api,
            'nonce'   => $nonce,
            'color'   => $this->k->config()->get('color_primary'),
            'preset'  => array_map('intval', $ids),
            'manage'  => is_scalar($query['rzv_manage'] ?? null) ? $clean->text((string) $query['rzv_manage']) : '',
            'paid'    => $paid,
            'locale'  => $this->k->translator()->locale(),
            'i18n'    => $this->i18n(),
            'modules' => $this->k->events()->filter('rezervacie_widget_modules', []),
        ];
    }

    /**
     * HTML kontajnera formulára s konfiguráciou (Grav, app). WordPress ho skladá sám.
     *
     * @param array<string,mixed> $cfg   Konfigurácia z config().
     * @param array{0:string,1:string} $look Triedy a style z look().
     * @param string              $id    Atribút id ('' = bez id).
     */
    public function markup(array $cfg, array $look, string $id = ''): string
    {
        [$class, $style] = $look;
        $json            = (string) json_encode($cfg);
        if ('vouchers' === ($cfg['mode'] ?? '')) {
            return sprintf(
                '<div class="%3$s rzv-shop" style="%1$s" data-config="%2$s"><div class="rzv-loading">%4$s</div></div>',
                Html::attr($style),
                Html::attr($json),
                Html::attr($class),
                Html::esc(__('Loading…', 'rezervacie'))
            );
        }
        return sprintf(
            '<div%1$s class="%4$s" style="%2$s" data-config="%3$s"><noscript>%5$s</noscript>'
            . '<div class="rzv-loading">%6$s</div></div>',
            '' !== $id ? ' id="' . Html::attr($id) . '"' : '',
            Html::attr($style),
            Html::attr($json),
            Html::attr($class),
            Html::esc(__('Booking requires JavaScript.', 'rezervacie')),
            Html::esc(__('Loading…', 'rezervacie'))
        );
    }

    /**
     * Texty pre JavaScript widget.
     *
     * @return array<string,string|list<string>> Kľúč textu => text (mesiace a dni ako pole).
     */
    public function i18n(): array
    {
        return [
            'category'         => __('Select a category', 'rezervacie'),
            'categoryDone'     => __('Category', 'rezervacie'),
            'noServices'       => __('Online booking is coming soon. Please call us to book.', 'rezervacie'),
            'serviceDone'      => __('Service', 'rezervacie'),
            'change'           => __('Change', 'rezervacie'),
            'other'            => __('Other', 'rezervacie'),
            'services1'        => _nx('service', 'services', 1, 'service count', 'rezervacie'),
            'services2'        => _nx('service', 'services', 2, 'service count', 'rezervacie'),
            'services5'        => _nx('service', 'services', 5, 'service count', 'rezervacie'),
            'stage1'           => __('Service', 'rezervacie'),
            'stage2'           => __('Appointment', 'rezervacie'),
            'stage3'           => __('Your details', 'rezervacie'),
            'from'             => __('from', 'rezervacie'),
            'duration'         => __('Duration', 'rezervacie'),
            'workerLabel'      => __('Staff member', 'rezervacie'),
            'service'          => __('Select a service', 'rezervacie'),
            'addons'           => __('Add-ons', 'rezervacie'),
            'worker'           => __('Select a staff member', 'rezervacie'),
            'anyWorker'        => __('Anyone available', 'rezervacie'),
            'date'             => __('Select a date', 'rezervacie'),
            'time'             => __('Select a time', 'rezervacie'),
            'details'          => __('Enter your details', 'rezervacie'),
            'firstName'        => __('First name', 'rezervacie'),
            'lastName'         => __('Last name', 'rezervacie'),
            'email'            => __('Email', 'rezervacie'),
            'phone'            => __('Phone', 'rezervacie'),
            'note'             => __('Note', 'rezervacie'),
            'terms'            => __('I agree to the terms and conditions', 'rezervacie'),
            'privacy'          => __('Privacy policy', 'rezervacie'),
            'marketing'        => __('I want to receive news and offers', 'rezervacie'),
            'termsPre'         => __('I agree to the', 'rezervacie'),
            'termsLink'        => __('terms and conditions', 'rezervacie'),
            'termsDocTitle'    => __('Terms and Conditions', 'rezervacie'),
            'selectAll'        => __('Select all options', 'rezervacie'),
            'consentMore'      => __('Details', 'rezervacie'),
            'close'            => __('Close', 'rezervacie'),
            'required'         => __('required', 'rezervacie'),
            'understood'       => __('Got it', 'rezervacie'),
            'termsTitle'       => __('Consent to the terms is missing', 'rezervacie'),
            'termsMissing'     => __(
                'You can submit the booking only after agreeing to the terms and conditions. '
                . 'Please check the box.',
                'rezervacie'
            ),
            'book'             => __('Book', 'rezervacie'),
            'noTimes'          => __('There are no available times on this day.', 'rezervacie'),
            'waitlist'         => __('Join the waitlist for this day', 'rezervacie'),
            'waitlistOk'       => __("You're on the waitlist. We'll email you if a time slot opens up.", 'rezervacie'),
            'confirmed'        => __('Your booking is confirmed', 'rezervacie'),
            'pending'          => __('Your booking was received and is awaiting confirmation', 'rezervacie'),
            'emailSent'        => __("We've sent a confirmation to your email.", 'rezervacie'),
            'newBooking'       => __('New booking', 'rezervacie'),
            'cancel'           => __('Cancel booking', 'rezervacie'),
            'cancelAsk'        => __('Are you sure you want to cancel this booking?', 'rezervacie'),
            'cancelled'        => __('Your booking has been cancelled.', 'rezervacie'),
            'yourBooking'      => __('Your booking', 'rezervacie'),
            'months'           => [
                _x('January', 'month name', 'rezervacie'),
                _x('February', 'month name', 'rezervacie'),
                _x('March', 'month name', 'rezervacie'),
                _x('April', 'month name', 'rezervacie'),
                _x('May', 'month name', 'rezervacie'),
                _x('June', 'month name', 'rezervacie'),
                _x('July', 'month name', 'rezervacie'),
                _x('August', 'month name', 'rezervacie'),
                _x('September', 'month name', 'rezervacie'),
                _x('October', 'month name', 'rezervacie'),
                _x('November', 'month name', 'rezervacie'),
                _x('December', 'month name', 'rezervacie'),
            ],
            'days'             => [
                _x('Mon', 'short weekday', 'rezervacie'),
                _x('Tue', 'short weekday', 'rezervacie'),
                _x('Wed', 'short weekday', 'rezervacie'),
                _x('Thu', 'short weekday', 'rezervacie'),
                _x('Fri', 'short weekday', 'rezervacie'),
                _x('Sat', 'short weekday', 'rezervacie'),
                _x('Sun', 'short weekday', 'rezervacie'),
            ],
            'morning'          => __('Morning', 'rezervacie'),
            'afternoon'        => __('Afternoon', 'rezervacie'),
            'summary'          => __('Summary', 'rezervacie'),
            'total'            => __('Total', 'rezervacie'),
            'min'              => __('min.', 'rezervacie'),
            'error'            => __('Something went wrong. Please try again.', 'rezervacie'),
            'yes'              => __('Yes', 'rezervacie'),
            'no'               => __('No', 'rezervacie'),
            'choose'           => __('— select —', 'rezervacie'),
            'codeLabel'        => __('Discount code or gift voucher', 'rezervacie'),
            'codeApply'        => __('Apply', 'rezervacie'),
            'codeRemove'       => __('remove', 'rezervacie'),
            'payTitle'         => __('Payment', 'rezervacie'),
            'payOnline'        => __('Pay online by card', 'rezervacie'),
            'payQr'            => __('Pay by bank transfer / QR code', 'rezervacie'),
            'payQrHint'        => __('Scan the QR code in your banking app.', 'rezervacie'),
            'payRequired'      => __('Payment is required to complete the booking', 'rezervacie'),
            'payUntil'         => __('We hold your time slot until', 'rezervacie'),
            'paidOk'           => __('Payment was successful. Thank you!', 'rezervacie'),
            'paidFail'         => __('Payment was not completed.', 'rezervacie'),
            'payOnlineNow'     => __('Pay online now', 'rezervacie'),
            'redirecting'      => __('Redirecting to the payment gateway…', 'rezervacie'),
            'vouchersTitle'    => __('Gift vouchers', 'rezervacie'),
            'voucherBuy'       => __('Order a voucher', 'rezervacie'),
            'recipient'        => __('Who is this voucher for (name on the voucher)', 'rezervacie'),
            'message'          => __('Personal message', 'rezervacie'),
            'buyer'            => __('Your details', 'rezervacie'),
            'buyerName'        => __('First and last name', 'rezervacie'),
            'validity'         => __('Validity', 'rezervacie'),
            'daysUnit'         => __('days', 'rezervacie'),
            'voucherOk'        => __('Thank you for your order!', 'rezervacie'),
            'voucherPaid'      => __('Your voucher is active — we sent it to your email.', 'rezervacie'),
            'voucherWait'      => __("We'll email you the voucher as soon as payment is received.", 'rezervacie'),
            'voucherOpen'      => __('View voucher', 'rezervacie'),
            'couponLabel'      => __('Discount code', 'rezervacie'),
            'price'            => __('Price', 'rezervacie'),
            'paidLabel'        => __('Paid', 'rezervacie'),
            /* translators: %s: remaining amount due */
            'dueRemaining'     => __('(%s remaining)', 'rezervacie'),
            'status'           => __('Status', 'rezervacie'),
            'rateVisit'        => __('Rate your visit', 'rezervacie'),
            'amountLabel'      => __('Amount', 'rezervacie'),
            'refLabel'         => __('Reference', 'rezervacie'),
            'beneficiaryLabel' => __('Recipient', 'rezervacie'),
        ];
    }

    /**
     * Trieda HTML: bez kódov %XX a znakov mimo A-Z, a-z, 0-9, _ a - (sanitize_html_class).
     */
    private static function htmlClass(string $c): string
    {
        $c = (string) preg_replace('|%[a-fA-F0-9][a-fA-F0-9]|', '', $c);
        return (string) preg_replace('/[^A-Za-z0-9_-]/', '', $c);
    }
}
