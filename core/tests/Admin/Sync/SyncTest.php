<?php

/**
 * - Test stránky Synchronizácia kalendárov: zoznam, odbery, aplikácia Google, formuláre a jednorazová hláška.
 * - Test akcií: uloženie s overením CalDAV a hneď synchronizáciou, zmazanie, synchronizácia teraz a Google.
 * - Heslo CalDAV a Client Secret sa nesmú objaviť v žiadnej odpovedi.
 * - Sieť nahrádzajú odpovede TestKernel::$responses.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Admin\Sync;

use Prenota\Core\Admin\Sync\SyncActions;
use Prenota\Core\Admin\Sync\SyncExtras;
use Prenota\Core\Admin\Sync\SyncPage;
use Prenota\Core\Api\Request;
use Prenota\Core\Api\SyncApi;
use Prenota\Core\Auth\Actor;
use Prenota\Core\Calendar\Sync\Manager;
use Prenota\Core\Http\HttpError;
use Prenota\Core\Http\HttpResponse;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class SyncTest extends DomainTestCase
{
    private const ICS = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nEND:VCALENDAR\r\n";

    /**
     * Jadro so správcom (ID používateľa 5) a pracovníkmi Eva (aktívna) a Oto (neaktívny).
     *
     * @return array{0:TestKernel,1:int,2:int}
     */
    private function fixture(string $driver): array
    {
        $t = $this->kernel($driver);
        $t->actor->set(Actor::manager(5));
        $db = $t->kernel->db();
        return [
            $t,
            Fixtures::insert($db, 'workers', ['name' => 'Eva', 'active' => 1]),
            Fixtures::insert($db, 'workers', ['name' => 'Oto', 'active' => 0]),
        ];
    }

    /**
     * Ovládacie prvky riadku formulára podľa popisu.
     *
     * @param array<string,mixed> $d Dáta formulára.
     * @return array<string,array<string,mixed>>
     */
    private static function rows(array $d): array
    {
        return array_column($d['rows'], null, 'label');
    }

    /**
     * @dataProvider databases
     */
    public function testListFeedsAndFlash(string $driver): void
    {
        [$t, $eva] = $this->fixture($driver);
        $m = $t->kernel->get(Manager::class);
        $m->saveOptions(['google_client_id' => 'cid', 'google_client_secret' => $t->kernel->secrets()->encrypt('top')]);
        $ics = $m->save(0, ['name' => 'Outlook &amp; <b>', 'provider' => 'ics', 'worker_id' => $eva, 'do_push' => false,
            'do_pull' => true, 'pull_changes' => false, 'active' => false, 'config' => ['url' => 'https://x/a.ics']]);
        $ghost = $m->save(0, ['name' => 'Duch', 'provider' => 'caldav', 'worker_id' => 999, 'active' => true,
            'config' => ['url' => 'https://dav/', 'pass' => $t->kernel->secrets()->encrypt('heslo-123')]]);
        $t->kernel->db()->update('calendars', [
            'last_sync' => '2027-03-09 08:00:00', 'last_error' => 'HTTP 401',
        ], ['id' => $ghost]);
        $t->kernel->bind(SyncExtras::class, new class extends SyncExtras {
            public function redirectUri(): string
            {
                return 'https://firma.example/oauth?a=1&b=2';
            }
        });
        $t->kernel->cache()->set(SyncPage::flashKey(5), ['error', 'Bad &lt;Request&gt;'], 60);

        $api = $t->kernel->get(SyncApi::class);
        $d   = $api->list(new Request('GET', '/admin/sync'));
        self::assertSame(['type' => 'error', 'text' => 'Bad &lt;Request&gt;'], $d['notice']);
        self::assertNull($api->list(new Request('GET', '/admin/sync'))['notice'], 'hláška sa zobrazí raz');
        self::assertSame('list', $d['view']);
        self::assertSame([
            'calendar_id' => $ics,
            'name'        => 'Outlook &amp;',
            'url'         => 'https://firma.example/admin/?page=rzv-sync&edit=' . $ics,
            'disabled'    => '(disabled)',
            'type'        => 'ICS subscription feed (read-only)',
            'worker'      => 'Eva',
            'direction'   => 'events → blocked time',
            'last_sync'   => '–',
            'error'       => null,
        ], array_diff_key($d['rows'][0], ['buttons' => 1]));
        self::assertSame(['?', 'HTTP 401', '2027-03-09 08:00:00'], [
            $d['rows'][1]['worker'], $d['rows'][1]['error'], $d['rows'][1]['last_sync'],
        ]);
        self::assertSame(
            'bookings → calendar, events → blocked time, move/delete → booking',
            $d['rows'][1]['direction']
        );
        self::assertSame(['now', 'delete'], array_column($d['rows'][1]['buttons'], 'action'));
        self::assertSame('Delete this connection?', $d['rows'][1]['buttons'][1]['confirm']);
        self::assertSame('https://firma.example/admin/?page=rzv-sync&edit=0&provider=caldav', $d['add'][0]['url']);
        self::assertStringEndsWith(
            '<br><code>https://firma.example/oauth?a=1&amp;b=2</code>',
            $d['google_app']['info']
        );
        $app = self::rows($d['google_app']);
        self::assertSame('cid', $app['Client ID']['controls'][0]['value']);
        self::assertSame('', $app['Client Secret']['controls'][0]['value']);
        self::assertSame([['Saved – fill in only to change it.', '']], $app['Client Secret']['help']);
        self::assertSame(['All bookings', 'Eva'], array_column($d['feeds']['rows'], 'label'), 'len aktívni pracovníci');
        self::assertSame(
            $t->kernel->get(Manager::class)->feedUrl($eva),
            $d['feeds']['rows'][1]['controls'][0]['value']
        );
        $json = (string) json_encode($d);
        self::assertStringNotContainsString('top', $json);
        self::assertStringNotContainsString('v1:', $json, 'žiadna zašifrovaná hodnota');
    }

    /**
     * @dataProvider databases
     */
    public function testForms(string $driver): void
    {
        [$t, $eva] = $this->fixture($driver);
        $m    = $t->kernel->get(Manager::class);
        $page = $t->kernel->get(SyncPage::class);

        self::assertSame('list', $page->data(0, 'Bogus')['view']);
        self::assertSame('list', $page->data(999, '')['view']);
        self::assertSame('form', $page->data(999, 'ics')['view'], 'neznáme ID s typom ics ukáže nový formulár');
        $new = $page->data(0, 'CalDAV');
        self::assertSame(
            ['form', 'New connection: CalDAV (Nextcloud, iCloud, Fastmail, SOGo…)'],
            [$new['view'], $new['heading']]
        );
        self::assertSame(
            ['action' => 'rezervacie_sync_save', 'calendar_id' => 0, 'provider' => 'caldav'],
            $new['hidden']
        );
        self::assertSame(
            ['Name', 'Address', 'User', 'Password', 'Staff member', 'Sync'],
            array_column($new['rows'], 'label')
        );
        $rows = self::rows($new);
        self::assertSame(
            [['We recommend an app password, not your main account password.', '']],
            $rows['Password']['help']
        );
        self::assertSame(
            ['0', 'Everyone (entire business)', false],
            $rows['Staff member']['controls'][0]['options'][0]
        );
        self::assertSame(
            ['do_push', 'pull_changes', 'details', 'do_pull', 'active'],
            array_column($rows['Sync']['controls'], 'name')
        );
        self::assertSame([true, true, true, true, true], array_column($rows['Sync']['controls'], 'checked'));

        $id = $m->save(0, ['name' => 'Účet', 'provider' => 'caldav', 'worker_id' => $eva, 'details' => false,
            'active' => false, 'config' => ['url' => 'https://dav/acct/', 'user' => 'jana',
                'pass' => $t->kernel->secrets()->encrypt('heslo-123'),
                'choices' => [
                    ['url' => 'https://dav/a/', 'name' => 'Práca'], ['url' => 'https://dav/b/', 'name' => 'Domov'],
                ]]]);
        $edit = $page->data($id, 'ics');
        self::assertSame('Edit: CalDAV (Nextcloud, iCloud, Fastmail, SOGo…)', $edit['heading']);
        $rows = self::rows($edit);
        self::assertSame(
            [
                ['', '– select a calendar –', false], ['https://dav/a/', 'Práca', false],
                ['https://dav/b/', 'Domov', false],
            ],
            $rows['Calendars found']['controls'][0]['options']
        );
        self::assertSame(
            'Password is saved – fill in only to change it. '
                . 'We recommend an app password, not your main account password.',
            $rows['Password']['help'][0][0]
        );
        self::assertSame('', $rows['Password']['controls'][0]['value']);
        self::assertSame([(string) $eva, 'Eva', true], $rows['Staff member']['controls'][0]['options'][1]);
        self::assertSame([true, true, false, true, false], array_column($rows['Sync']['controls'], 'checked'));
        self::assertStringNotContainsString('v1:', (string) json_encode($edit));

        $ics = self::rows($page->data(0, 'ics'));
        self::assertSame(['Name', '.ics address', 'Staff member', 'Sync'], array_keys($ics));
        self::assertSame(['do_pull', 'active'], array_column($ics['Sync']['controls'], 'name'));

        $g = $m->save(0, ['name' => 'G', 'provider' => 'google', 'config' => ['calendar_id' => 'team',
            'access_token' => $t->kernel->secrets()->encrypt('tok'), 'expires' => $t->kernel->clock()->now() + 3600]]);
        $t->responses[] = new HttpResponse(200, (string) json_encode(['items' => [
            ['id' => 'primary', 'summary' => 'jana@example.com'], ['id' => 'team', 'summary' => 'Tím'],
        ]]));
        $sel = self::rows($page->data($g, ''))['Calendar']['controls'][0];
        self::assertSame([['primary', 'jana@example.com', false], ['team', 'Tím', true]], $sel['options']);
        $t->responses[] = new HttpError('offline');
        $err = self::rows($page->data($g, ''))['Calendar'];
        self::assertSame(['input', 'team'], [$err['controls'][0]['tag'], $err['controls'][0]['value']]);
        self::assertSame('color:#b32d2e', $err['help'][0][1]);
    }

    /**
     * @dataProvider databases
     */
    public function testSaveDeleteNow(string $driver): void
    {
        [$t, $eva] = $this->fixture($driver);
        $api = $t->kernel->get(SyncApi::class);
        $m   = $t->kernel->get(Manager::class);
        $db  = $t->kernel->db();
        $save = fn (array $body): array => $api->save(new Request('POST', '/admin/sync/save', [], $body));
        $count = fn (): int => (int) $db->value('SELECT COUNT(*) FROM ' . $db->table('calendars'));

        self::assertSame(
            ['notice' => ['error', 'Unknown calendar type.'], 'edit' => 0, 'provider' => ''],
            $save(['provider' => 'google'])
        );
        self::assertSame(
            ['notice' => ['error', 'Enter a valid address (https://…).'], 'edit' => 0, 'provider' => 'ics'],
            $save(['provider' => 'ics', 'url' => 'javascript:alert(1)'])
        );
        self::assertSame(0, $count());

        $t->responses[] = new HttpResponse(200, self::ICS);
        $ok = $save(['provider' => 'ics', 'url' => ' https://feeds.example/ok.ics ', 'name' => ' <b>Outlook</b> ',
            'worker_id' => (string) $eva, 'do_push' => '1', 'do_pull' => '1', 'active' => '1']);
        self::assertSame(
            ['ok', 'Saved. Done: 0 blocked times, 0 moved bookings, 0 cancelled bookings.'],
            $ok['notice']
        );
        $cal = $m->calendars()[0];
        self::assertSame(
            ['Outlook', 0, 1, 'https://feeds.example/ok.ics'],
            [$cal['name'], $cal['do_push'], $cal['do_pull'], $cal['config']['url']]
        );

        $off = $save(['provider' => 'ics', 'url' => 'webcal://feeds.example/b.ics', 'worker_id' => '0']);
        self::assertSame(['ok', 'Saved. '], $off['notice'], 'vypnuté: bez synchronizácie, medzera na konci');
        self::assertSame('ICS subscription feed (read-only)', $m->calendars()[1]['name']);
        self::assertSame(
            ['ok', 'Saved. '],
            $save(['id' => '999', 'provider' => 'ics', 'url' => 'https://x/y.ics'])['notice']
        );
        self::assertSame(2, $count(), 'neznáme ID nič neuloží');

        $t->responses[] = new HttpError('offline');
        $dav = $save(['provider' => 'caldav', 'name' => 'Nextcloud', 'url' => 'https://dav.example/cal/',
            'user' => 'jana',
            'pass' => 'tajné "heslo"', 'active' => '1']);
        self::assertSame('error', $dav['notice'][0]);
        self::assertStringEndsWith(' The connection is saved as disabled.', $dav['notice'][1]);
        $saved = $m->calendars()[2];
        self::assertSame([0, 'jana'], [$saved['active'], $saved['config']['user']]);
        self::assertSame('tajné "heslo"', $t->kernel->secrets()->decrypt($saved['config']['pass']));
        self::assertSame((int) $saved['id'], $dav['edit']);
        self::assertStringNotContainsString('heslo', (string) json_encode($dav));

        $one = '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
            . '<d:response><d:href>/cal/work/</d:href><d:propstat><d:prop>'
            . '<d:resourcetype><d:collection/><c:calendar/></d:resourcetype><d:displayname>Práca</d:displayname>'
            . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response></d:multistatus>';
        $t->responses[] = new HttpResponse(207, $one);
        $fixed = $save(['id' => (string) $saved['id'], 'url' => 'https://dav.example/cal/work', 'pass' => '',
            'do_pull' => '',
            'active' => '1']);
        self::assertSame('ok', $fixed['notice'][0]);
        $after = $m->get((int) $saved['id']);
        self::assertSame(
            ['https://dav.example/cal/work/', 1],
            [$after['config']['url'] ?? null, $after['active'] ?? null]
        );
        self::assertSame(
            'tajné "heslo"',
            $t->kernel->secrets()->decrypt((string) ($after['config']['pass'] ?? '')),
            'prázdne heslo ponechá staré'
        );

        $post = fn (string $path, int $id): Request => (new Request('POST', '/admin/sync/' . $id . '/' . $path))
            ->withParams(['id' => (string) $id]);
        $now = fn (int $id): array => $api->now($post('now', $id));
        self::assertSame(
            ['notice' => ['error', 'The connection does not exist.'], 'edit' => 0, 'provider' => ''],
            $now(999)
        );
        $t->responses[] = new HttpResponse(404, 'nie');
        $first = (int) $m->calendars()[0]['id'];
        self::assertSame('error', $now($first)['notice'][0]);
        $t->responses[] = new HttpResponse(200, self::ICS);
        self::assertSame('ok', $now($first)['notice'][0]);

        $del = fn (int $id): array => $api->delete($post('delete', $id));
        $msg = 'The connection is deleted. Events already written to the external calendar remain there.';
        self::assertSame(['notice' => ['ok', $msg], 'edit' => 0, 'provider' => ''], $del(999));
        $del($first);
        self::assertSame(2, $count());
    }

    /**
     * @dataProvider databases
     */
    public function testGoogleAppAndConnect(string $driver): void
    {
        [$t] = $this->fixture($driver);
        $api = $t->kernel->get(SyncApi::class);
        $m   = $t->kernel->get(Manager::class);
        $connect = fn (): array => $api->googleConnect(new Request('POST', '/admin/sync/google-connect'));

        self::assertSame(['error', "First save the Google app's Client ID and Client Secret."], $connect()['notice']);
        self::assertNull($t->kernel->cache()->get(SyncActions::stateKey(5)));

        $app = fn (array $body): array => $api->googleApp(new Request('POST', '/admin/sync/google-app', [], $body));
        $res = $app(['client_id' => ' cid <b>x</b> ', 'client_secret' => 'top']);
        self::assertSame(['ok', 'Google app credentials are saved.'], $res['notice']);
        $app(['client_id' => 'cid', 'client_secret' => '']);
        $opt = $m->options();
        self::assertSame(
            ['cid', 'top'],
            [$opt['google_client_id'], $t->kernel->secrets()->decrypt($opt['google_client_secret'])]
        );

        $t->kernel->bind(SyncExtras::class, new class extends SyncExtras {
            public function redirectUri(): string
            {
                return 'https://firma.example/oauth';
            }
        });
        $go    = $connect();
        $state = $t->kernel->cache()->get(SyncActions::stateKey(5));
        self::assertIsString($state);
        self::assertSame(32, strlen($state));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9]{32}$/', $state);
        self::assertSame(['redirect'], array_keys($go));
        self::assertStringStartsWith(
            'https://accounts.google.com/o/oauth2/v2/auth?client_id=cid&redirect_uri=',
            $go['redirect']
        );
        self::assertStringContainsString('&state=' . $state, $go['redirect']);
        self::assertStringContainsString(rawurlencode('https://firma.example/oauth'), $go['redirect']);
        self::assertSame([], $t->requests, 'bez volania siete');
    }
}
