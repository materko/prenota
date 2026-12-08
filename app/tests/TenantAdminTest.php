<?php

/**
 * - Test zmien stavu firmy správcom platformy (TenantAdmin): aktivácia, predĺženie skúšky, pozastavenie a obnovenie.
 * - Test plánu zmazania s potvrdením slugom a záznamu akcií (Audit) bez hesiel a tokenov.
 * - Test stĺpcov registra z F10b (status_since, delete_at, notices) a ich doplnenia do tabuľky z F10a.
 */

declare(strict_types=1);

namespace Prenota\App\Tests;

use PHPUnit\Framework\TestCase;
use Prenota\App\App;
use Prenota\App\Registry;
use Prenota\App\Tenant;
use Prenota\App\TenantAdmin;
use Prenota\Core\Storage\PdoConnection;
use Prenota\Core\Support\FixedClock;

final class TenantAdminTest extends TestCase
{
    private App $app;

    private FixedClock $clock;

    protected function setUp(): void
    {
        $this->clock = FixedClock::at('2027-03-10 10:00:00', 'UTC');
        $this->app   = TestApp::sqlite($this->clock);
    }

    protected function tearDown(): void
    {
        TestApp::remove(dirname($this->app->config()->dataDir()));
    }

    public function testStatusActions(): void
    {
        $reg   = $this->app->registry();
        $admin = new TenantAdmin($this->app, 'cli');
        $reg->create('salon', 'Salón', 's@x.test', Tenant::TRIAL, 30);
        $reg->update('salon', ['notices' => ['trial-7']]);

        $t = $admin->extendTrial('salon', 10);
        self::assertSame(['trial', '2027-04-19 10:00:00', []], [$t->status, $t->trialEndsAt, $t->notices]);
        $this->clock->advance(60 * 86400);
        self::assertSame('2027-05-19 10:00:00', $admin->extendTrial('salon', 10)->trialEndsAt, 'od dnes po konci');

        $reg->update('salon', ['status' => Tenant::EXPIRED, 'delete_at' => '2027-07-01 00:00:00']);
        $t = $admin->activate('salon', '2027-06-30', 'basic');
        $got = [$t->status, $t->paidUntil, $t->plan, $t->deleteAt];
        self::assertSame(['active', '2027-06-30 23:59:59', 'basic', null], $got);
        self::assertSame('2027-05-09 10:00:00', $t->statusSince);
        foreach (['2027-02-30', '30.6.2027', '2027-01-01'] as $bad) {
            try {
                $admin->activate('salon', $bad);
                self::fail($bad);
            } catch (\InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }

        self::assertSame(Tenant::SUSPENDED, $admin->suspend('salon')->status);
        self::assertSame(Tenant::ACTIVE, $admin->resume('salon')->status, 'zaplatené do budúcnosti');
        try {
            $admin->resume('salon');
            self::fail('nie je pozastavená');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('not suspended', $e->getMessage());
        }

        try {
            $admin->scheduleDelete('salon', 'salo');
            self::fail('bez potvrdenia');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('Confirm', $e->getMessage());
        }
        $t = $admin->scheduleDelete('salon', 'salon');
        self::assertSame([Tenant::SUSPENDED, '2027-05-10 10:00:00'], [$t->status, $t->deleteAt], 'o 24 hodín');
        $this->clock->advance(90 * 86400);
        $t = $admin->resume('salon');
        self::assertSame(Tenant::EXPIRED, $t->status, 'po paid_until bez platby');
        self::assertSame('2027-10-06 10:00:00', $t->deleteAt, 'nový plán zmazania po lehote');

        $actions = array_map(
            static fn (array $r): string => $r['actor'] . ':' . $r['action'] . ':' . $r['tenant'],
            $this->app->audit()->tail()
        );
        self::assertSame([
            'cli:extend-trial:salon', 'cli:extend-trial:salon', 'cli:activate:salon', 'cli:suspend:salon',
            'cli:resume:salon', 'cli:schedule-delete:salon', 'cli:resume:salon',
        ], $actions);
        $this->expectException(\InvalidArgumentException::class);
        $admin->suspend('missing');
    }

    public function testRegistryUpgradeAndUpdate(): void
    {
        $db = PdoConnection::sqlite(':memory:', 'prenota_');
        // Tabuľka registra z F10a bez nových stĺpcov.
        $db->execute('CREATE TABLE prenota_tenants (slug VARCHAR(31) NOT NULL PRIMARY KEY, name VARCHAR(190) NOT NULL,
            owner_email VARCHAR(190) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT \'active\', plan VARCHAR(40) NOT NULL
            DEFAULT \'\', locale VARCHAR(20) NOT NULL DEFAULT \'\', timezone VARCHAR(64) NOT NULL DEFAULT \'\',
            trial_ends_at DATETIME NULL, paid_until DATETIME NULL, created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL)');
        $db->insert('tenants', ['slug' => 'old', 'name' => 'Old', 'owner_email' => 'o@x.test', 'status' => 'trial',
            'trial_ends_at' => '2027-03-01 00:00:00', 'created_at' => '2027-01-01 00:00:00',
            'updated_at' => '2027-01-01 00:00:00']);
        $reg = new Registry($db, $this->clock);
        $reg->install();
        $old = $reg->get('old');
        self::assertNotNull($old);
        self::assertSame([null, null, []], [$old->statusSince, $old->deleteAt, $old->notices]);
        $t = $reg->update('old', ['status' => Tenant::EXPIRED, 'notices' => ['a', 'b', 'a', '']]);
        self::assertSame(['a', 'b'], $t->notices);
        self::assertSame('2027-03-10 10:00:00', $t->statusSince);
        foreach ([['slug' => 'x'], ['paid_until' => 'tomorrow'], ['status' => 'free'], ['plan' => ['x']]] as $bad) {
            try {
                $reg->update('old', $bad);
                self::fail((string) json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }
}
