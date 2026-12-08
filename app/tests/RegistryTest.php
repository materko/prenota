<?php

/**
 * - Test registra firiem (Registry) nad SQLite v pamäti aj nad MySQL (premenné PRENOTA_TEST_MYSQL_*).
 * - Stav, skúšobná doba (trial_ends_at), plán, paid_until, created_at a filter podľa stavu.
 * - Zmena stavu trial → active mení len riadok registra.
 */

declare(strict_types=1);

namespace Prenota\App\Tests;

use PHPUnit\Framework\TestCase;
use Prenota\App\Registry;
use Prenota\App\Tenant;
use Prenota\Core\Storage\PdoConnection;
use Prenota\Core\Support\FixedClock;

final class RegistryTest extends TestCase
{
    /**
     * @return array<string,array{0:string}>
     */
    public static function databases(): array
    {
        return ['sqlite' => ['sqlite'], 'mysql' => ['mysql']];
    }

    private function registry(string $driver, FixedClock $clock): Registry
    {
        if ('sqlite' === $driver) {
            $db = PdoConnection::sqlite(':memory:', 'prenota_');
        } else {
            $dsn = (string) getenv('PRENOTA_TEST_MYSQL_DSN');
            if ('' === $dsn) {
                self::markTestSkipped('MySQL: PRENOTA_TEST_MYSQL_DSN is not set.');
            }
            $prefix = (string) (getenv('PRENOTA_TEST_MYSQL_PREFIX') ?: 't_') . 'reg_';
            $db     = PdoConnection::mysql(
                $dsn,
                (string) getenv('PRENOTA_TEST_MYSQL_USER'),
                (string) getenv('PRENOTA_TEST_MYSQL_PASSWORD'),
                $prefix
            );
            $db->execute('DROP TABLE IF EXISTS `' . $prefix . 'tenants`');
        }
        $reg = new Registry($db, $clock);
        $reg->install('mysql' === $driver ? 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' : '');
        $reg->install();
        return $reg;
    }

    /**
     * @dataProvider databases
     */
    public function testCreateStatusesAndDates(string $driver): void
    {
        $clock = FixedClock::at('2027-03-10 14:00:00', 'UTC');
        $reg   = $this->registry($driver, $clock);
        $a     = $reg->create('salon-a', 'Salón A', 'Owner@A.test');
        self::assertSame(Tenant::ACTIVE, $a->status, 'predvolený stav pre príkaz je active');
        self::assertNull($a->trialEndsAt);
        self::assertNull($a->paidUntil);
        self::assertSame('2027-03-10 14:00:00', $a->createdAt);
        self::assertSame('owner@a.test', $a->ownerEmail);

        $clock->advance(3600);
        $b = $reg->create('salon-b', 'Salón B', 'b@b.test', Tenant::TRIAL, 30, 'basic', 'cs_CZ', 'Europe/Prague');
        self::assertSame(Tenant::TRIAL, $b->status);
        self::assertSame('2027-04-09 15:00:00', $b->trialEndsAt, '30 dní od vytvorenia');
        $c = $reg->create('salon-c', 'Salón C', 'c@c.test', Tenant::TRIAL, 7);
        self::assertSame('2027-03-17 15:00:00', $c->trialEndsAt);

        $got = $reg->get('salon-b');
        self::assertNotNull($got);
        self::assertSame(['basic', 'cs_CZ', 'Europe/Prague', '2027-03-10 15:00:00'], [
            $got->plan, $got->locale, $got->timezone, $got->createdAt,
        ]);
        self::assertNull($reg->get('missing'));
        self::assertNull($reg->get('../etc'));

        $slugs = static fn (array $list): array => array_map(static fn (Tenant $t): string => $t->slug, $list);
        self::assertSame(['salon-a', 'salon-b', 'salon-c'], $slugs($reg->all()));
        self::assertSame(['salon-b', 'salon-c'], $slugs($reg->all('trial')));
        self::assertSame([], $reg->all(Tenant::SUSPENDED));

        $clock->advance(86400);
        $paid = $reg->setStatus('salon-b', Tenant::ACTIVE, '2027-05-11 00:00:00', 'pro');
        self::assertSame(Tenant::ACTIVE, $paid->status);
        self::assertSame('2027-05-11 00:00:00', $paid->paidUntil);
        self::assertSame('pro', $paid->plan);
        self::assertSame('2027-04-09 15:00:00', $paid->trialEndsAt, 'koniec skúšobnej doby ostáva v histórii');
        self::assertSame('2027-03-11 15:00:00', $paid->updatedAt);
        self::assertSame('2027-03-10 15:00:00', $paid->createdAt);
        foreach ([Tenant::PAST_DUE, Tenant::EXPIRED, Tenant::SUSPENDED] as $status) {
            self::assertSame($status, $reg->setStatus('salon-c', $status)->status);
        }

        $reg->remove('salon-c');
        self::assertNull($reg->get('salon-c'));
    }

    /**
     * @dataProvider databases
     */
    public function testRejectsBadInput(string $driver): void
    {
        $reg = $this->registry($driver, FixedClock::at('2027-03-10 14:00:00', 'UTC'));
        $reg->create('salon', 'Salón', 'a@a.test');
        $bad = [
            ['salon', 'Duplicate', 'a@a.test', Tenant::ACTIVE, 30],
            ['../x', 'Path', 'a@a.test', Tenant::ACTIVE, 30],
            ['Salon', 'Upper', 'a@a.test', Tenant::ACTIVE, 30],
            ['www', 'Reserved', 'a@a.test', Tenant::ACTIVE, 30],
            ['ok-slug', 'Status', 'a@a.test', 'free', 30],
            ['ok-slug', '', 'a@a.test', Tenant::ACTIVE, 30],
            ['ok-slug', 'Mail', 'not-mail', Tenant::ACTIVE, 30],
            ['ok-slug', 'Days', 'a@a.test', Tenant::TRIAL, 0],
        ];
        foreach ($bad as [$slug, $name, $mail, $status, $days]) {
            try {
                $reg->create($slug, $name, $mail, $status, $days);
                self::fail('chyba pre ' . $slug . ' ' . $name);
            } catch (\InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $reg->all('unknown');
    }
}
