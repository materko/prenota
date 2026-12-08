<?php

/**
 * - Test zoznamu rezervácií: filtre (predvolene od dnes), bunky HTML, akcie podľa stavu a času, stránkovanie.
 * - Test exportu CSV: znaky BOM, oddeľovač bodkočiarka, názov súboru a neznáma hodnota what.
 * - Test zmeny stavu: chyba domény sa ignoruje rovnako ako v admin-post rzv_status.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Admin\Lists;

use Prenota\Core\Admin\Lists\BookingsExport;
use Prenota\Core\Admin\Lists\BookingsPage;
use Prenota\Core\Admin\Lists\ListsExtras;
use Prenota\Core\Api\ListsApi;
use Prenota\Core\Api\Request;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class BookingsPageTest extends DomainTestCase
{
    /**
     * Pracovník, služba, zákazník a tri rezervácie: minulá, dnešná ráno (čaká) a budúca (čaká).
     *
     * @return array{0:TestKernel,1:array<string,int>}
     */
    private function fixture(string $driver): array
    {
        $t   = $this->kernel($driver, ['currency' => '€']);
        $db  = $t->kernel->db();
        $ids = [];
        $ids['w'] = Fixtures::insert($db, 'workers', ['name' => 'Eva']);
        $ids['s'] = Fixtures::insert($db, 'services', ['name' => 'Masáž', 'duration' => 60, 'price' => 40]);
        $ids['c'] = Fixtures::insert($db, 'customers', [
            'first_name' => 'Jana', 'last_name' => '<Nová>', 'email' => 'jana@example.sk', 'phone' => '0905',
        ]);
        $row = fn (string $start, string $status, array $more = []): int => Fixtures::insert($db, 'bookings', $more + [
            'customer_id' => $ids['c'], 'service_id' => $ids['s'], 'worker_id' => $ids['w'],
            'start_at' => $start, 'end_at' => substr($start, 0, 11) . '23:00:00', 'status' => $status,
            'price' => 40, 'source' => 'web', 'created_at' => '2027-03-01 09:15:00',
        ]);
        $ids['old']    = $row('2027-03-01 10:00:00', 'confirmed');
        $ids['today']  = $row('2027-03-10 09:00:00', 'pending', ['note' => 'Prosím <ticho>']);
        $ids['future'] = $row('2027-03-12 10:00:00', 'pending', ['source' => 'admin', 'coupon_code' => 'JAR']);
        return [$t, $ids];
    }

    /**
     * @dataProvider databases
     */
    public function testDefaultListStartsToday(string $driver): void
    {
        [$t, $ids] = $this->fixture($driver);
        $d = $t->kernel->get(BookingsPage::class)->data([]);

        self::assertSame(['from' => '2027-03-10'], $d['filters']['values']);
        self::assertSame(
            ['label' => 'Export CSV', 'url' => '', 'query' => ['what' => 'bookings', 'from' => '2027-03-10']],
            $d['export']
        );
        self::assertSame([$ids['today'], $ids['future']], array_column($d['rows'], 'id'));
        self::assertSame('2 items', $d['total']);
        self::assertSame([1, 1, []], [$d['page'], $d['pages'], $d['pager']]);
        self::assertSame(['', 'All statuses'], $d['filters']['status'][0]);
        self::assertSame([['', 'All staff members'], [$ids['w'], 'Eva']], $d['filters']['worker_id']);
        self::assertSame('https://firma.example/admin/?page=rzv-bookings', $d['filters']['clear_url']);
        self::assertNull($d['filters']['customer_label']);
        self::assertCount(9, $d['columns']);

        $today = $d['rows'][0];
        self::assertSame('pending', $today['status']);
        self::assertSame('<strong>Wed 10. 3. 2027</strong><br>09:00 – 23:00', $today['cells'][0]);
        self::assertSame(
            '<a href="https://firma.example/admin/?page=rzv-customers&#038;edit=' . $ids['c'] . '">'
                . 'Jana &lt;Nová&gt;</a>'
                . '<br><small>0905 jana@example.sk</small><br><small class="rzv-note">Prosím &lt;ticho&gt;</small>',
            $today['cells'][1]
        );
        self::assertSame('<small>on site</small>', $today['cells'][5]);
        self::assertSame('<span class="rzv-badge rzv-badge--pending">Awaiting confirmation</span>', $today['cells'][6]);
        self::assertSame('<small>3/1/2027 09:15<br>online</small>', $today['cells'][7]);
        self::assertSame(
            [['confirmed', '1'], ['completed', '0'], ['no_show', '0']],
            array_map(fn (array $a): array => [$a['status'], $a['notify']], array_slice($today['actions'], 0, 3))
        );
        self::assertSame(['op' => 'edit', 'label' => 'Edit'], $today['actions'][3]);
        $future = $d['rows'][1];
        self::assertSame(['status', 'edit'], array_column($future['actions'], 'op'), 'budúca: len potvrdiť a upraviť');
        self::assertSame('40,00 €<br><small>JAR</small>', $future['cells'][4]);
        self::assertStringEndsWith('<br>admin</small>', $future['cells'][7]);
    }

    /**
     * @dataProvider databases
     */
    public function testFiltersKeepUnknownStatusAndCustomerLabel(string $driver): void
    {
        [$t, $ids] = $this->fixture($driver);
        $page = $t->kernel->get(BookingsPage::class);

        $f = $page->filters([
            'from' => '2020-1-1', 'to' => '2027-12-31', 'status' => 'Bogus!', 'worker_id' => '0',
            'customer_id' => (string) $ids['c'], 'q' => ' <b>Jana</b> ', 'paged' => '3',
        ]);
        self::assertSame([
            'from' => '2027-03-10', 'to' => '2027-12-31', 'status' => 'bogus', 'customer_id' => $ids['c'],
            'q' => 'Jana',
        ], $f);

        $d = $page->data(['from' => '2027-01-01', 'customer_id' => (string) $ids['c']]);
        self::assertSame('Customer: Jana <Nová>', $d['filters']['customer_label']);
        self::assertCount(3, $d['rows']);
        self::assertSame(
            ['what' => 'bookings', 'from' => '2027-01-01', 'customer_id' => $ids['c']],
            $d['export']['query']
        );
    }

    /**
     * @dataProvider databases
     */
    public function testPagingAndExportUrlFromExtras(string $driver): void
    {
        [$t, $ids] = $this->fixture($driver);
        $db = $t->kernel->db();
        for ($i = 0; $i < 51; $i++) {
            Fixtures::insert($db, 'bookings', [
                'customer_id' => $ids['c'], 'service_id' => $ids['s'], 'worker_id' => $ids['w'],
                'start_at' => '2027-04-01 10:00:00', 'end_at' => '2027-04-01 11:00:00', 'status' => 'confirmed',
            ]);
        }
        $t->kernel->bind(ListsExtras::class, new class extends ListsExtras {
            public function exportUrl(array $query): string
            {
                return 'export?' . http_build_query($query);
            }
        });
        $page = $t->kernel->get(BookingsPage::class);

        $p1 = $page->data([]);
        self::assertSame([50, '53 items', 2], [count($p1['rows']), $p1['total'], $p1['pages']]);
        self::assertSame('export?what=bookings&from=2027-03-10', $p1['export']['url']);
        self::assertSame(['current', 'page', 'next'], array_column($p1['pager'], 'kind'));
        $p2 = $page->data(['paged' => '-2']);
        self::assertSame([2, 3], [$p2['page'], count($p2['rows'])], 'záporná strana ako absint');
        $p9 = $page->data(['paged' => '9']);
        self::assertSame([[], ['prev', 'page', 'page']], [$p9['rows'], array_column($p9['pager'], 'kind')]);
        self::assertSame(1, $page->data(['paged' => 'abc'])['page']);
    }

    /**
     * @dataProvider databases
     */
    public function testSetStatusIgnoresDomainErrors(string $driver): void
    {
        [$t, $ids] = $this->fixture($driver);
        $page = $t->kernel->get(BookingsPage::class);
        $api  = $t->kernel->get(ListsApi::class);
        $st   = fn (int $id): string => (string) $t->kernel->db()->value(
            'SELECT status FROM ' . $t->kernel->db()->table('bookings') . ' WHERE id = ?',
            [$id]
        );

        $page->setStatus($ids['future'], 'bogus', true);
        $page->setStatus($ids['future'] + 100, 'confirmed', true);
        self::assertSame('pending', $st($ids['future']));
        self::assertSame(['done' => true], $api->status(
            (new Request('POST', '/admin/bookings/' . $ids['future'] . '/status', [], [
                'status' => 'CONFIRMED', 'notify' => false,
            ]))
                ->withParams(['id' => (string) $ids['future']])
        ));
        self::assertSame('confirmed', $st($ids['future']), 'stav veľkými písmenami ako sanitize_key');
        self::assertSame([], $t->mails, 'bez upozornenia');
    }

    /**
     * @dataProvider databases
     */
    public function testExportCsv(string $driver): void
    {
        [$t, $ids] = $this->fixture($driver);
        $db  = $t->kernel->db();
        $tag = Fixtures::insert($db, 'tags', ['name' => 'VIP']);
        Fixtures::insert($db, 'customer_tag', ['customer_id' => $ids['c'], 'tag_id' => $tag]);
        $ex = $t->kernel->get(BookingsExport::class);

        $b = $ex->csv(['what' => 'bookings', 'from' => '2027-03-11']);
        self::assertSame('rezervacie-bookings-2027-03-10.csv', $b['filename']);
        self::assertSame('text/csv; charset=utf-8', $b['content_type']);
        self::assertStringStartsWith("\xEF\xBB\xBFID;Start;End;Service;Add-ons;", $b['csv']);
        $lines = explode("\n", trim($b['csv']));
        self::assertCount(2, $lines);
        self::assertStringStartsWith($ids['future'] . ';"2027-03-12 10:00:00";', $lines[1]);
        self::assertStringContainsString(';"Awaiting confirmation";40,00;0,00;0,00;;;admin;', $lines[1]);

        $c = $ex->csv(['what' => 'customers']);
        self::assertSame('rezervacie-customers-2027-03-10.csv', $c['filename']);
        self::assertStringContainsString($ids['c'] . ';Jana;<Nová>;jana@example.sk;0905;VIP;no;', $c['csv']);

        $bogus = $ex->csv(['what' => 'Bogus Type', 'from' => '2027-01-01']);
        self::assertSame('rezervacie-bogustype-2027-03-10.csv', $bogus['filename']);
        self::assertCount(4, explode("\n", trim($bogus['csv'])), 'neznáme what exportuje rezervácie');
        self::assertSame('rezervacie-bookings-2027-03-10.csv', $ex->csv([])['filename']);
        self::assertSame('rezervacie--2027-03-10.csv', $ex->csv(['what' => ''])['filename']);
    }
}
