<?php

/**
 * - Test pravidiel stavu firmy (TenantPolicy): platný stav podľa dátumov, zápis, prihlásenie, noindex a limit e-mailov.
 * - Test chýb REST (402 rzv_tenant_expired, 403 rzv_tenant_suspended), pruhu administrácie a lehoty past_due.
 * - Test MailGuard: denný limit e-mailov skúšobnej doby, zákaz e-mailov firmy bez zápisu a výnimka system().
 */

declare(strict_types=1);

namespace Prenota\App\Tests;

use PHPUnit\Framework\TestCase;
use Prenota\App\Config;
use Prenota\App\MailGuard;
use Prenota\App\Tenant;
use Prenota\App\TenantPolicy;
use Prenota\Core\Support\ArrayOptions;
use Prenota\Core\Support\FixedClock;

final class TenantPolicyTest extends TestCase
{
    private const NOW = '2027-03-10 12:00:00';

    /**
     * @param array<string,mixed> $row
     */
    private static function tenant(array $row): Tenant
    {
        return Tenant::fromRow($row + [
            'slug'        => 'salon',
            'name'        => 'Salón',
            'owner_email' => 'o@x.test',
            'status'      => Tenant::ACTIVE,
            'created_at'  => '2027-01-01 00:00:00',
            'updated_at'  => '2027-01-01 00:00:00',
            'timezone'    => 'Europe/Bratislava',
        ]);
    }

    /**
     * @param array<string,mixed> $over
     */
    private static function policy(FixedClock $clock, array $over = []): TenantPolicy
    {
        return new TenantPolicy(new Config(TestApp::values(sys_get_temp_dir(), $over)), $clock);
    }

    public function testEffectiveStatus(): void
    {
        $clock = FixedClock::at(self::NOW, 'UTC');
        $p     = self::policy($clock);
        $trial = self::tenant(['status' => Tenant::TRIAL, 'trial_ends_at' => '2027-03-11 12:00:00']);
        self::assertSame([Tenant::TRIAL, (int) strtotime('2027-01-01 00:00:00 UTC')], $p->effective($trial));
        $ended = self::tenant(['status' => Tenant::TRIAL, 'trial_ends_at' => '2027-03-10 11:00:00']);
        self::assertSame([Tenant::EXPIRED, (int) strtotime('2027-03-10 11:00:00 UTC')], $p->effective($ended));
        self::assertSame(Tenant::ACTIVE, $p->status(self::tenant([])));
        self::assertSame(Tenant::ACTIVE, $p->status(self::tenant(['paid_until' => '2027-03-31 23:59:59'])));
        $over = self::tenant(['paid_until' => '2027-03-01 00:00:00']);
        self::assertSame([Tenant::PAST_DUE, (int) strtotime('2027-03-01 00:00:00 UTC')], $p->effective($over));
        $late = self::tenant(['status' => Tenant::PAST_DUE, 'paid_until' => '2027-02-20 00:00:00']);
        self::assertSame(Tenant::EXPIRED, $p->status($late), 'po 14 dňoch lehoty');
        self::assertSame(Tenant::PAST_DUE, self::policy($clock, ['lifecycle' => ['past_due_grace_days' => 30]])
            ->status($late), 'lehota z konfigurácie');
        $since = self::tenant(['status' => Tenant::PAST_DUE, 'status_since' => '2027-03-05 00:00:00']);
        self::assertSame(Tenant::PAST_DUE, $p->status($since), 'bez paid_until platí status_since');
        self::assertSame(Tenant::SUSPENDED, $p->status(self::tenant(['status' => Tenant::SUSPENDED])));
        self::assertSame(Tenant::EXPIRED, $p->status(self::tenant(['status' => Tenant::EXPIRED])));
    }

    public function testCapabilities(): void
    {
        $p    = self::policy(FixedClock::at(self::NOW, 'UTC'));
        $rows = [
            // stav => [zápis, prihlásenie, noindex, limit e-mailov]
            Tenant::TRIAL     => [true, true, true, 50],
            Tenant::ACTIVE    => [true, true, false, 0],
            Tenant::PAST_DUE  => [true, true, false, 0],
            Tenant::EXPIRED   => [false, true, true, -1],
            Tenant::SUSPENDED => [false, false, true, -1],
        ];
        foreach ($rows as $status => [$write, $login, $noindex, $limit]) {
            $t = self::tenant([
                'status'        => $status,
                'trial_ends_at' => '2027-04-01 00:00:00',
                'status_since'  => '2027-03-09 00:00:00',
            ]);
            self::assertSame($write, $p->writable($t), $status);
            self::assertSame($login, $p->loginAllowed($t), $status);
            self::assertSame($noindex, $p->noindex($t), $status);
            self::assertSame($limit, $p->mailLimit($t), $status);
            self::assertNull($p->restError($t, 'GET'), 'čítanie ide vždy');
        }
        $expired = $p->restError(self::tenant(['status' => Tenant::EXPIRED]), 'POST');
        self::assertSame(['rzv_tenant_expired', 402], [$expired['code'] ?? '', $expired['status'] ?? 0]);
        $susp = $p->restError(self::tenant(['status' => Tenant::SUSPENDED]), 'delete');
        self::assertSame(['rzv_tenant_suspended', 403], [$susp['code'] ?? '', $susp['status'] ?? 0]);
        self::assertNull($p->restError(self::tenant([]), 'POST'));
        $limit = self::policy(FixedClock::at(self::NOW, 'UTC'), ['lifecycle' => ['trial_mail_limit' => 5]]);
        self::assertSame(5, $limit->mailLimit(self::tenant(['status' => Tenant::TRIAL])));
    }

    public function testBanner(): void
    {
        $p     = self::policy(FixedClock::at(self::NOW, 'UTC'), ['platform' => ['pay_url' => 'https://pay.test/x']]);
        $trial = $p->banner(self::tenant(['status' => Tenant::TRIAL, 'trial_ends_at' => '2027-04-09 10:00:00']));
        self::assertNotNull($trial);
        self::assertSame(['info', 'Trial until 4/9/2027'], [$trial['level'], $trial['text']]);
        self::assertNull($p->banner(self::tenant([])));
        $due = $p->banner(self::tenant(['status' => Tenant::PAST_DUE, 'paid_until' => '2027-03-05 00:00:00']));
        self::assertStringContainsString('read-only on 3/19/2027', $due['text'] ?? '');
        self::assertSame('https://pay.test/x', $due['pay'] ?? '');
        $exp = $p->banner(self::tenant(['status' => Tenant::EXPIRED, 'delete_at' => '2027-05-01 00:00:00']));
        self::assertNotNull($exp);
        self::assertSame('error', $exp['level']);
        self::assertStringContainsString('deleted on 5/1/2027', $exp['text']);
        self::assertSame('', $p->banner(self::tenant(['status' => Tenant::SUSPENDED]))['pay'] ?? 'x');
    }

    public function testMailGuard(): void
    {
        $clock = FixedClock::at(self::NOW, 'UTC');
        $p     = self::policy($clock, ['lifecycle' => ['trial_mail_limit' => 2]]);
        $opts  = new ArrayOptions();
        $fake  = new FakeTransport();
        $logs  = [];
        $log   = static function (string $m) use (&$logs): void {
            $logs[] = $m;
        };
        $log   = \Closure::fromCallable($log);
        $trial = new MailGuard($fake, self::tenant(['status' => Tenant::TRIAL]), $p, $opts, $log);
        self::assertTrue($trial->send('a@x.test', 's', 'b'));
        self::assertTrue($trial->send('b@x.test', 's', 'b'));
        self::assertFalse($trial->send('c@x.test', 's', 'b'), 'tretí e-mail dňa nad limit');
        $inSystem = static fn (): bool => $trial->send('d@x.test', 's', 'b');
        self::assertFalse($trial->system($inSystem), 'limit aj v system');
        self::assertCount(2, $fake->sent);
        self::assertStringContainsString('daily mail limit', $logs[0] ?? '');
        self::assertStringNotContainsString('c@x.test', implode(' ', $logs), 'log bez adries');
        $clock->advance(86400);
        self::assertTrue($trial->send('e@x.test', 's', 'b'), 'nový deň');

        $expired = new MailGuard($fake, self::tenant(['status' => Tenant::EXPIRED]), $p, $opts, $log);
        self::assertFalse($expired->send('f@x.test', 's', 'b'));
        self::assertTrue($expired->system(static fn (): bool => $expired->send('owner@x.test', 'reset', 'b')));
        self::assertFalse($expired->send('g@x.test', 's', 'b'), 'system platí len počas volania');
        $active = new MailGuard($fake, self::tenant([]), $p, $opts, $log);
        for ($i = 0; $i < 5; $i++) {
            self::assertTrue($active->send('h@x.test', 's', 'b'), 'platiaca firma bez limitu');
        }
        $first = array_slice(array_column($fake->sent, 'to'), 0, 4);
        self::assertSame(['a@x.test', 'b@x.test', 'e@x.test', 'owner@x.test'], $first);
    }
}
