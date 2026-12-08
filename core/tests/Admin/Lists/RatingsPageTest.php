<?php

/**
 * - Test hodnotení: priemery, filter podľa stavu a pracovníka, odpoveď, hlášky a akcie.
 * - Neznámy stav filtra zobrazí všetko bez aktuálneho odkazu; neznáma akcia nič nezmení.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Admin\Lists;

use Prenota\Core\Admin\Lists\RatingsPage;
use Prenota\Core\Api\ListsApi;
use Prenota\Core\Api\Request;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class RatingsPageTest extends DomainTestCase
{
    /**
     * Dvaja pracovníci (druhý neaktívny) a tri hodnotenia v rôznych stavoch.
     *
     * @return array{0:TestKernel,1:array<string,int>}
     */
    private function fixture(string $driver, int $enabled = 1): array
    {
        $t  = $this->kernel($driver, ['ratings_enabled' => $enabled]);
        $db = $t->kernel->db();
        $id = [];
        $id['w1'] = Fixtures::insert($db, 'workers', ['name' => 'Eva']);
        $id['w2'] = Fixtures::insert($db, 'workers', ['name' => 'Oto', 'active' => 0]);
        $id['s']  = Fixtures::insert($db, 'services', ['name' => 'Masáž']);
        $id['c']  = Fixtures::insert($db, 'customers', [
            'first_name' => 'Jana', 'last_name' => 'Nová', 'email' => 'j@x.sk',
        ]);
        $id['b']  = Fixtures::insert($db, 'bookings', [
            'customer_id' => $id['c'], 'service_id' => $id['s'], 'worker_id' => $id['w1'],
            'start_at' => '2027-03-01 10:00:00', 'end_at' => '2027-03-01 11:00:00',
        ]);
        $rate = fn (array $r): int => Fixtures::insert($db, 'ratings', $r + [
            'customer_id' => $id['c'], 'service_id' => $id['s'], 'created_at' => '2027-03-02 10:00:00',
        ]);
        $id['r1'] = $rate(['booking_id' => $id['b'], 'worker_id' => $id['w1'], 'stars' => 5, 'status' => 'pending',
            'comment' => "Super\n<b>ďakujem</b>"]);
        $id['r2'] = $rate(['booking_id' => $id['b'] + 50, 'worker_id' => $id['w2'], 'stars' => 2, 'status' => 'hidden',
            'reply' => 'Ďakujeme "veľmi"']);
        $id['r3'] = $rate(['booking_id' => $id['b'] + 60, 'worker_id' => null, 'stars' => 3, 'status' => 'spam',
            'comment' => '0']);
        return [$t, $id];
    }

    /**
     * @dataProvider databases
     */
    public function testListFiltersAndAverages(string $driver): void
    {
        [$t, $id] = $this->fixture($driver);
        $page = $t->kernel->get(RatingsPage::class);

        $d = $page->data([]);
        self::assertSame([], $d['notices']);
        self::assertSame([
            ['Average', '3,3 ★', '3 reviews'],
            ['Eva', '5,0 ★', '1 review'],
            ['Oto', '2,0 ★', '1 review'],
        ], $d['kpis'], 'priemer zo všetkých stavov, aj neaktívny pracovník');
        self::assertSame([$id['r3'], $id['r2'], $id['r1']], array_column($d['rows'], 'id'));
        self::assertSame(['All', true], [$d['filters'][0]['label'], $d['filters'][0]['current']]);
        self::assertSame('https://firma.example/admin/?page=rzv-ratings&status=hidden', $d['filters'][3]['url']);
        self::assertStringContainsString('<code>[rezervacie_hodnotenia]</code>', $d['description']);

        $r1 = $d['rows'][2];
        self::assertSame('★★★★★', $r1['stars']);
        self::assertSame("Super<br />\n&lt;b&gt;ďakujem&lt;/b&gt;", $r1['comment']);
        self::assertSame(['toggle' => 'Reply', 'value' => '', 'button' => 'Save', 'shown' => null], $r1['reply']);
        self::assertSame(['published', 'hidden', 'delete'], array_column($r1['actions'], 'op'));
        self::assertSame('Delete this review?', $r1['actions'][2]['confirm']);
        self::assertSame('Jana Nová<br><small>j@x.sk</small>', $r1['cells'][0]);
        self::assertSame('Masáž<br><small>Eva 3/1/2027 10:00</small>', $r1['cells'][1]);
        self::assertSame('<span class="rzv-badge rzv-badge--r-pending">Awaiting approval</span>', $r1['cells'][2]);
        $r2 = $d['rows'][1];
        self::assertSame('Edit reply', $r2['reply']['toggle']);
        self::assertSame('Reply: Ďakujeme &quot;veľmi&quot;', $r2['reply']['shown']);
        self::assertSame(['published', 'delete'], array_column($r2['actions'], 'op'));
        self::assertNull($d['rows'][0]['comment'], 'komentár „0“ sa nezobrazí ako v PHP');
        self::assertStringContainsString('rzv-badge--r-spam">spam<', $d['rows'][0]['cells'][2]);

        $hidden = $page->data(['status' => 'Hidden']);
        self::assertSame([$id['r2']], array_column($hidden['rows'], 'id'));
        self::assertSame([false, false, false, true], array_column($hidden['filters'], 'current'));
        $bogus = $page->data(['status' => 'spam', 'worker_id' => '-' . $id['w1']]);
        self::assertSame(
            [$id['r1']],
            array_column($bogus['rows'], 'id'),
            'neznámy stav = všetky, pracovník ako absint'
        );
        self::assertSame([false, false, false, false], array_column($bogus['filters'], 'current'));
        self::assertSame([], $page->data(['worker_id' => '999'])['rows']);
    }

    /**
     * @dataProvider databases
     */
    public function testNotices(string $driver): void
    {
        [$t] = $this->fixture($driver, 0);
        $d   = $t->kernel->get(RatingsPage::class)->data(['msg' => 'SAVED']);
        self::assertSame(
            ['notice notice-warning', 'notice notice-success is-dismissible'],
            array_column($d['notices'], 'class')
        );
        self::assertStringContainsString('?page=rzv-settings&#038;tab=ratings">Settings</a>', $d['notices'][0]['html']);
        self::assertSame('<p>Reply saved.</p>', $d['notices'][1]['html']);
        self::assertCount(1, $t->kernel->get(RatingsPage::class)->data(['msg' => 'other'])['notices']);
    }

    /**
     * @dataProvider databases
     */
    public function testActionsAndReply(string $driver): void
    {
        [$t, $id] = $this->fixture($driver);
        $db   = $t->kernel->db();
        $api  = $t->kernel->get(ListsApi::class);
        $call = fn (string $op, int $rid, array $body = []): array => $api->{$op}(
            (new Request('POST', '/admin/ratings/' . $rid, [], $body))->withParams(['id' => (string) $rid])
        );
        $get  = fn (int $rid): ?array => $db->row(
            'SELECT status, reply FROM ' . $db->table('ratings') . ' WHERE id = ?',
            [$rid]
        );

        self::assertSame(['done' => true], $call('ratingStatus', $id['r1'], ['status' => 'PUBLISHED']));
        self::assertSame('published', $get($id['r1'])['status'] ?? null);
        $call('ratingStatus', $id['r1'], ['status' => 'bogus']);
        $call('ratingStatus', $id['r1'], []);
        self::assertSame('published', $get($id['r1'])['status'] ?? null, 'neznáma akcia nič nezmení');

        self::assertSame(['done' => true, 'msg' => 'saved'], $call('ratingReply', $id['r1'], [
            'reply' => "Ďakujeme!\n<script>x</script><b>tučne</b>  medzery ",
        ]));
        self::assertSame("Ďakujeme!\ntučne  medzery", $get($id['r1'])['reply'] ?? null);
        $call('ratingReply', $id['r2'], []);
        self::assertSame('', $get($id['r2'])['reply'] ?? null, 'bez poľa reply sa odpoveď zmaže');
        self::assertSame(['done' => true, 'msg' => 'saved'], $call('ratingReply', $id['r1'] + 100, ['reply' => 'X']));

        self::assertSame(['done' => true], $call('ratingDelete', $id['r3']));
        self::assertNull($get($id['r3']));
        $call('ratingDelete', $id['r3'] + 100);
        self::assertSame(2, (int) $db->value('SELECT COUNT(*) FROM ' . $db->table('ratings')));
    }
}
