<?php

/**
 * - Zmeny stavu firmy správcom platformy: aktivácia, predĺženie skúšky, pozastavenie, obnovenie a plán zmazania.
 * - Rovnaké metódy volajú príkazy tenant:* aj stránky správy platformy; každá akcia ide do záznamu Audit.
 * - Aktivácia (napr. expired → active) mení len riadok registra; údaje firmy ostanú a zápis znova funguje.
 * - Zmazanie je len plán: stav suspended a delete_at o delete_delay_hours; údaje zmaže až cron (Lifecycle).
 * - Obnovenie (resume) zruší pozastavenie aj plán zmazania a vráti stav podľa dátumov (active, trial alebo expired).
 */

declare(strict_types=1);

namespace Prenota\App;

final class TenantAdmin
{
    public function __construct(private App $app, private string $actor)
    {
    }

    /**
     * Platiaca firma do dátumu (vrátane), voliteľne s plánom.
     *
     * @param string $until Dátum Y-m-d (UTC), najskôr dnes.
     * @throws \InvalidArgumentException Pri zlom dátume alebo neznámej firme.
     */
    public function activate(string $slug, string $until, ?string $plan = null): Tenant
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $until, new \DateTimeZone('UTC'));
        if (false === $date || $date->format('Y-m-d') !== $until) {
            throw new \InvalidArgumentException('The date must be YYYY-MM-DD.');
        }
        $end = $date->getTimestamp() + 86399;
        if ($end < $this->app->clock()->now()) {
            throw new \InvalidArgumentException('The paid-until date is in the past.');
        }
        $changes = [
            'status'     => Tenant::ACTIVE,
            'paid_until' => Tenant::utc($end),
            'delete_at'  => null,
            'notices'    => [],
        ];
        if (null !== $plan && '' !== $plan) {
            $changes['plan'] = $plan;
        }
        return $this->change($slug, 'activate', $changes);
    }

    /**
     * Predĺži skúšobnú dobu o počet dní (od konca skúšky, alebo od dnes, ak už skončila).
     *
     * @throws \InvalidArgumentException Pri zlom počte dní alebo neznámej firme.
     */
    public function extendTrial(string $slug, int $days): Tenant
    {
        if ($days < 1 || $days > 365) {
            throw new \InvalidArgumentException('Days must be 1-365.');
        }
        $t     = $this->tenant($slug);
        $start = max($this->app->clock()->now(), Tenant::ts($t->trialEndsAt) ?? 0);
        return $this->change($slug, 'extend-trial', [
            'status'        => Tenant::TRIAL,
            'trial_ends_at' => Tenant::utc($start + $days * 86400),
            'delete_at'     => null,
            'notices'       => [],
        ]);
    }

    /**
     * Pozastaví firmu: bez prihlásenia účtov firmy, bez zápisu a bez rezervácií.
     */
    public function suspend(string $slug): Tenant
    {
        $this->tenant($slug);
        return $this->change($slug, 'suspend', ['status' => Tenant::SUSPENDED]);
    }

    /**
     * Zruší pozastavenie a plán zmazania; stav podľa dátumov: active, trial alebo expired.
     *
     * @throws \InvalidArgumentException Ak firma nie je pozastavená.
     */
    public function resume(string $slug): Tenant
    {
        $t = $this->tenant($slug);
        if (Tenant::SUSPENDED !== $t->status) {
            throw new \InvalidArgumentException('The tenant is not suspended.');
        }
        $now  = $this->app->clock()->now();
        $cfg  = $this->app->config();
        $paid = Tenant::ts($t->paidUntil);
        $end  = Tenant::ts($t->trialEndsAt);
        if (null !== $paid && $paid > $now) {
            $changes = ['status' => Tenant::ACTIVE, 'delete_at' => null];
        } elseif (null === $paid && null !== $end && $end > $now) {
            $changes = ['status' => Tenant::TRIAL, 'delete_at' => null];
        } else {
            $changes = [
                'status'    => Tenant::EXPIRED,
                'delete_at' => Tenant::utc($now + $cfg->lifecycle('retention_days') * 86400),
                'notices'   => [],
            ];
        }
        return $this->change($slug, 'resume', $changes);
    }

    /**
     * Naplánuje zmazanie údajov firmy (stav suspended, delete_at o delete_delay_hours).
     *
     * @param string $confirm Musí sa zhodovať so slugom firmy.
     * @throws \InvalidArgumentException Bez potvrdenia alebo pri neznámej firme.
     */
    public function scheduleDelete(string $slug, string $confirm): Tenant
    {
        $this->tenant($slug);
        if (!hash_equals($slug, $confirm)) {
            throw new \InvalidArgumentException('Confirm the deletion with the tenant slug.');
        }
        $at = $this->app->clock()->now() + $this->app->config()->lifecycle('delete_delay_hours') * 3600;
        return $this->change($slug, 'schedule-delete', [
            'status'    => Tenant::SUSPENDED,
            'delete_at' => Tenant::utc($at),
        ]);
    }

    private function tenant(string $slug): Tenant
    {
        $t = $this->app->registry()->get($slug);
        if (null === $t) {
            throw new \InvalidArgumentException('Unknown tenant "' . $slug . '".');
        }
        return $t;
    }

    /**
     * @param array<string,string|list<string>|null> $changes
     */
    private function change(string $slug, string $action, array $changes): Tenant
    {
        $before = $this->tenant($slug);
        $after  = $this->app->registry()->update($slug, $changes);
        $this->app->audit()->log($this->actor, $action, $slug, [
            'from'          => $before->status,
            'to'            => $after->status,
            'plan'          => $after->plan,
            'trial_ends_at' => $after->trialEndsAt,
            'paid_until'    => $after->paidUntil,
            'delete_at'     => $after->deleteAt,
        ]);
        return $after;
    }
}
