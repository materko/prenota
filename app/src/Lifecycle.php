<?php

/**
 * - Údržba stavov firiem z príkazu cron: prechody stavu, upozornenia, zmazanie údajov a čistenie registrácií.
 * - Prechody: trial po konci skúšky → expired, active po paid_until → past_due, past_due po lehote → expired.
 * - Pri prechode na expired nastaví delete_at = začiatok expired + retention_days (predvolene 60 dní).
 * - Zmazanie je najskôr delete_warn_days od prechodu, aby vlastník vždy dostal upozornenie pred zmazaním.
 * - Upozornenia pred koncom skúšky (trial_warn_days, napr. 7 a 1 deň) a v deň konca (0) idú každé raz (stĺpec notices).
 * - Dni do konca skúšky sa počítajú podľa kalendára v pásme firmy.
 * - Pri viacerých dosiahnutých dňoch naraz ide len najbližšie upozornenie; delete_warn_days pred zmazaním ide jedno.
 * - Zmazanie: firma v stave expired alebo suspended s delete_at v minulosti; Storage::deleteData a záznam z registra.
 * - Režim dryRun nič nemení ani neposiela, len vypíše plánované kroky.
 * - Každý prechod a zmazanie ide do záznamu Audit (actor cron).
 */

declare(strict_types=1);

namespace Prenota\App;

final class Lifecycle
{
    public function __construct(private App $app, private PlatformMailer $mailer)
    {
    }

    /**
     * Prejde všetky firmy a čakajúce registrácie; vráti riadky pre výpis.
     *
     * @return list<string>
     */
    public function run(bool $dryRun = false): array
    {
        $out = [];
        foreach ($this->app->registry()->all() as $t) {
            try {
                foreach ($this->tenant($t, $dryRun) as $line) {
                    $out[] = $t->slug . ': ' . $line;
                }
            } catch (\Throwable $e) {
                $out[] = $t->slug . ': lifecycle error: ' . $e->getMessage();
            }
        }
        $n = $this->app->signups()->purge($dryRun);
        if ($n > 0) {
            $out[] = ($dryRun ? 'would purge ' : 'purged ') . $n . ' pending signup(s)';
        }
        return $out;
    }

    /**
     * Kroky pre jednu firmu.
     *
     * @return list<string>
     */
    public function tenant(Tenant $t, bool $dryRun): array
    {
        $cfg    = $this->app->config();
        $policy = $this->app->policy();
        $reg    = $this->app->registry();
        $now    = $this->app->clock()->now();
        $admin  = $cfg->tenantUrl($t->slug) . TenantUrls::ADMIN;
        $out    = [];
        $prefix = $dryRun ? 'would ' : '';

        [$status, $since] = $policy->effective($t);
        if ($status !== $t->status) {
            $changes = ['status' => $status, 'status_since' => Tenant::utc($since)];
            if (Tenant::EXPIRED === $status) {
                // Oneskorený cron (alebo stará firma) nezmaže údaje skôr ako po lehote upozornenia.
                $changes['delete_at'] = Tenant::utc(max(
                    $since + $cfg->lifecycle('retention_days') * 86400,
                    $now + $cfg->lifecycle('delete_warn_days') * 86400
                ));
            }
            $out[] = $prefix . 'change status ' . $t->status . ' -> ' . $status;
            if (!$dryRun) {
                $new = $reg->update($t->slug, $changes);
                if (Tenant::EXPIRED === $status) {
                    $this->mailer->expired($new, Tenant::ts($new->deleteAt) ?? $now, $admin);
                    $new = $reg->update($t->slug, ['notices' => array_merge($new->notices, ['expired'])]);
                }
                $this->app->audit()->log('cron', 'status', $t->slug, ['from' => $t->status, 'to' => $status]);
                $t = $new;
            } else {
                $t = clone $t;
                $t->status   = $status;
                $t->deleteAt = $changes['delete_at'] ?? $t->deleteAt;
            }
        }

        if (Tenant::TRIAL === $t->status) {
            $line = $this->trialWarning($t, $now, $admin, $dryRun);
            if ('' !== $line) {
                $out[] = $prefix . $line;
            }
        }

        $delete = Tenant::ts($t->deleteAt);
        $warn = Tenant::EXPIRED === $t->status && null !== $delete && $delete > $now && !$t->noticed('delete-warn')
            && $delete - $now <= $cfg->lifecycle('delete_warn_days') * 86400;
        if ($warn) {
            $out[] = $prefix . 'send the deletion warning';
            if (!$dryRun) {
                $this->mailer->deleteWarning($t, $delete, $admin);
                $t = $reg->update($t->slug, ['notices' => array_merge($t->notices, ['delete-warn'])]);
            }
        }

        if (in_array($t->status, [Tenant::EXPIRED, Tenant::SUSPENDED], true) && null !== $delete && $delete <= $now) {
            $data  = $this->app->storage()->deleteData($t->slug, $dryRun);
            $out[] = $prefix . 'delete data: ' . count($data['tables']) . ' table(s)'
                . ('' !== $data['dir'] ? ', directory tenants/' . $t->slug : '');
            if (!$dryRun) {
                $reg->remove($t->slug);
                $this->app->audit()->log('cron', 'delete', $t->slug, [
                    'status' => $t->status,
                    'tables' => $data['tables'],
                    'dir'    => '' !== $data['dir'] ? 'tenants/' . $t->slug : '',
                ]);
            }
        }
        return $out;
    }

    /**
     * Upozornenie pred koncom skúšky: najbližší dosiahnutý deň z trial_warn_days, ktorý ešte nebol poslaný.
     */
    private function trialWarning(Tenant $t, int $now, string $admin, bool $dryRun): string
    {
        $end = Tenant::ts($t->trialEndsAt);
        if (null === $end || $end <= $now) {
            return '';
        }
        // Dni do konca podľa kalendára v pásme firmy: 0 = skúška končí dnes.
        $tz   = new \DateTimeZone(in_array($t->timezone, \DateTimeZone::listIdentifiers(), true)
            ? $t->timezone : $this->app->config()->timezone());
        $day  = static fn (int $ts): \DateTimeImmutable => (new \DateTimeImmutable('@' . $ts))->setTimezone($tz)
            ->setTime(0, 0);
        $left = (int) $day($now)->diff($day($end))->days;
        $hit  = null;
        foreach ($this->app->config()->trialWarnDays() as $d) {
            if ($left <= $d) {
                $hit = $d;
            }
        }
        if (null === $hit || $t->noticed('trial-' . $hit)) {
            return '';
        }
        if (!$dryRun) {
            $this->mailer->trialWarning($t, $hit, $end, $admin);
            $keys = [];
            foreach ($this->app->config()->trialWarnDays() as $d) {
                if ($d >= $hit) {
                    $keys[] = 'trial-' . $d;
                }
            }
            $this->app->registry()->update($t->slug, ['notices' => array_merge($t->notices, $keys)]);
        }
        return 'send the trial warning (' . $hit . ' day(s))';
    }
}
