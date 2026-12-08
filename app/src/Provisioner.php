<?php

/**
 * - Založenie firmy: záznam v registri, databáza firmy so schémou a účet vlastníka s rolou settings.
 * - Rovnaký postup použije príkaz tenant:create (F10a) aj verejná registrácia (F10b).
 * - Najprv sa overí slug, e-mail a heslo; existujúce údaje firmy bez záznamu v registri sa neprepíšu.
 * - Záznam v registri vznikne pred databázou (kľúč slug rezervuje skratku pri súbežnom zakladaní).
 * - Pri chybe sa záznam z registra odstráni a výnimka ide ďalej; údaje firmy ostanú na kontrolu.
 * - Stav (trial alebo active) určuje len záznam v registri; miesto údajov je pre oba stavy rovnaké.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Auth\Accounts;
use Prenota\Core\Kernel;

final class Provisioner
{
    public function __construct(private App $app)
    {
    }

    /**
     * Založí firmu a vráti jej záznam.
     *
     * @throws \InvalidArgumentException Pri zlých údajoch alebo existujúcej firme.
     * @throws \Prenota\Core\DomainError Pri krátkom hesle.
     */
    public function create(
        string $slug,
        string $name,
        string $ownerEmail,
        string $password,
        string $status = Tenant::ACTIVE,
        int $trialDays = Tenant::TRIAL_DAYS,
        string $plan = '',
        string $locale = '',
        string $timezone = ''
    ): Tenant {
        Slug::check($slug);
        if ('' === Accounts::normalize($ownerEmail)) {
            throw new \InvalidArgumentException('Invalid owner e-mail address.');
        }
        Accounts::checkPassword($password);
        if ('' !== $timezone && !in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            throw new \InvalidArgumentException('Unknown time zone.');
        }
        if ('' !== $locale && 1 !== preg_match('/^[a-z]{2,3}(_[A-Z]{2})?$/D', $locale)) {
            throw new \InvalidArgumentException('Invalid locale, e.g. sk_SK.');
        }
        $registry = $this->app->registry();
        if (null === $registry->get($slug) && $this->app->storage()->hasData($slug)) {
            throw new \InvalidArgumentException('Data of "' . $slug . '" already exist without a registry entry.');
        }
        $tenant = $registry->create($slug, $name, $ownerEmail, $status, $trialDays, $plan, $locale, $timezone);
        try {
            $tk = TenantKernel::open($this->app, $tenant);
            $tk->kernel->get(Accounts::class)->create($tenant->ownerEmail, $password, Accounts::SETTINGS, $name);
        } catch (\Throwable $e) {
            $registry->remove($slug);
            throw $e;
        } finally {
            Kernel::reset();
        }
        return $tenant;
    }
}
