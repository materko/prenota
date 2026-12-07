<?php

/**
 * - Odosielanie e-mailov rezervácií, poukážok, čakacej listiny a pripomienok.
 * - Zostaví zástupné symboly šablón a priloží súbor .ics k potvrdeniu alebo zmene.
 * - Posiela aj textové upozornenia administrátorovi a pracovníkovi.
 */

declare(strict_types=1);

namespace Prenota\Core\Domain;

use Prenota\Core\Booking\Reminder;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\BookingRepository;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Text\Sanitize;

use function Prenota\Core\__;
use function Prenota\Core\_x;

final class Mailer
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Zástupné symboly šablón e-mailov a ich popis v jazyku používateľa.
     * Názvy symbolov ostávajú rovnaké vo všetkých jazykoch (uložené šablóny ich používajú).
     *
     * @return array<string,string>
     */
    public function placeholders(): array
    {
        return [
            '{meno}'       => __('Customer\'s first name', 'rezervacie'),
            '{priezvisko}' => __('Customer\'s last name', 'rezervacie'),
            '{sluzba}'     => __('Service name', 'rezervacie'),
            '{pracovnik}'  => __('Staff member', 'rezervacie'),
            '{datum}'      => __('Date', 'rezervacie'),
            '{cas}'        => __('Start time', 'rezervacie'),
            '{trvanie}'    => __('Duration in minutes', 'rezervacie'),
            '{cena}'       => __('Price', 'rezervacie'),
            '{detail}'     => __('Booking summary', 'rezervacie'),
            '{odkaz}'      => __('Link to manage / cancel', 'rezervacie'),
            '{prevadzka}'  => __('Business name and contact', 'rezervacie'),
            '{rezervacia}' => __('Link to the booking form', 'rezervacie'),
            '{platba}'     => __('Payment details (QR / online), if anything is due', 'rezervacie'),
            '{kod}'        => __('Voucher code (voucher e-mails)', 'rezervacie'),
            '{poukazka}'   => __('Voucher name', 'rezervacie'),
            '{platnost}'   => __('Voucher validity', 'rezervacie'),
        ];
    }

    /**
     * Odošle zákazníkovi e-mail o rezervácii podľa šablóny.
     * Typy: pending, confirmed, cancelled, changed, reminder.
     *
     * @param array<string,mixed> $b    Riadok rezervácie.
     * @param string               $type Typ e-mailu.
     * @return bool True, ak bol e-mail odoslaný.
     */
    public function booking(array $b, string $type): bool
    {
        if (!$b['email']) {
            return false;
        }
        $ok = $this->k->translator()->withLocale((string) ($b['locale'] ?? ''), fn () => $this->bookingMail($b, $type));
        if (in_array($type, ['confirmed', 'pending', 'changed', 'cancelled'], true)) {
            $this->workerNotice($b, $type);
        }
        return (bool) $ok;
    }

    /**
     * Zostaví a odošle e-mail o rezervácii v aktuálnom jazyku textov pluginu.
     *
     * @param array<string,mixed> $b    Riadok rezervácie.
     * @param string               $type Typ e-mailu.
     * @return bool True, ak bol e-mail odoslaný.
     */
    private function bookingMail(array $b, string $type): bool
    {
        $c       = $this->k->config();
        $subject = (string) $c->get("tpl_{$type}_subject", '');
        $body    = (string) $c->get("tpl_{$type}_body", '');
        if (!$subject || !$body) {
            return false;
        }
        $vars       = $this->vars($b);
        $hasPayment = '' !== $vars['{platba}'] && false === strpos($body, '{platba}');
        if ($hasPayment && in_array($type, ['confirmed', 'pending', 'reminder'], true)) {
            $body = rtrim($body) . "\n\n{platba}";
        }
        $attach = [];
        if (in_array($type, ['confirmed', 'changed'], true)) {
            $attach[] = $this->ics($b);
        }
        $ok = $this->send((string) $b['email'], strtr($subject, $vars), strtr($body, $vars), $attach);
        foreach ($attach as $f) {
            @unlink($f);
        }
        return $ok;
    }

    /**
     * Oznámi administrátorovi novú rezerváciu.
     *
     * @param array<string,mixed> $b Riadok rezervácie.
     */
    public function adminNew(array $b): void
    {
        $label = 'pending' === $b['status']
            ? __('New booking (awaiting confirmation)', 'rezervacie')
            : __('New booking', 'rezervacie');
        $body = $this->detail($b);
        // translators: %s: customer name.
        $body .= "\n\n" . sprintf(__('Customer: %s', 'rezervacie'), $b['customer_name']);
        // translators: %s: e-mail address.
        $body .= "\n" . sprintf(__('E-mail: %s', 'rezervacie'), $b['email']);
        // translators: %s: phone number.
        $body .= "\n" . sprintf(__('Phone: %s', 'rezervacie'), $b['phone']);
        if ($b['note']) {
            // translators: %s: note text.
            $body .= "\n" . sprintf(__('Note: %s', 'rezervacie'), $b['note']);
        }
        // translators: %s: admin URL.
        $adminUrl = $this->k->urls()->admin('rzv-bookings', ['edit' => (int) $b['id']]);
        $body    .= "\n\n" . sprintf(__('Administration: %s', 'rezervacie'), $adminUrl);
        $this->adminText($label . ' – ' . $b['service_name'] . ' ' . $this->date((string) $b['start_at']), $body);
    }

    /**
     * Oznámi administrátorovi zrušenie rezervácie zákazníkom.
     *
     * @param array<string,mixed> $b Riadok rezervácie.
     */
    public function adminCancelled(array $b): void
    {
        $this->adminText(
            /* translators: 1: service name, 2: date and time. */
            sprintf(
                __('Customer cancelled the booking – %1$s %2$s', 'rezervacie'),
                $b['service_name'],
                $this->date((string) $b['start_at'])
            ),
            // translators: 1: customer name, 2: phone number.
            $this->detail($b) . "\n\n"
                . sprintf(__('Customer: %1$s %2$s', 'rezervacie'), $b['customer_name'], $b['phone'])
        );
    }

    /**
     * Odošle administrátorovi textový e-mail, ak sú upozornenia zapnuté.
     */
    public function adminText(string $subject, string $body): void
    {
        $c = $this->k->config();
        if (!$c->get('notify_admin')) {
            return;
        }
        $list = (string) ($c->get('notify_emails') ?: $c->get('business_email'));
        $to   = array_values(array_filter(array_map('trim', explode(',', $list))));
        if ($to) {
            $this->send($to, $subject, $body);
        }
    }

    /**
     * Upozorní zákazníka z čakacej listiny na uvoľnené termíny.
     *
     * @param array<string,mixed> $c     Riadok zákazníka.
     * @param array<string,mixed> $svc   Riadok služby.
     * @param string               $date  Dátum (Y-m-d).
     * @param string[]             $times Zoznam voľných časov.
     */
    public function waitlist(array $c, array $svc, string $date, array $times): void
    {
        $this->k->translator()->withLocale(
            (string) ($c['locale'] ?? ''),
            fn () => $this->waitlistMail($c, $svc, $date, $times)
        );
    }

    /**
     * Zostaví a odošle e-mail čakacej listiny v aktuálnom jazyku textov pluginu.
     *
     * @param array<string,mixed> $c     Riadok zákazníka.
     * @param array<string,mixed> $svc   Riadok služby.
     * @param string               $date  Dátum (Y-m-d).
     * @param string[]             $times Zoznam voľných časov.
     */
    private function waitlistMail(array $c, array $svc, string $date, array $times): void
    {
        $fmt   = $this->k->get(Format::class);
        $ocfg  = $this->k->config();
        $vars  = [
            '{meno}'       => $c['first_name'],
            '{priezvisko}' => $c['last_name'],
            '{sluzba}'     => $svc['name'],
            '{datum}'      => $fmt->date(_x('n/j/Y', 'date format', 'rezervacie'), $fmt->ts($date . ' 12:00:00')),
            '{cas}'        => implode(', ', array_slice($times, 0, 8)),
            '{rezervacia}' => $this->k->urls()->booking(),
            '{prevadzka}'  => $this->business(),
        ];
        $subject = strtr((string) $ocfg->get('tpl_waitlist_subject'), $vars);
        $body    = strtr((string) $ocfg->get('tpl_waitlist_body'), $vars);
        $this->send((string) $c['email'], $subject, $body);
    }

    /**
     * Upozorní pracovníka na zmenu rezervácie, ak má zapnuté upozornenia.
     *
     * @param array<string,mixed> $b    Riadok rezervácie.
     * @param string               $type Typ e-mailu.
     */
    private function workerNotice(array $b, string $type): void
    {
        $w = $this->k->repo(Tables::class)->row('workers', (int) $b['worker_id']);
        if (!$w || !$w['notify'] || !Sanitize::isEmail((string) $w['email'])) {
            return;
        }
        $labels = [
            'pending'   => __('New booking', 'rezervacie'),
            'confirmed' => __('Confirmed booking', 'rezervacie'),
            'changed'   => __('Changed booking', 'rezervacie'),
            'cancelled' => __('Cancelled booking', 'rezervacie'),
        ];
        // translators: 1: customer name, 2: phone number.
        $body = $this->detail($b) . "\n\n"
            . sprintf(__('Customer: %1$s %2$s', 'rezervacie'), $b['customer_name'], $b['phone']);
        if ($b['note']) {
            // translators: %s: note text.
            $body .= "\n" . sprintf(__('Note: %s', 'rezervacie'), $b['note']);
        }
        $label = $labels[$type] ?? __('Booking', 'rezervacie');
        $this->send(
            (string) $w['email'],
            $label . ' – ' . $b['service_name'] . ' ' . $this->date((string) $b['start_at']),
            $body
        );
    }

    /**
     * Zostaví hodnoty zástupných symbolov pre rezerváciu.
     *
     * @param array<string,mixed> $b Riadok rezervácie.
     * @return array<string,string> Mapa symbol => hodnota.
     */
    public function vars(array $b): array
    {
        $fmt      = $this->k->get(Format::class);
        $ts       = $fmt->ts((string) $b['start_at']);
        $payments = $this->k->get(Payments::class);
        $isDue    = in_array($b['status'], ['confirmed', 'pending'], true) && $this->k->config()->get('qr_enabled');
        return [
            '{meno}'       => $b['first_name'],
            '{priezvisko}' => $b['last_name'],
            '{sluzba}'     => $b['service_name'],
            '{pracovnik}'  => $b['worker_name'],
            '{datum}'      => $fmt->date(_x('n/j/Y', 'date format', 'rezervacie'), $ts),
            '{cas}'        => $fmt->date('H:i', $ts),
            '{trvanie}'    => (string) round(($fmt->ts((string) $b['end_at']) - $ts) / 60),
            '{cena}'       => $fmt->money($this->k->get(Pricing::class)->total($b)),
            '{detail}'     => $this->detail($b),
            '{odkaz}'      => $this->k->get(Booking::class)->manageUrl($b),
            '{prevadzka}'  => $this->business(),
            '{rezervacia}' => $this->k->urls()->booking(),
            '{platba}'     => $isDue ? $payments->emailText($payments->forBookingDue($b)) : '',
        ];
    }

    /**
     * Odošle kupujúcemu e-mail s objednávkou poukážky a platobnými údajmi.
     *
     * @param array<string,mixed> $v Riadok poukážky.
     */
    public function voucherOrder(array $v): void
    {
        $ins  = $this->k->get(Payments::class)->pendingForVoucher((int) $v['id']);
        $link = $this->k->get(Vouchers::class)->url($v);
        $this->voucherMail(
            $v,
            'tpl_voucher_order',
            [
                /* translators: %s: link to the voucher and payment. */
                '{platba}' => $this->k->get(Payments::class)->emailText($ins) . "\n\n"
                    . sprintf(__('Voucher and payment: %s', 'rezervacie'), $link),
            ]
        );
    }

    /**
     * Odošle kupujúcemu e-mail s uhradenou poukážkou.
     *
     * @param array<string,mixed> $v Riadok poukážky.
     */
    public function voucher(array $v): void
    {
        $this->voucherMail($v, 'tpl_voucher', []);
    }

    /**
     * Odošle e-mail poukážky podľa šablóny.
     *
     * @param array<string,mixed>  $v     Riadok poukážky.
     * @param string                $tpl   Predpona kľúčov šablóny.
     * @param array<string,string>  $extra Doplnkové hodnoty symbolov.
     */
    private function voucherMail(array $v, string $tpl, array $extra): void
    {
        if (!Sanitize::isEmail((string) $v['buyer_email'])) {
            return;
        }
        $this->k->translator()->withLocale(
            (string) ($v['locale'] ?? ''),
            fn () => $this->voucherSend($v, $tpl, $extra)
        );
    }

    /**
     * Odošle e-mail poukážky v aktuálnom jazyku textov pluginu.
     *
     * @param array<string,mixed>  $v     Riadok poukážky.
     * @param string                $tpl   Predpona kľúčov šablóny.
     * @param array<string,string>  $extra Doplnkové hodnoty symbolov.
     */
    private function voucherSend(array $v, string $tpl, array $extra): void
    {
        $c     = $this->k->config();
        $first = explode(' ', trim((string) $v['buyer_name']))[0];
        $vars  = $extra + [
            '{meno}'      => $first,
            '{kod}'       => $v['code'],
            '{poukazka}'  => $v['name'],
            '{cena}'      => $this->k->get(Format::class)->money((float) $v['price'] - (float) $v['discount']),
            '{platnost}'  => $this->k->get(Vouchers::class)->date($v['valid_to']),
            '{odkaz}'     => $this->k->get(Vouchers::class)->url($v),
            '{prevadzka}' => $this->business(),
            '{platba}'    => '',
        ];
        $subject = strtr((string) $c->get($tpl . '_subject'), $vars);
        $body    = strtr((string) $c->get($tpl . '_body'), $vars);
        $this->send((string) $v['buyer_email'], $subject, $body);
    }

    /**
     * Zostaví textové zhrnutie rezervácie.
     *
     * @param array<string,mixed> $b Riadok rezervácie.
     * @return string Viacriadkový text.
     */
    public function detail(array $b): string
    {
        $fmt   = $this->k->get(Format::class);
        $ts    = $fmt->ts((string) $b['start_at']);
        $lines = [
            /* translators: 1: service name. */
            sprintf(__('Service: %s', 'rezervacie'), $b['service_name']),
            // translators: 1: start date and time, 2: end time.
            sprintf(
                __('Appointment: %1$s – %2$s', 'rezervacie'),
                $fmt->date(_x('l n/j/Y, H:i', 'day name and date and time format', 'rezervacie'), $ts),
                $fmt->date('H:i', $fmt->ts((string) $b['end_at']))
            ),
        ];
        if ($b['worker_name']) {
            // translators: %s: staff member name.
            $lines[] = sprintf(__('Staff member: %s', 'rezervacie'), $b['worker_name']);
        }
        foreach ($b['addons_list'] as $a) {
            $lines[] = '+ ' . $a['name'];
        }
        if ((float) $b['price'] > 0) {
            if ((float) $b['discount'] > 0) {
                // translators: %s: loyalty level name.
                $loyalty = $b['loyalty_level'] ? sprintf(__('loyalty %s', 'rezervacie'), $b['loyalty_level']) : '';
                $why     = implode(', ', array_filter([$b['coupon_code'], $loyalty]));
                $lines[] = $why
                    // translators: 1: discount reason, 2: discount amount.
                    ? sprintf(__('Discount (%1$s): −%2$s', 'rezervacie'), $why, $fmt->money($b['discount']))
                    // translators: %s: discount amount.
                    : sprintf(__('Discount: −%s', 'rezervacie'), $fmt->money($b['discount']));
            }
            if ((float) $b['voucher_amount'] > 0) {
                // translators: %s: paid amount.
                $lines[] = sprintf(__('Paid with voucher: −%s', 'rezervacie'), $fmt->money($b['voucher_amount']));
            }
            // translators: %s: total price.
            $lines[] = sprintf(__('Price: %s', 'rezervacie'), $fmt->money($this->k->get(Pricing::class)->total($b)));
            if ((float) $b['paid'] > 0) {
                // translators: 1: amount paid, 2: amount still due.
                $lines[] = sprintf(
                    __('Paid: %1$s, remaining: %2$s', 'rezervacie'),
                    $fmt->money($b['paid']),
                    $fmt->money($this->k->get(Pricing::class)->due($b))
                );
            }
        }
        foreach ($b['answers_list'] as $a) {
            $lines[] = $a['label'] . ': ' . $a['value'];
        }
        return implode("\n", $lines);
    }

    /**
     * Vráti názov a kontakt prevádzky ako viacriadkový text.
     */
    public function business(): string
    {
        $c = $this->k->config();
        return trim(
            implode(
                "\n",
                array_filter([
                    $c->get('business_name'),
                    $c->get('business_address'),
                    $c->get('business_phone'),
                    $c->get('business_email'),
                    $c->get('email_footer'),
                ])
            )
        );
    }

    /**
     * Naformátuje dátum a čas v časovej zóne webu.
     *
     * @param string $dt Dátum a čas (Y-m-d H:i:s).
     * @return string Formátovaný dátum a čas.
     */
    public function date(string $dt): string
    {
        $fmt = $this->k->get(Format::class);
        return $fmt->date(_x('n/j/Y H:i', 'date and time format', 'rezervacie'), $fmt->ts($dt));
    }

    /**
     * Odošle e-mail s hlavičkami odosielateľa a odpovede.
     *
     * @param string|array<int,string> $to          Príjemca alebo príjemcovia.
     * @param string                    $subject     Predmet.
     * @param string                    $body        Telo správy.
     * @param string[]                  $attachments Cesty príloh.
     * @return bool True, ak systém prijal správu na odoslanie.
     */
    public function send(string|array $to, string $subject, string $body, array $attachments = []): bool
    {
        $headers = [];
        $c       = $this->k->config();
        $from    = (string) $c->get('email_from');
        if (Sanitize::isEmail($from)) {
            $fromName  = htmlspecialchars_decode((string) $c->get('email_from_name'), ENT_QUOTES);
            $headers[] = sprintf('From: %s <%s>', $fromName, $from);
        }
        $reply = (string) $c->get('business_email');
        if (Sanitize::isEmail($reply)) {
            $headers[] = 'Reply-To: ' . $reply;
        }
        $body = (string) $this->k->events()->filter('rezervacie_mail_body', $body, $subject, $to);
        $to   = is_array($to) ? array_values($to) : $to;
        return $this->k->mail()->send($to, $subject, $body, $headers, array_values($attachments));
    }

    /**
     * Či je čas poslať pripomienku.
     * 0 = ešte nie, 1 = prvú, 2 = druhú (alebo jedinú, ak už nastal aj čas druhej).
     *
     * @param array<string,mixed> $b   Rezervácia (start_at, reminder_sent).
     * @param int                  $now Aktuálny čas (timestamp).
     * @return int Nová hodnota reminder_sent alebo 0.
     */
    public function reminderDue(array $b, int $now): int
    {
        return Reminder::due(
            (string) $b['start_at'],
            (int) $b['reminder_sent'],
            $now,
            $this->k->clock()->timezone(),
            $this->k->config()->all()
        );
    }

    /**
     * Pripomienky a údržba – volá cron každých 15 minút.
     */
    public function cron(): void
    {
        $c = $this->k->config();
        if ($c->get('reminder')) {
            $now  = $this->k->clock()->now();
            $span = max(
                (int) $c->get('reminder_hours', 24),
                ((int) $c->get('reminder_days', 1) + 1) * 24,
                (int) $c->get('reminder2_hours', 2)
            );
            $rows = $this->k->repo(BookingRepository::class)->dueForReminder(
                $this->k->localTime($now),
                $this->k->localTime($now + $span * 3600)
            );
            foreach ($rows as $r) {
                $step = $this->reminderDue($r, $now);
                if (!$step) {
                    continue;
                }
                $this->k->repo(BookingRepository::class)->update((int) $r['id'], ['reminder_sent' => $step]);
                $b = $this->k->get(Booking::class)->get((int) $r['id']);
                // Nepripomínať rezervácie vytvorené tesne pred termínom.
                if ($b && $this->k->get(Format::class)->ts((string) $b['created_at']) < $now - 3600) {
                    $this->booking($b, 'reminder');
                }
            }
        }
        $this->k->get(Waitlist::class)->cleanup();
        $this->k->get(Payments::class)->cron();
        $this->k->get(Vouchers::class)->cron();
        $this->k->get(Ratings::class)->cron();
        // Rozšírenia sa napájajú priamo na akciu 'rzv_cron' (nevolať ju odtiaľto – rekurzia).
    }

    /**
     * Vytvorí dočasný súbor .ics s termínom rezervácie.
     *
     * @param array<string,mixed> $b Riadok rezervácie.
     * @return string Cesta k vytvorenému súboru.
     */
    private function ics(array $b): string
    {
        $fmt   = $this->k->get(Format::class);
        $stamp = fn (string $s): string => gmdate('Ymd\THis\Z', $fmt->ts($s));
        $esc   = fn (mixed $s): string => str_replace(
            ['\\', ';', ',', "\n"],
            ['\\\\', '\\;', '\\,', "\\n"],
            (string) $s
        );
        $ics   = implode(
            "\r\n",
            [
                'BEGIN:VCALENDAR',
                'VERSION:2.0',
                'PRODID:-//Rezervacie//WP//SK',
                'METHOD:PUBLISH',
                'BEGIN:VEVENT',
                'UID:rzv-' . $b['id'] . '@' . parse_url($this->k->urls()->home(), PHP_URL_HOST),
                'DTSTAMP:' . gmdate('Ymd\THis\Z'),
                'DTSTART:' . $stamp((string) $b['start_at']),
                'DTEND:' . $stamp((string) $b['end_at']),
                'SUMMARY:' . $esc($b['service_name'] . ' – ' . $this->k->config()->get('business_name')),
                'LOCATION:' . $esc($this->k->config()->get('business_address')),
                'DESCRIPTION:' . $esc($this->detail($b)),
                'END:VEVENT',
                'END:VCALENDAR',
                '',
            ]
        );
        $file = rtrim(sys_get_temp_dir(), '/\\') . '/rezervacia-' . $b['id'] . '.ics';
        file_put_contents($file, $ics);
        return $file;
    }
}
