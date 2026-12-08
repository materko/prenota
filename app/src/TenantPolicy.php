<?php

/**
 * - Pravidlá stavu firmy na jednom mieste: REST, administrácia, verejné stránky, e-maily a cron sa pýtajú tejto triedy.
 * - Platný stav sa počíta z registra a času: trial po trial_ends_at je expired, active po paid_until je past_due.
 * - Stav past_due po lehote lifecycle.past_due_grace_days (od paid_until) je expired; cron zapíše stav do registra.
 * - trial: všetky funkcie, pruh „Skúška do <dátum>“, verejné stránky noindex a denný limit e-mailov (trial_mail_limit).
 * - active: bez obmedzení; past_due: ako active s pruhom o platbe.
 * - expired: administrácia len na čítanie (REST zápis = 402 rzv_tenant_expired), bez nových rezervácií a e-mailov.
 * - suspended: ako expired, zápis = 403 rzv_tenant_suspended a prihlásenie účtov firmy nie je možné.
 * - Odkaz na správu existujúcej rezervácie (čítanie) funguje v každom stave.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Port\Clock;

final class TenantPolicy
{
    /**
     * Metódy HTTP bez zápisu.
     */
    public const READ_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function __construct(private Config $cfg, private Clock $clock)
    {
    }

    public function now(): int
    {
        return $this->clock->now();
    }

    /**
     * Platný stav firmy a čas, odkedy platí.
     *
     * @return array{0:string,1:int}
     */
    public function effective(Tenant $t): array
    {
        $now   = $this->clock->now();
        $since = Tenant::ts($t->statusSince) ?? Tenant::ts($t->updatedAt) ?? $now;
        if (Tenant::TRIAL === $t->status) {
            $end = Tenant::ts($t->trialEndsAt);
            return null !== $end && $end <= $now ? [Tenant::EXPIRED, $end] : [Tenant::TRIAL, $since];
        }
        if (Tenant::ACTIVE === $t->status) {
            $paid = Tenant::ts($t->paidUntil);
            if (null === $paid || $paid > $now) {
                return [Tenant::ACTIVE, $since];
            }
            $since = $paid;
        } elseif (Tenant::PAST_DUE !== $t->status) {
            return [$t->status, $since];
        }
        $start = Tenant::ts($t->paidUntil) ?? $since;
        $grace = $start + $this->cfg->lifecycle('past_due_grace_days') * 86400;
        return $grace <= $now ? [Tenant::EXPIRED, $grace] : [Tenant::PAST_DUE, $start];
    }

    public function status(Tenant $t): string
    {
        return $this->effective($t)[0];
    }

    /**
     * Či firma smie zapisovať (administrácia, nové rezervácie, poukážky, hodnotenia).
     */
    public function writable(Tenant $t): bool
    {
        return in_array($this->status($t), [Tenant::TRIAL, Tenant::ACTIVE, Tenant::PAST_DUE], true);
    }

    /**
     * Či sa smú prihlásiť účty firmy (nie pri suspended).
     */
    public function loginAllowed(Tenant $t): bool
    {
        return Tenant::SUSPENDED !== $this->status($t);
    }

    /**
     * Či verejné stránky majú noindex (skúšobná doba a firma bez prevádzky).
     */
    public function noindex(Tenant $t): bool
    {
        return !in_array($this->status($t), [Tenant::ACTIVE, Tenant::PAST_DUE], true);
    }

    /**
     * Denný limit e-mailov firmy: 0 = bez limitu, -1 = e-maily nejdú (okrem systémových), inak počet za deň.
     */
    public function mailLimit(Tenant $t): int
    {
        $status = $this->status($t);
        if (Tenant::TRIAL === $status) {
            return $this->cfg->lifecycle('trial_mail_limit');
        }
        return $this->writable($t) ? 0 : -1;
    }

    /**
     * Chyba REST pre zápis firmy bez práva zápisu, alebo null.
     *
     * @return array{code:string,message:string,status:int}|null
     */
    public function restError(Tenant $t, string $method): ?array
    {
        if (in_array(strtoupper($method), self::READ_METHODS, true) || $this->writable($t)) {
            return null;
        }
        if (Tenant::SUSPENDED === $this->status($t)) {
            return ['code' => 'rzv_tenant_suspended', 'message' => $this->suspendedText(), 'status' => 403];
        }
        return ['code' => 'rzv_tenant_expired', 'message' => $this->readOnlyText(), 'status' => 402];
    }

    /**
     * Pruh v administrácii firmy: úroveň (info, warning, error), text a odkaz na platbu, alebo null.
     *
     * @return array{level:string,text:string,pay:string}|null
     */
    public function banner(Tenant $t): ?array
    {
        [$status, $since] = $this->effective($t);
        $tz   = '' !== $t->timezone ? $t->timezone : $this->cfg->timezone();
        $pay  = $this->cfg->payUrl();
        $date = static fn (int $ts): string => I18n::date($ts, $tz);
        if (Tenant::TRIAL === $status) {
            $end = Tenant::ts($t->trialEndsAt);
            /* translators: %s: date when the trial ends */
            $text = null !== $end
                ? sprintf(__('Trial until %s', 'rezervacie'), $date($end)) : __('Trial', 'rezervacie');
            return ['level' => 'info', 'text' => $text, 'pay' => $pay];
        }
        if (Tenant::PAST_DUE === $status) {
            $grace = $since + $this->cfg->lifecycle('past_due_grace_days') * 86400;
            return ['level' => 'warning', 'text' => sprintf(
                /* translators: %s: date when the account becomes read-only */
                __('The payment is overdue. Without payment, the account becomes read-only on %s.', 'rezervacie'),
                $date($grace)
            ), 'pay' => $pay];
        }
        if (Tenant::EXPIRED === $status) {
            $text   = $this->readOnlyText() . ' ' . __('Pay to continue using it.', 'rezervacie');
            $delete = Tenant::ts($t->deleteAt)
                ?? $since + $this->cfg->lifecycle('retention_days') * 86400;
            /* translators: %s: date of data deletion */
            $text .= ' '
                . sprintf(__('Without payment, the data will be deleted on %s.', 'rezervacie'), $date($delete));
            return ['level' => 'error', 'text' => $text, 'pay' => $pay];
        }
        if (Tenant::SUSPENDED === $status) {
            return ['level' => 'error', 'text' => $this->suspendedText(), 'pay' => ''];
        }
        return null;
    }

    public function readOnlyText(): string
    {
        return __('The account is read-only because the trial or subscription has ended.', 'rezervacie');
    }

    public function suspendedText(): string
    {
        return __('This account is suspended.', 'rezervacie');
    }

    /**
     * Text verejnej stránky firmy bez nových rezervácií.
     */
    public function unavailableText(): string
    {
        return __('Online booking is temporarily unavailable.', 'rezervacie');
    }
}
