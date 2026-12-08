<?php

/**
 * - Test čakajúcich registrácií (Signups) a účtov správy platformy (PlatformUsers) nad SQLite aj MySQL.
 * - Token odkazu: v databáze len SHA-256, platnosť 24 hodín, jedno použitie, stavy valid, used, expired a invalid.
 * - Opätovné poslanie s limitom, jednorazový token prihlásenia a čistenie starých registrácií.
 */

declare(strict_types=1);

namespace Prenota\App\Tests;

use PHPUnit\Framework\TestCase;
use Prenota\App\PlatformUsers;
use Prenota\App\Signups;
use Prenota\Core\DomainError;
use Prenota\Core\Port\Connection;
use Prenota\Core\Storage\PdoConnection;
use Prenota\Core\Support\FixedClock;

final class SignupsTest extends TestCase
{
    /**
     * @return array<string,array{0:string}>
     */
    public static function databases(): array
    {
        return ['sqlite' => ['sqlite'], 'mysql' => ['mysql']];
    }

    private function db(string $driver): Connection
    {
        if ('sqlite' === $driver) {
            return PdoConnection::sqlite(':memory:', 'prenota_');
        }
        $db = TestApp::mysql('su_');
        if (null === $db) {
            self::markTestSkipped('MySQL: PRENOTA_TEST_MYSQL_DSN is not set.');
        }
        foreach ([Signups::TABLE, PlatformUsers::TABLE] as $t) {
            $db->execute('DROP TABLE IF EXISTS `' . $db->table($t) . '`');
        }
        return $db;
    }

    /**
     * @dataProvider databases
     */
    public function testSignupTokens(string $driver): void
    {
        $clock = FixedClock::at('2027-03-10 10:00:00', 'UTC');
        $db    = $this->db($driver);
        $s     = new Signups($db, $clock, 24);
        $s->install('mysql' === $driver ? 'DEFAULT CHARACTER SET utf8mb4' : '');
        $s->install();
        $hash  = password_hash('owner password 1', PASSWORD_DEFAULT);
        $token = $s->start('salon', 'Salón', 'Eva', 'Eva@X.test', $hash, 'sk_SK');
        self::assertSame(64, strlen($token));
        $row = $db->row('SELECT * FROM ' . $db->table(Signups::TABLE));
        self::assertNotNull($row);
        self::assertSame(hash('sha256', $token), $row['token_hash'], 'v databáze je len hash');
        self::assertStringNotContainsString($token, (string) json_encode($row));
        self::assertSame('eva@x.test', $row['email']);
        self::assertSame(['invalid', null], $s->check('x' . substr($token, 1)));
        self::assertSame(['invalid', null], $s->check('not-hex'));
        [$state, $got] = $s->check($token);
        self::assertSame('valid', $state);
        self::assertSame('salon', $got['slug'] ?? '');

        // Druhá registrácia toho istého e-mailu a slugu nahradí token prvej.
        $token2 = $s->start('salon', 'Salón', 'Eva', 'eva@x.test', $hash);
        self::assertSame('invalid', $s->check($token)[0]);
        self::assertSame(1, (int) $db->value('SELECT COUNT(*) FROM ' . $db->table(Signups::TABLE)));

        self::assertNull($s->resend('eva@x.test'), 'nový odkaz najskôr po minúte');
        $clock->advance(Signups::RESEND_GAP);
        $again = $s->resend('EVA@x.test');
        self::assertNotNull($again);
        self::assertSame('invalid', $s->check($token2)[0], 'nový odkaz zruší starý');
        self::assertSame('valid', $s->check($again['token'])[0]);
        self::assertNull($s->resend('nobody@x.test'));
        for ($i = 2; $i < Signups::MAX_SENDS; $i++) {
            $clock->advance(Signups::RESEND_GAP);
            self::assertNotNull($s->resend('eva@x.test'));
        }
        $clock->advance(Signups::RESEND_GAP);
        self::assertNull($s->resend('eva@x.test'), 'najviac MAX_SENDS odkazov');

        $clock->advance(24 * 3600);
        $last = $s->start('salon', 'Salón', 'Eva', 'eva@x.test', $hash);
        $clock->advance(24 * 3600);
        self::assertSame('expired', $s->check($last)[0]);
        $clock->advance(-3600);
        $id    = (int) ($s->check($last)[1]['id'] ?? 0);
        $login = $s->claim($id);
        self::assertNotNull($login);
        self::assertNull($s->claim($id), 'overenie len raz');
        self::assertSame('used', $s->check($last)[0]);
        $s->forgetPassword($id);
        $sql = 'SELECT password_hash FROM ' . $db->table(Signups::TABLE) . ' WHERE id = ?';
        self::assertSame('', $db->value($sql, [$id]));
        self::assertNull($s->takeLogin('other', $login), 'token prihlásenia len pre svoju firmu');
        self::assertSame('eva@x.test', $s->takeLogin('salon', $login));
        self::assertNull($s->takeLogin('salon', $login), 'token prihlásenia platí raz');

        $other = $s->start('beta', 'Beta', 'B', 'b@x.test', $hash);
        $bid   = (int) ($s->check($other)[1]['id'] ?? 0);
        $late  = (string) $s->claim($bid);
        $clock->advance(Signups::LOGIN_TTL + 1);
        self::assertNull($s->takeLogin('beta', $late), 'token prihlásenia po 2 minútach neplatí');
        $s->release($bid);
        self::assertSame('valid', $s->check($other)[0], 'release vráti registráciu na overenie');

        self::assertSame(0, $s->purge(true));
        $clock->advance(3600);
        self::assertSame(1, $s->purge(true), 'overená registrácia staršia ako hodina');
        self::assertSame(1, $s->purge());
        $clock->advance(25 * 3600);
        self::assertSame(1, $s->purge(), 'neoverená po platnosti');
        self::assertSame(0, (int) $db->value('SELECT COUNT(*) FROM ' . $db->table(Signups::TABLE)));
    }

    /**
     * @dataProvider databases
     */
    public function testPlatformUsers(string $driver): void
    {
        $clock = FixedClock::at('2027-03-10 10:00:00', 'UTC');
        $users = new PlatformUsers($this->db($driver), $clock);
        $users->install();
        $users->install();
        $id = $users->create(' Admin@Prenota.TEST ', 'platform pass 1');
        self::assertGreaterThan(0, $id);
        self::assertNull($users->verify('admin@prenota.test', 'wrong password'));
        self::assertNull($users->verify('nobody@prenota.test', 'platform pass 1'));
        $ok = $users->verify('ADMIN@prenota.test', 'platform pass 1');
        self::assertSame($id, (int) ($ok['id'] ?? 0));
        self::assertSame('admin@prenota.test', $users->find($id)['email'] ?? '');
        self::assertNull($users->find(0));
        self::assertArrayNotHasKey('password_hash', $users->all()[0]);
        try {
            $users->create('admin@prenota.test', 'platform pass 2');
            self::fail('duplicitný e-mail');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('already exists', $e->getMessage());
        }
        $this->expectException(DomainError::class);
        $users->create('b@prenota.test', 'short');
    }
}
