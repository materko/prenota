<?php

/**
 * - Test údržby stavov (Lifecycle) nad SQLite s pevným časom: upozornenia 7, 1 a 0 dní pred koncom skúšky, každé raz.
 * - Test prechodu trial → expired s dátumom zmazania, upozornenia pred zmazaním a zmazania len jednej firmy.
 * - Test režimu dryRun (nič nezmení), prechodu active → past_due → expired a čistenia čakajúcich registrácií.
 */

declare(strict_types=1);

namespace Prenota\App\Tests;

use PHPUnit\Framework\TestCase;
use Prenota\App\App;
use Prenota\App\Lifecycle;
use Prenota\App\PlatformMailer;
use Prenota\App\Provisioner;
use Prenota\App\Tenant;
use Prenota\Core\Support\FixedClock;

final class LifecycleTest extends TestCase
{
    private App $app;

    private FixedClock $clock;

    private FakeTransport $mail;

    private Lifecycle $life;

    protected function setUp(): void
    {
        $this->clock = FixedClock::at('2027-03-10 10:00:00', 'UTC');
        $this->app   = TestApp::sqlite($this->clock);
        $this->mail  = new FakeTransport();
        $this->life  = new Lifecycle($this->app, new PlatformMailer($this->app->config(), $this->mail));
    }

    protected function tearDown(): void
    {
        TestApp::remove(dirname($this->app->config()->dataDir()));
    }

    /**
     * Predmety nových e-mailov od posledného volania.
     *
     * @return list<string>
     */
    private function subjects(): array
    {
        $out              = array_column($this->mail->sent, 'subject');
        $this->mail->sent = [];
        return $out;
    }

    private function moveTo(string $utc): void
    {
        $this->clock->advance((int) strtotime($utc . ' UTC') - $this->clock->now());
    }

    private function tenant(string $slug): Tenant
    {
        $t = $this->app->registry()->get($slug);
        self::assertNotNull($t, $slug);
        return $t;
    }

    public function testTrialWarningsExpiryAndDeletion(): void
    {
        $prov = new Provisioner($this->app);
        $prov->create('acme', 'Acme', 'owner@acme.test', 'acme password 1', Tenant::TRIAL, 30);
        $prov->create('acme-rzv', 'Acme R', 'owner@r.test', 'acme password 2', Tenant::ACTIVE);
        $dirA = $this->app->storage()->tenantDir('acme');
        self::assertFileExists($dirA . '/prenota.sqlite');
        self::assertSame('2027-04-09 10:00:00', $this->tenant('acme')->trialEndsAt);

        self::assertSame([], $this->life->run());
        $this->moveTo('2027-04-01 10:00:00');
        self::assertSame([], $this->life->run(), '8 dní pred koncom ešte nič');
        $this->moveTo('2027-04-02 08:00:00');
        self::assertSame(['acme: send the trial warning (7 day(s))'], $this->life->run());
        self::assertSame(['The trial of Acme ends soon'], $this->subjects());
        self::assertSame('owner@acme.test', $this->tenant('acme')->ownerEmail);
        self::assertSame([], $this->life->run(), 'upozornenie ide raz');
        $this->moveTo('2027-04-08 20:00:00');
        $this->life->run();
        self::assertSame(['The trial of Acme ends soon'], $this->subjects(), '1 deň pred koncom');
        $this->moveTo('2027-04-09 07:00:00');
        $this->life->run();
        self::assertSame(['The trial of Acme ends today'], $this->subjects());
        self::assertSame(['trial-7', 'trial-1', 'trial-0'], $this->tenant('acme')->notices);

        $this->moveTo('2027-04-09 10:30:00');
        $dry = $this->life->run(true);
        self::assertSame(['acme: would change status trial -> expired'], $dry);
        self::assertSame(Tenant::TRIAL, $this->tenant('acme')->status, 'dryRun nič nezmení');
        self::assertSame([], $this->subjects());
        self::assertSame(['acme: change status trial -> expired'], $this->life->run());
        $acme = $this->tenant('acme');
        self::assertSame(Tenant::EXPIRED, $acme->status);
        self::assertSame('2027-04-09 10:00:00', $acme->statusSince);
        self::assertSame('2027-06-08 10:00:00', $acme->deleteAt, '60 dní po konci skúšky');
        self::assertStringContainsString('deleted on 6/8/2027', $this->mail->sent[0]['body'] ?? '');
        self::assertSame(['Acme: the account is read-only'], $this->subjects());

        $this->moveTo('2027-06-01 09:00:00');
        self::assertSame([], $this->life->run(), '7 dní a viac pred zmazaním nič');
        $this->moveTo('2027-06-01 11:00:00');
        self::assertSame(['acme: send the deletion warning'], $this->life->run());
        self::assertSame(['Acme: the data will be deleted soon'], $this->subjects());
        self::assertSame([], $this->life->run());

        $this->moveTo('2027-06-08 10:01:00');
        self::assertSame(['acme: would delete data: 0 table(s), directory tenants/acme'], $this->life->run(true));
        self::assertFileExists($dirA . '/prenota.sqlite', 'dryRun nezmaže');
        self::assertSame(['acme: delete data: 0 table(s), directory tenants/acme'], $this->life->run());
        self::assertNull($this->app->registry()->get('acme'));
        self::assertDirectoryDoesNotExist($dirA);
        self::assertFileExists($this->app->storage()->tenantDir('acme-rzv') . '/prenota.sqlite', 'iná firma ostane');
        self::assertSame(Tenant::ACTIVE, $this->tenant('acme-rzv')->status);
        $audit = array_column($this->app->audit()->tail(), 'action');
        self::assertSame(['status', 'delete'], $audit);
    }

    public function testPastDueAndLateCronAndPurge(): void
    {
        $reg = $this->app->registry();
        $reg->create('paid', 'Paid', 'p@x.test');
        $reg->update('paid', ['paid_until' => '2027-03-20 23:59:59']);
        $this->moveTo('2027-03-21 10:00:00');
        self::assertSame(['paid: change status active -> past_due'], $this->life->run());
        self::assertSame('2027-03-20 23:59:59', $this->tenant('paid')->statusSince);
        self::assertSame([], $this->subjects());
        $this->moveTo('2027-04-04 00:00:00');
        self::assertSame(['paid: change status past_due -> expired'], $this->life->run(), '14 dní po paid_until');
        self::assertSame('2027-06-02 23:59:59', $this->tenant('paid')->deleteAt);
        self::assertSame(['Paid: the account is read-only'], $this->subjects());

        // Firma so skúškou dávno po konci: zmazanie najskôr po lehote upozornenia.
        $reg->create('old', 'Old', 'o@x.test', Tenant::TRIAL, 1);
        $this->moveTo('2027-12-01 00:00:00');
        $this->life->run();
        self::assertSame('2027-12-08 00:00:00', $this->tenant('old')->deleteAt);
        self::assertNotNull($reg->get('old'));

        $signups = $this->app->signups();
        $signups->start('new-salon', 'New', 'Owner', 'n@x.test', password_hash('x', PASSWORD_DEFAULT));
        self::assertNotContains('purged 1 pending signup(s)', $this->life->run());
        $this->clock->advance(24 * 3600 + 1);
        self::assertSame(['would purge 1 pending signup(s)'], array_values(array_filter(
            $this->life->run(true),
            static fn (string $l): bool => str_contains($l, 'signup')
        )));
        self::assertContains('purged 1 pending signup(s)', $this->life->run());
    }
}
