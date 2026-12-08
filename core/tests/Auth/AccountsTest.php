<?php

/**
 * - Test účtov samostatnej app (Auth\Accounts) nad SQLite aj MySQL: vytvorenie, prihlásenie, roly a obnova hesla.
 * - Test tabuliek app (Schema::app, Migrator::app) a volieb v databáze (Support\DbOptions).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Auth;

use Prenota\Core\Auth\Accounts;
use Prenota\Core\DomainError;
use Prenota\Core\Port\Connection;
use Prenota\Core\Storage\Migrator;
use Prenota\Core\Storage\Schema;
use Prenota\Core\Support\DbOptions;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\TestKernel;

final class AccountsTest extends DomainTestCase
{
    /**
     * Jadro s tabuľkami jadra aj app (prázdne).
     */
    private function app(string $driver): TestKernel
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        $t->kernel->get(Migrator::class)->apply(Schema::app($db->table(''), $this->charset($db)));
        self::assertSame([], $t->kernel->get(Migrator::class)->errors());
        if ('mysql' === $db->dialect()->name()) {
            foreach (['app_users', 'app_options'] as $table) {
                $db->execute('TRUNCATE TABLE `' . $db->table($table) . '`');
            }
        }
        return $t;
    }

    private function charset(Connection $db): string
    {
        return 'mysql' === $db->dialect()->name() ? 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' : '';
    }

    public function testAppTablesAreNotInCoreSchema(): void
    {
        $core = Schema::tables();
        self::assertNotContains('app_users', $core);
        self::assertNotContains('app_options', $core);
        $all = implode("\n", Schema::app('p_'));
        self::assertStringContainsString('CREATE TABLE p_app_users (', $all);
        self::assertStringContainsString('CREATE TABLE p_app_options (', $all);
    }

    /**
     * @dataProvider databases
     */
    public function testMigratorAppIsRepeatableAndStoresVersion(string $driver): void
    {
        $t  = $this->app($driver);
        $db = $t->kernel->db();
        $m  = $t->kernel->get(Migrator::class);
        $again = $m->apply(Schema::app($db->table(''), $this->charset($db)));
        // MariaDB ukáže bigint(20): Migrator ako dbDelta znova zapíše len typ ID (F7), nič iné.
        $idType = 'CHANGE COLUMN `id` id BIGINT';
        $again  = array_filter($again, static fn (string $sql): bool => !str_contains($sql, $idType));
        self::assertSame([], array_values($again), 'druhý beh nič nemení');
        self::assertTrue($m->app($this->charset($db)));
        self::assertSame(Migrator::APP_VERSION, $t->kernel->options()->get(Migrator::APP_OPTION));
        self::assertStringNotContainsString('app_users', implode("\n", Schema::mysql('p_')), 'schema() ich nepozná');
    }

    /**
     * @dataProvider databases
     */
    public function testDbOptions(string $driver): void
    {
        $db = $this->app($driver)->kernel->db();
        $a  = new DbOptions($db);
        self::assertSame('x', $a->get('missing', 'x'));
        $a->set('rzv_db_version', 7);
        $a->set('list', ['a' => [1, 2], 'ž' => 'ľ']);
        $a->set('empty', null);
        self::assertSame(7, $a->get('rzv_db_version'));
        self::assertNull($a->get('empty', 'd'), 'uložené null nie je chýbajúci kľúč');
        $b = new DbOptions($db);
        self::assertSame(['a' => [1, 2], 'ž' => 'ľ'], $b->get('list'));
        $a->set('rzv_db_version', 8);
        self::assertSame(7, $b->get('rzv_db_version'), 'get() drží načítané hodnoty');
        $b->refresh();
        self::assertSame(8, $b->get('rzv_db_version'), 'po refresh() znova z databázy');
        $b->set('rzv_db_version', 9);
        self::assertSame(9, $b->get('rzv_db_version'));
        self::assertSame(1, (int) $db->value('SELECT COUNT(*) FROM ' . $db->table('app_options')
            . ' WHERE name = ?', ['rzv_db_version']));
    }

    public function testDbOptionsWithoutTable(): void
    {
        $t    = new TestKernel();
        $opts = new DbOptions($t->kernel->db());
        self::assertSame('d', $opts->get('x', 'd'), 'chýbajúca tabuľka = prázdne voľby');
        $t->kernel->get(Migrator::class)->apply(Schema::app('rzv_'));
        $opts->set('x', 1);
        self::assertSame(1, $opts->get('x'), 'prázdny výsledok sa nezapamätal');
    }

    /**
     * @dataProvider databases
     */
    public function testCreateVerifyAndRoles(string $driver): void
    {
        $t   = $this->app($driver);
        $acc = $t->kernel->get(Accounts::class);
        $id  = $acc->create(' Owner@Example.TEST ', 'correct horse 1', Accounts::SETTINGS, 'Owner');
        self::assertGreaterThan(0, $id);
        $row = $acc->find($id);
        self::assertNotNull($row);
        self::assertSame('owner@example.test', $row['email']);
        self::assertNotSame('correct horse 1', $row['password_hash']);
        self::assertTrue(password_verify('correct horse 1', (string) $row['password_hash']));
        self::assertNull($acc->verify('owner@example.test', 'wrong password'));
        self::assertNull($acc->verify('nobody@example.test', 'correct horse 1'));
        $ok = $acc->verify('OWNER@example.test', 'correct horse 1');
        self::assertNotNull($ok);
        self::assertNotNull($acc->find($id)['last_login_at'] ?? null);
        $actor = $acc->actor($ok);
        self::assertTrue($actor->isManager());
        self::assertTrue($actor->settings());
        self::assertSame($id, $actor->userId());

        $mid = $acc->create('manager@example.test', 'manager pass 1', Accounts::MANAGER);
        $m   = $acc->actor($acc->find($mid));
        self::assertTrue($m->isManager());
        self::assertFalse($m->settings());

        $wid = $acc->create('worker@example.test', 'worker pass 12', Accounts::WORKER, 'Anna');
        self::assertFalse($acc->actor($acc->find($wid))->calendar(), 'bez prepojenia s pracovníkom je hosť');
        $worker = $t->kernel->db()->insert('workers', ['name' => 'Anna', 'active' => 1, 'user_id' => $wid]);
        $w      = $acc->actor($acc->find($wid));
        self::assertTrue($w->isWorker());
        self::assertSame($worker, $w->workerId());
        self::assertSame($wid, $w->userId());
        self::assertFalse($w->settings());

        $t->kernel->db()->update('app_users', ['active' => 0], ['id' => $wid]);
        self::assertNull($acc->verify('worker@example.test', 'worker pass 12'), 'vypnutý účet sa neprihlási');
        self::assertFalse($acc->actor($acc->find($wid))->calendar());
        self::assertFalse($acc->actor(null)->calendar());

        self::assertSame([$mid, $id, $wid], array_map(static fn (array $u): int => (int) $u['id'], $acc->all()));
        self::assertArrayNotHasKey('password_hash', $acc->all()[0]);
        self::assertSame('Owner (owner@example.test)', $acc->options()[$id]);
        self::assertSame('manager@example.test (manager@example.test)', $acc->options()[$mid]);
    }

    /**
     * @dataProvider databases
     */
    public function testCreateRejectsBadInput(string $driver): void
    {
        $acc = $this->app($driver)->kernel->get(Accounts::class);
        $acc->create('a@example.test', 'long enough 1', Accounts::MANAGER);
        foreach (
            [
                ['not-an-email', 'long enough 1', Accounts::MANAGER],
                ['b@example.test', 'long enough 1', 'admin'],
                ['A@example.test', 'long enough 1', Accounts::MANAGER],
            ] as [$email, $pass, $role]
        ) {
            try {
                $acc->create($email, $pass, $role);
                self::fail('chyba pre ' . $email . ' / ' . $role);
            } catch (\InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        try {
            $acc->create('c@example.test', 'short', Accounts::MANAGER);
            self::fail('krátke heslo');
        } catch (DomainError $e) {
            self::assertSame('rzv_password_short', $e->errorCode());
            self::assertSame(400, $e->status());
            self::assertStringContainsString('10', $e->getMessage());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testPasswordReset(string $driver): void
    {
        $t   = $this->app($driver);
        $acc = $t->kernel->get(Accounts::class);
        $id  = $acc->create('owner@example.test', 'old password 1', Accounts::SETTINGS);
        self::assertNull($acc->startReset('nobody@example.test'));
        $start = $acc->startReset('Owner@example.test');
        self::assertNotNull($start);
        [$uid, $token] = $start;
        self::assertSame($id, $uid);
        self::assertSame(64, strlen($token));
        self::assertSame(hash('sha256', $token), $acc->find($id)['reset_hash'] ?? '', 'v databáze je len hash');
        self::assertFalse($acc->checkReset($id, 'x' . substr($token, 1)));
        self::assertFalse($acc->checkReset($id + 1, $token));
        self::assertTrue($acc->checkReset($id, $token));
        try {
            $acc->finishReset($id, $token, 'short');
            self::fail('krátke heslo');
        } catch (DomainError $e) {
            self::assertSame('rzv_password_short', $e->errorCode());
        }
        self::assertTrue($acc->checkReset($id, $token), 'krátke heslo token nespotrebuje');
        self::assertTrue($acc->finishReset($id, $token, 'new password 1'));
        self::assertFalse($acc->finishReset($id, $token, 'other password'), 'token platí raz');
        self::assertNull($acc->verify('owner@example.test', 'old password 1'));
        self::assertNotNull($acc->verify('owner@example.test', 'new password 1'));

        [, $late] = $acc->startReset('owner@example.test') ?? [0, ''];
        $t->clock->advance(Accounts::RESET_TTL + 1);
        self::assertFalse($acc->checkReset($id, $late), 'odkaz po hodine neplatí');

        [, $invite] = $acc->startReset('owner@example.test', Accounts::INVITE_TTL) ?? [0, ''];
        $t->clock->advance(Accounts::RESET_TTL + 1);
        self::assertTrue($acc->checkReset($id, $invite), 'pozvánka platí dlhšie ako hodinu');
        $t->clock->advance(Accounts::INVITE_TTL);
        self::assertFalse($acc->checkReset($id, $invite), 'pozvánka po INVITE_TTL neplatí');
    }

    /**
     * @dataProvider databases
     */
    public function testSetActive(string $driver): void
    {
        $acc = $this->app($driver)->kernel->get(Accounts::class);
        $id  = $acc->create('w@example.test', 'worker pass 12', Accounts::WORKER);
        [, $token] = $acc->startReset('w@example.test') ?? [0, ''];
        $acc->setActive($id, false);
        self::assertSame(0, (int) ($acc->find($id)['active'] ?? 1));
        self::assertNull($acc->verify('w@example.test', 'worker pass 12'), 'vypnutý účet sa neprihlási');
        self::assertFalse($acc->checkReset($id, $token), 'vypnutie zruší odkaz na obnovu');
        self::assertNull($acc->startReset('w@example.test'));
        $acc->setActive($id, true);
        self::assertNotNull($acc->verify('w@example.test', 'worker pass 12'));
        $this->expectException(\InvalidArgumentException::class);
        $acc->setActive($id + 100, false);
    }

    /**
     * @dataProvider databases
     */
    public function testFindByEmailAndPasswordHash(string $driver): void
    {
        $acc = $this->app($driver)->kernel->get(Accounts::class);
        $id  = $acc->create('owner@example.test', 'random pass 123', Accounts::SETTINGS);
        self::assertSame($id, (int) ($acc->findByEmail(' OWNER@example.test ')['id'] ?? 0));
        self::assertNull($acc->findByEmail('nobody@example.test'));
        self::assertNull($acc->findByEmail('not-an-email'));
        $acc->setPasswordHash($id, password_hash('signup pass 123', PASSWORD_DEFAULT));
        self::assertNull($acc->verify('owner@example.test', 'random pass 123'));
        self::assertNotNull($acc->verify('owner@example.test', 'signup pass 123'));
        foreach (['plain text', ''] as $bad) {
            try {
                $acc->setPasswordHash($id, $bad);
                self::fail('chyba pre ' . $bad);
            } catch (\InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        self::assertNotNull($acc->verify('owner@example.test', 'signup pass 123'), 'zlý hash heslo nezmení');
    }
}
