<?php

/**
 * - Test kontroly katalógu: nálezy, poradie, počty a nálezy pre služby.
 * - Cenník a stav stránky rezervácie dodá testovacia podtrieda HealthExtras.
 * - Test stránky Kontrola: skupiny, rýchla oprava a odkazy.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Admin\Health;

use Prenota\Core\Admin\Health\Health;
use Prenota\Core\Admin\Health\HealthExtras;
use Prenota\Core\Admin\Health\HealthPage;
use Prenota\Core\Api\HealthApi;
use Prenota\Core\Api\Request;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class HealthTest extends DomainTestCase
{
    /**
     * Kódy nálezov ako „úroveň:kód:názov“ v poradí kontroly.
     *
     * @param list<array<string,mixed>> $issues Nálezy.
     * @return list<string>
     */
    private static function codes(array $issues): array
    {
        return array_map(fn (array $i): string => $i['level'] . ':' . $i['code'] . ':' . $i['title'], $issues);
    }

    /**
     * Doplnky so zadaným cenníkom a stavom stránky.
     *
     * @param array{available:bool,enabled:bool,writable:bool,two_way:bool} $pl    Stav cenníka.
     * @param array<int,array<string,mixed>>                                $items Riadky cenníka.
     * @param array{published:bool,edit:string}|null                         $page  Stav stránky.
     */
    private static function extras(TestKernel $t, array $pl, array $items = [], ?array $page = null): void
    {
        $t->kernel->bind(HealthExtras::class, new class ($pl, $items, $page) extends HealthExtras {
            /**
             * @param array{available:bool,enabled:bool,writable:bool,two_way:bool} $pl
             * @param array<int,array<string,mixed>>                                $items
             * @param array{published:bool,edit:string}|null                         $page
             */
            public function __construct(private array $pl, private array $items, private ?array $page)
            {
            }

            public function priceList(): array
            {
                return $this->pl;
            }

            public function priceListItems(): array
            {
                return $this->items;
            }

            public function priceListAddUrl(int $serviceId): string
            {
                return 'add?id=' . $serviceId . '&amp;n=1';
            }

            public function priceListUpdateUrl(): string
            {
                return 'plugins';
            }

            public function bookingPage(int $pageId): ?array
            {
                return $this->page;
            }
        });
    }

    /**
     * @dataProvider databases
     */
    public function testCatalogIssues(string $driver): void
    {
        $t  = $this->kernel($driver, ['currency' => '€']);
        $db = $t->kernel->db();
        $health = $t->kernel->get(Health::class);
        self::assertSame([], $health->issues(true), 'prázdny katalóg bez stránky rezervácie');

        $s1 = Fixtures::insert($db, 'services', ['name' => 'Bez pracovníka', 'kind' => 'service', 'duration' => 30,
            'price' => 10, 'active' => 1, 'visible' => 1]);
        self::assertSame(
            ['error:no_workers:Staff', 'info:no_category:Bez pracovníka'],
            self::codes($health->issues(true))
        );

        $cat = Fixtures::insert($db, 'categories', ['name' => 'Masáže', 'visible' => 1]);
        $emp = Fixtures::insert($db, 'categories', ['name' => 'Prázdna', 'visible' => 1]);
        $w1  = Fixtures::insert($db, 'workers', ['name' => 'Eva', 'active' => 1]);
        Fixtures::insert($db, 'workers', ['name' => 'Nečinná', 'active' => 1]);
        $s2 = Fixtures::insert($db, 'services', ['name' => 'a nula', 'kind' => 'service', 'duration' => 0,
            'price' => 0, 'price_from' => 1, 'active' => 1, 'visible' => 1, 'category_id' => $cat]);
        $s3 = Fixtures::insert($db, 'services', ['name' => 'Prenájom', 'kind' => 'rental', 'duration' => 60,
            'price' => 5, 'active' => 1, 'visible' => 1, 'category_id' => $cat]);
        Fixtures::insert($db, 'service_worker', ['service_id' => $s2, 'worker_id' => $w1]);
        $a1 = Fixtures::insert($db, 'addons', ['name' => 'Olej', 'applies' => 'selected', 'active' => 1]);
        Fixtures::insert($db, 'fields', ['label' => 'Výber', 'type' => 'select', 'options' => "Jedna\n \n",
            'applies' => 'all', 'active' => 1]);
        Fixtures::insert($db, 'fields', ['label' => 'Áno/nie', 'type' => 'yesno', 'expect' => 'Možno',
            'applies' => 'selected', 'active' => 1]);
        self::extras($t, ['available' => true, 'enabled' => false, 'writable' => false, 'two_way' => false], [], [
            'published' => false, 'edit' => 'edit-page',
        ]);
        $t->kernel->config()->save(['booking_page' => 7] + $t->kernel->config()->all());

        $issues = $health->issues(true);
        self::assertSame([
            'error:field_options:Výber',
            'error:field_expect:Áno/nie',
            'error:no_duration:a nula',
            'error:no_worker:Bez pracovníka',
            'error:no_resource:Prenájom',
            'warn:addon_unused:Olej',
            'warn:field_unused:Áno/nie',
            'warn:no_page:Booking page',
            'warn:worker_idle:Nečinná',
            'info:cat_empty:Masáže',
            'info:cat_empty:Prázdna',
            'info:cennik_off:Price list',
            'info:zero_price:a nula',
            'info:price_from:a nula',
            'info:no_category:Bez pracovníka',
        ], self::codes($issues));
        $byCode = array_column($issues, null, 'code');
        self::assertSame('edit-page', $byCode['no_page']['url']);
        self::assertSame('duration', $byCode['no_duration']['quick']);
        self::assertSame('Duration is missing.', $byCode['no_duration']['msg']);
        self::assertSame('https://firma.example/admin/?page=rzv-workers', $byCode['no_worker']['url']);
        self::assertSame('https://firma.example/admin/?page=rzv-addons&edit=' . $a1, $byCode['addon_unused']['url']);
        self::assertSame(
            'The price is "from 0,00 €" – the booking uses this base amount.',
            $byCode['price_from']['msg']
        );
        self::assertSame(['error' => 5, 'warn' => 4, 'info' => 6], $health->counts());
        self::assertSame([$s2, $s1, $s3], array_keys($health->byService()));
        self::assertSame([['level' => 'error', 'msg' => 'Duration is missing.']], $health->byService()[$s2]);

        $t->kernel->config()->save(['booking_page' => 0] + $t->kernel->config()->all());
        $none = array_column($health->issues(true), null, 'code');
        self::assertSame('https://firma.example/admin/?page=rzv-settings', $none['no_page']['url']);
    }

    /**
     * @dataProvider databases
     */
    public function testPriceListIssues(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $cat = Fixtures::insert($db, 'categories', ['name' => 'Masáže', 'visible' => 1, 'cennik_ref' => 'k:1']);
        $w   = Fixtures::insert($db, 'workers', ['name' => 'Eva', 'active' => 1]);
        $svc = fn (array $r): int => Fixtures::insert($db, 'services', $r + ['kind' => 'service', 'duration' => 30,
            'price' => 10, 'active' => 1, 'visible' => 1, 'category_id' => $cat]);
        $s1 = $svc(['name' => 'Z cenníka', 'cennik_id' => 7, 'price_text' => '40 €', 'price' => 40]);
        $s2 = $svc(['name' => 'Zmazaná', 'cennik_id' => 99, 'price_text' => 'dohodou', 'price' => 0]);
        $s3 = $svc(['name' => 'Vlastná']);
        $s4 = $svc(['name' => 'Vynechaná', 'cennik_id' => 8]);
        foreach ([$s1, $s2, $s3, $s4] as $id) {
            Fixtures::insert($db, 'service_worker', ['service_id' => $id, 'worker_id' => $w]);
        }
        Fixtures::insert($db, 'addons', ['name' => 'Zmazaný doplnok', 'applies' => 'all', 'price' => 0,
            'price_text' => 'zadarmo?', 'cennik_id' => 98, 'active' => 1]);
        $items = [
            7 => ['id' => 7, 'nazov' => 'Masáž', 'popis' => '', 'mode' => 'service', 'group' => 'Masáže'],
            8 => ['id' => 8, 'nazov' => 'Peeling', 'popis' => 'tvár', 'mode' => 'skip', 'group' => 'Kozmetika'],
            9 => ['id' => 9, 'nazov' => 'Nová', 'popis' => 'položka', 'mode' => 'service', 'group' => 'Masáže'],
        ];
        self::extras($t, ['available' => true, 'enabled' => true, 'writable' => false, 'two_way' => true], $items);

        $issues = $t->kernel->get(Health::class)->issues(true);
        self::assertSame([
            'warn:orphan:Zmazaný doplnok',
            'warn:not_imported:Price list',
            'warn:cennik_old:Price list',
            'warn:no_price:Zmazaná',
            'warn:orphan:Zmazaná',
            'info:not_in_cennik:Vlastná',
            'info:skipped:Vynechaná',
        ], self::codes($issues));
        $byCode = array_column($issues, null, 'code');
        self::assertSame(
            'The price list has 1 rows not yet in bookings: Nová položka. Run the sync.',
            $byCode['not_imported']['msg']
        );
        self::assertSame('plugins', $byCode['cennik_old']['url']);
        self::assertSame('add?id=' . $s3 . '&amp;n=1', $byCode['not_in_cennik']['url']);
        self::assertSame('price', $byCode['no_price']['quick']);
        self::assertStringContainsString('"Kozmetika"', $byCode['skipped']['msg']);
    }

    public function testParsePrice(): void
    {
        self::assertSame([110.0, false], Health::parsePrice('110 €'));
        self::assertSame([50.0, true], Health::parsePrice('od 50 €'));
        self::assertSame([1200.0, false], Health::parsePrice("1\xc2\xa0200 €"));
        self::assertSame([50.0, true], Health::parsePrice('50 – 80 €'));
        self::assertSame([12.5, false], Health::parsePrice('12,50 €'));
        self::assertSame([0.0, false], Health::parsePrice('Zadarmo'));
        self::assertSame([null, false], Health::parsePrice('dohodou'));
        self::assertSame([null, false], Health::parsePrice('  '));
    }

    /**
     * @dataProvider databases
     */
    public function testPage(string $driver): void
    {
        $t  = $this->kernel($driver, ['currency' => 'Kč']);
        $db = $t->kernel->db();
        $api = $t->kernel->get(HealthApi::class);
        $ok  = $api->get(new Request('GET', '/admin/health'));
        self::assertSame('Everything is fine. Nothing is missing.', $ok['ok']);
        self::assertSame([], $ok['groups']);
        self::assertSame(
            [['What', 'width:110px'], ['Name', 'width:28%'], ['Problem', ''], ['Fix', 'width:230px']],
            $ok['columns']
        );

        $w = Fixtures::insert($db, 'workers', ['name' => 'Eva', 'active' => 1]);
        $s = Fixtures::insert($db, 'services', ['name' => '<b>Nula</b>', 'kind' => 'service', 'duration' => 0,
            'price' => 0, 'active' => 1, 'visible' => 1]);
        Fixtures::insert($db, 'service_worker', ['service_id' => $s, 'worker_id' => $w]);
        $d = $t->kernel->get(HealthPage::class)->data();
        self::assertNull($d['ok']);
        self::assertSame(['error', 'info'], array_column($d['groups'], 'level'));
        self::assertSame('Booking is not possible', $d['groups'][0]['label']);
        self::assertSame([
            'what'    => 'Service',
            'title'   => '<b>Nula</b>',
            'problem' => 'Duration is missing.',
            'quick'   => ['type' => 'service', 'id' => $s, 'field' => 'duration', 'step' => '5', 'unit' => 'min',
                'button' => 'Save'],
            'link'    => ['url' => 'https://firma.example/admin/?page=rzv-services&edit=' . $s, 'label' => 'Open'],
        ], $d['groups'][0]['rows'][0]);
        $info = array_column($d['groups'][1]['rows'], null, 'problem');
        self::assertSame(['0.01', 'Kč'], [
            $info['The price is 0 – if the service is free, that is fine.']['quick']['step'],
            $info['The price is 0 – if the service is free, that is fine.']['quick']['unit'],
        ]);
        self::assertNull($info['Has no category – it will show in the "Other" group on the form.']['quick']);
    }
}
