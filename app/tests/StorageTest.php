<?php

/**
 * - Test zmazania údajov firmy (Storage::deleteData) v režime sqlite aj mysql, vrátane režimu dryRun.
 * - Firma acme a firma acme-rzv majú predpony, z ktorých jedna začína druhou; zmazanie acme nechá acme-rzv celú.
 * - Mená tabuliek schémy neobsahujú „rzv_“, preto presné mená predpona + tabuľka nepatria inej firme.
 */

declare(strict_types=1);

namespace Prenota\App\Tests;

use PHPUnit\Framework\TestCase;
use Prenota\App\Config;
use Prenota\App\Slug;
use Prenota\App\Storage;
use Prenota\Core\Storage\PdoConnection;
use Prenota\Core\Storage\Schema;

final class StorageTest extends TestCase
{
    public function testSchemaTableNamesCannotCollide(): void
    {
        $names = Storage::schemaTables();
        self::assertContains('bookings', $names);
        self::assertContains('app_users', $names);
        self::assertContains('app_options', $names);
        foreach ($names as $n) {
            self::assertStringNotContainsString('rzv_', $n, $n);
        }
    }

    public function testDeleteSqliteTenantDirectory(): void
    {
        $dir = sys_get_temp_dir() . '/prenota-st-' . bin2hex(random_bytes(4));
        $cfg = new Config(TestApp::values($dir));
        $st  = new Storage($cfg);
        foreach (['acme', 'acme-rzv'] as $slug) {
            PdoConnection::sqlite($st->tenantDir($slug) . '/prenota.sqlite')->execute('CREATE TABLE t (a INT)');
            mkdir($st->tenantDir($slug) . '/cache');
            file_put_contents($st->tenantDir($slug) . '/cache/x', 'x');
        }
        self::assertTrue($st->hasData('acme'));
        $plan = $st->deleteData('acme', true);
        self::assertSame([[], $dir . '/data/tenants/acme'], [$plan['tables'], $plan['dir']]);
        self::assertTrue($st->hasData('acme'), 'dryRun nezmaže');
        $st->deleteData('acme', false);
        self::assertFalse($st->hasData('acme'));
        self::assertDirectoryDoesNotExist($dir . '/data/tenants/acme');
        self::assertTrue($st->hasData('acme-rzv'));
        self::assertFileExists($dir . '/data/tenants/acme-rzv/cache/x');
        self::assertSame('', $st->deleteData('missing', false)['dir'], 'chýbajúci priečinok');
        TestApp::remove($dir);
        $this->expectException(\InvalidArgumentException::class);
        $st->deleteData('../etc', true);
    }

    public function testDeleteMysqlTablesOnlyOfTheTenant(): void
    {
        $dsn = (string) getenv('PRENOTA_TEST_MYSQL_DSN');
        if ('' === $dsn) {
            self::markTestSkipped('MySQL: PRENOTA_TEST_MYSQL_DSN is not set.');
        }
        $dir = sys_get_temp_dir() . '/prenota-st-' . bin2hex(random_bytes(4));
        $cfg = new Config(TestApp::values($dir, ['storage' => [
            'mode'     => 'mysql',
            'dsn'      => $dsn,
            'user'     => (string) getenv('PRENOTA_TEST_MYSQL_USER'),
            'password' => (string) getenv('PRENOTA_TEST_MYSQL_PASSWORD'),
        ]]));
        $st    = new Storage($cfg);
        $slugs = ['x-unit-acme', 'x-unit-acme-rzv'];
        $raw   = new PdoConnection(new \PDO(
            $dsn,
            (string) getenv('PRENOTA_TEST_MYSQL_USER'),
            (string) getenv('PRENOTA_TEST_MYSQL_PASSWORD')
        ), '');
        $drop  = static function () use ($raw, $slugs): void {
            foreach ($slugs as $slug) {
                $like = addcslashes(Slug::mysqlPrefix($slug), '_%\\') . '%';
                foreach ($raw->column('SHOW TABLES LIKE ?', [$like]) as $t) {
                    $raw->execute('DROP TABLE `' . $t . '`');
                }
            }
        };
        $drop();
        foreach ($slugs as $slug) {
            $db = $st->connection($slug);
            Schema::create($db, $db->table(''), 'DEFAULT CHARACTER SET utf8mb4');
            foreach (Schema::app($db->table(''), 'DEFAULT CHARACTER SET utf8mb4') as $ddl) {
                $db->execute($ddl);
            }
        }
        // Cudzia tabuľka s predponou firmy (nie zo schémy) ostane.
        $raw->execute('CREATE TABLE `t_x_unit_acme_rzv_custom` (a INT)');
        $count = count(Storage::schemaTables());
        self::assertCount($count, $st->tenantTables('x-unit-acme'));
        self::assertCount($count, $st->tenantTables('x-unit-acme-rzv'));
        self::assertNotContains('t_x_unit_acme_rzv_rzv_bookings', $st->tenantTables('x-unit-acme'));

        $plan = $st->deleteData('x-unit-acme', true);
        self::assertCount($count, $plan['tables']);
        self::assertCount($count, $st->tenantTables('x-unit-acme'), 'dryRun nezmaže');
        $st->deleteData('x-unit-acme', false);
        self::assertSame([], $st->tenantTables('x-unit-acme'));
        self::assertFalse($st->hasData('x-unit-acme'));
        self::assertCount($count, $st->tenantTables('x-unit-acme-rzv'), 'tabuľky firmy acme-rzv ostanú');
        $like = 't\_x\_unit\_acme\_rzv\_custom';
        self::assertSame(['t_x_unit_acme_rzv_custom'], $raw->column('SHOW TABLES LIKE ?', [$like]));
        $raw->execute('DROP TABLE `t_x_unit_acme_rzv_custom`');
        $drop();
        TestApp::remove($dir);
    }
}
