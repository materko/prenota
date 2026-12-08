<?php

/**
 * - Test čakacej listiny: záznamy od dňa pred týždňom, bunky HTML, upozornenie pri vypnutej listine.
 * - Zmazanie neznámeho záznamu nič nezmení a nehlási chybu.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Admin\Lists;

use Prenota\Core\Admin\Lists\WaitlistPage;
use Prenota\Core\Api\ListsApi;
use Prenota\Core\Api\Request;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;

final class WaitlistPageTest extends DomainTestCase
{
    /**
     * @dataProvider databases
     */
    public function testRowsSinceAWeekAgoAndDelete(string $driver): void
    {
        $t  = $this->kernel($driver, ['waitlist' => 1]);
        $db = $t->kernel->db();
        $s  = Fixtures::insert($db, 'services', ['name' => 'Masáž & <spol>']);
        $w  = Fixtures::insert($db, 'workers', ['name' => 'Eva']);
        $c  = Fixtures::insert($db, 'customers', [
            'first_name' => 'Jana', 'last_name' => 'Nová', 'email' => 'j@x.sk', 'phone' => '0905',
        ]);
        $row = fn (string $date, string $status, ?int $worker): int => Fixtures::insert($db, 'waitlist', [
            'customer_id' => $c, 'service_id' => $s, 'worker_id' => $worker, 'date' => $date, 'status' => $status,
            'created_at' => '2027-03-01 08:00:00',
        ]);
        $old  = $row('2027-03-02', 'waiting', $w);
        $edge = $row('2027-03-03', 'notified', null);
        $odd  = $row('2027-03-20', 'weird', $w);

        $page = $t->kernel->get(WaitlistPage::class);
        $d    = $page->data();
        self::assertNull($d['notice']);
        self::assertSame([$edge, $odd], array_column($d['rows'], 'id'), 'od 3. 3. (týždeň pred 10. 3.)');
        self::assertSame([
            'Wed 3. 3. 2027', 'Masáž &amp; &lt;spol&gt;', 'anyone', 'Jana Nová', 'j@x.sk<br>0905', 'Notified',
            '3/1/2027 08:00',
        ], $d['rows'][0]['cells']);
        self::assertSame(['Eva', 'weird'], [$d['rows'][1]['cells'][2], $d['rows'][1]['cells'][5]]);
        self::assertSame('Delete', $d['rows'][0]['delete']);
        self::assertCount(8, $d['columns']);

        $api = $t->kernel->get(ListsApi::class);
        $del = fn (int $id): array => $api->waitlistDelete(
            (new Request('POST', '/admin/waitlist/' . $id . '/delete'))->withParams(['id' => (string) $id])
        );
        self::assertSame(['done' => true], $del($old + 100));
        self::assertSame(['done' => true], $del($edge));
        $left = $db->column('SELECT id FROM ' . $db->table('waitlist') . ' ORDER BY id');
        self::assertSame([(string) $old, (string) $odd], $left);
    }

    /**
     * @dataProvider databases
     */
    public function testNoticeWhenTurnedOff(string $driver): void
    {
        $t = $this->kernel($driver, ['waitlist' => 0]);
        $d = $t->kernel->get(WaitlistPage::class)->data();
        self::assertSame([
            'class' => 'notice notice-warning',
            'html'  => '<p>The waitlist is turned off. Turn it on in <a href="https://firma.example/admin/'
                . '?page=rzv-settings&#038;tab=booking">Settings</a>.</p>',
        ], $d['notice']);
        self::assertSame([[], 'No one is waiting.'], [$d['rows'], $d['empty']]);
    }
}
