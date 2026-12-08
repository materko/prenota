<?php

/**
 * - E-maily platformy: overenie registrácie a upozornenia vlastníkovi firmy (koniec skúšky, zmazanie údajov).
 * - Idú cez SMTP inštalácie (Support\SmtpTransport) s odosielateľom a menom platformy (smtp.from, smtp.from_name).
 * - Jazyk e-mailu je jazyk firmy, inak jazyk inštalácie.
 * - Chyba odoslania ide do logu bez adresy príjemcu a bez obsahu.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Port\MailTransport;
use Prenota\Core\Support\SmtpTransport;

final class PlatformMailer
{
    private MailTransport $transport;

    public function __construct(private Config $cfg, ?MailTransport $transport = null)
    {
        $smtp            = $this->cfg->smtp();
        $smtp           += ['from_name' => 'Prenota'];
        $this->transport = $transport ?? new SmtpTransport($smtp, null, static function (string $message): void {
            error_log('[platform] ' . $message);
        });
    }

    /**
     * E-mail s odkazom na overenie registrácie.
     */
    public function verification(string $to, string $url, string $business, int $hours, string $locale = ''): bool
    {
        return $this->send($to, $locale, static fn (): array => [
            /* translators: %s: business name */
            sprintf(__('Confirm the registration of %s', 'rezervacie'), $business),
            sprintf(
                /* translators: 1: business name, 2: number of hours, 3: confirmation link */
                __("Confirm the registration of %1\$s with this link (valid for %2\$d hours):\n%3\$s", 'rezervacie'),
                $business,
                $hours,
                $url
            ) . "\n\n" . __('If you did not register, ignore this email.', 'rezervacie') . "\n",
        ]);
    }

    /**
     * Upozornenie pred koncom skúšobnej doby ($days > 0) alebo v deň konca ($days = 0).
     */
    public function trialWarning(Tenant $t, int $days, int $end, string $adminUrl): bool
    {
        $date = fn (): string => I18n::date($end, $this->tz($t));
        return $this->send($t->ownerEmail, $t->locale, fn (): array => [
            0 === $days
                /* translators: %s: business name */
                ? sprintf(__('The trial of %s ends today', 'rezervacie'), $t->name)
                /* translators: %s: business name */
                : sprintf(__('The trial of %s ends soon', 'rezervacie'), $t->name),
            sprintf(
                /* translators: 1: business name, 2: date */
                __('The trial of %1$s ends on %2$s.', 'rezervacie'),
                $t->name,
                $date()
            ) . ' ' . $this->payText() . "\n\n" . $adminUrl . "\n",
        ]);
    }

    /**
     * Oznámenie, že skúšobná doba alebo predplatné skončili a administrácia je len na čítanie.
     */
    public function expired(Tenant $t, int $deleteAt, string $adminUrl): bool
    {
        $date = fn (): string => I18n::date($deleteAt, $this->tz($t));
        return $this->send($t->ownerEmail, $t->locale, fn (): array => [
            /* translators: %s: business name */
            sprintf(__('%s: the account is read-only', 'rezervacie'), $t->name),
            __('The account is read-only because the trial or subscription has ended.', 'rezervacie') . ' '
                . __('Online booking is temporarily unavailable.', 'rezervacie') . ' ' . $this->payText() . "\n"
                /* translators: %s: date of data deletion */
                . sprintf(__('Without payment, the data will be deleted on %s.', 'rezervacie'), $date())
                . "\n\n" . $adminUrl . "\n",
        ]);
    }

    /**
     * Upozornenie pred zmazaním údajov firmy.
     */
    public function deleteWarning(Tenant $t, int $deleteAt, string $adminUrl): bool
    {
        $date = fn (): string => I18n::date($deleteAt, $this->tz($t));
        return $this->send($t->ownerEmail, $t->locale, fn (): array => [
            /* translators: %s: business name */
            sprintf(__('%s: the data will be deleted soon', 'rezervacie'), $t->name),
            /* translators: %s: date of data deletion */
            sprintf(__('Without payment, the data will be deleted on %s.', 'rezervacie'), $date()) . ' '
                . $this->payText() . "\n\n" . $adminUrl . "\n",
        ]);
    }

    /**
     * @param \Closure():array{0:string,1:string} $build Predmet a telo v jazyku e-mailu.
     */
    private function send(string $to, string $locale, \Closure $build): bool
    {
        $locale = '' !== $locale ? $locale : $this->cfg->locale();
        [$subject, $body] = I18n::with(I18n::translator($locale), $build);
        $ok = $this->transport->send($to, $subject, $body);
        if (!$ok) {
            error_log('[platform] mail not sent: ' . ($this->transport instanceof SmtpTransport
                ? $this->transport->lastError() : 'transport error'));
        }
        return $ok;
    }

    private function payText(): string
    {
        $pay = $this->cfg->payUrl();
        $txt = __('Pay to continue using it.', 'rezervacie');
        return '' !== $pay ? $txt . ' ' . $pay : $txt;
    }

    private function tz(Tenant $t): string
    {
        return '' !== $t->timezone ? $t->timezone : $this->cfg->timezone();
    }
}
