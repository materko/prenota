<?php

/**
 * - Firma (tenant) z registra inštalácie: skratka, meno, e-mail vlastníka, stav predplatného a dátumy.
 * - Stavy: trial (skúšobných 30 dní), active, past_due, expired a suspended.
 * - Stav nemení miesto údajov: firma v skúšobnej dobe aj platiaca firma majú údaje na tom istom mieste.
 * - Dátumy sú v UTC v tvare Y-m-d H:i:s; null = nenastavené.
 * - status_since je čas poslednej zmeny stavu, delete_at čas plánovaného zmazania údajov firmy.
 * - notices sú kľúče už poslaných upozornení vlastníkovi (napr. trial-7, delete-warn).
 */

declare(strict_types=1);

namespace Prenota\App;

final class Tenant
{
    public const TRIAL     = 'trial';
    public const ACTIVE    = 'active';
    public const PAST_DUE  = 'past_due';
    public const EXPIRED   = 'expired';
    public const SUSPENDED = 'suspended';

    public const STATUSES = [self::TRIAL, self::ACTIVE, self::PAST_DUE, self::EXPIRED, self::SUSPENDED];

    /**
     * Predvolená dĺžka skúšobnej doby v dňoch.
     */
    public const TRIAL_DAYS = 30;

    /**
     * @param list<string> $notices
     */
    public function __construct(
        public string $slug,
        public string $name,
        public string $ownerEmail,
        public string $status,
        public string $plan,
        public string $locale,
        public string $timezone,
        public ?string $trialEndsAt,
        public ?string $paidUntil,
        public string $createdAt,
        public string $updatedAt,
        public ?string $statusSince = null,
        public ?string $deleteAt = null,
        public array $notices = []
    ) {
    }

    /**
     * Či už vlastník dostal upozornenie s kľúčom.
     */
    public function noticed(string $key): bool
    {
        return in_array($key, $this->notices, true);
    }

    /**
     * Čas v sekundách z dátumu registra (UTC), alebo null.
     */
    public static function ts(?string $utc): ?int
    {
        if (null === $utc || '' === $utc) {
            return null;
        }
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $utc, new \DateTimeZone('UTC'));
        return false === $dt ? null : $dt->getTimestamp();
    }

    /**
     * Dátum registra (UTC) z času v sekundách.
     */
    public static function utc(int $ts): string
    {
        return gmdate('Y-m-d H:i:s', $ts);
    }

    /**
     * Firma z riadka registra.
     *
     * @param array<string,mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $date = static fn (mixed $v): ?string => null === $v || '' === $v ? null : (string) $v;
        return new self(
            (string) $row['slug'],
            (string) $row['name'],
            (string) $row['owner_email'],
            (string) $row['status'],
            (string) ($row['plan'] ?? ''),
            (string) ($row['locale'] ?? ''),
            (string) ($row['timezone'] ?? ''),
            $date($row['trial_ends_at'] ?? null),
            $date($row['paid_until'] ?? null),
            (string) $row['created_at'],
            (string) $row['updated_at'],
            $date($row['status_since'] ?? null),
            $date($row['delete_at'] ?? null),
            array_values(array_filter(explode(',', (string) ($row['notices'] ?? ''))))
        );
    }
}
