<?php

/**
 * - Test číselníka štítkov zákazníkov, jeho medzipamäte a priradenia k zákazníkom.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Domain;

use Prenota\Core\Domain\Tags;
use Prenota\Core\Text\Html;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class TagsTest extends DomainTestCase
{
    /**
     * @dataProvider databases
     */
    public function testAllOrdersByPriorityAndCachesUntilFlush(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        $t1 = Fixtures::insert($db, 'tags', [
            'name' => 'VIP', 'color' => '#ff0000', 'alert' => 1, 'note' => 'pozor', 'priority' => 5,
        ]);
        $t2 = Fixtures::insert($db, 'tags', ['name' => 'Bežný', 'color' => '', 'note' => '']);

        $tags = $t->kernel->get(Tags::class);
        $all  = $tags->all();
        self::assertSame([$t1, $t2], array_keys($all));
        self::assertSame(
            ['id' => $t1, 'name' => 'VIP', 'color' => '#ff0000', 'alert' => true, 'note' => 'pozor'],
            $all[$t1]
        );
        self::assertSame('#646970', $all[$t2]['color'], 'prázdna farba spadne na predvolenú');

        $db->insert('tags', ['name' => 'Nový', 'color' => '#000000', 'priority' => 0]);
        self::assertCount(2, $tags->all(), 'medzipamäť sa bez flush nemení');
        $tags->flush();
        self::assertCount(3, $tags->all(), 'po flush sa medzipamäť znovu načíta');
    }

    /**
     * @dataProvider databases
     */
    public function testForCustomerAndMap(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        $c1 = Fixtures::insert($db, 'customers', ['first_name' => 'A']);
        $c2 = Fixtures::insert($db, 'customers', ['first_name' => 'B']);
        $t1 = Fixtures::insert($db, 'tags', ['name' => 'VIP']);
        $t2 = Fixtures::insert($db, 'tags', ['name' => 'Alergia']);
        $db->insert('customer_tag', ['customer_id' => $c1, 'tag_id' => $t1]);
        $db->insert('customer_tag', ['customer_id' => $c1, 'tag_id' => $t2]);
        $db->insert('customer_tag', ['customer_id' => $c2, 'tag_id' => $t2]);

        $tags = $t->kernel->get(Tags::class);
        self::assertSame(['VIP', 'Alergia'], array_column($tags->forCustomer($c1), 'name'));
        self::assertSame(['Alergia'], array_column($tags->forCustomer($c2), 'name'));
        self::assertSame([], $tags->forCustomer(999));

        $map = $tags->map();
        self::assertSame(['VIP', 'Alergia'], array_column($map[$c1], 'name'));
        self::assertSame(['Alergia'], array_column($map[$c2], 'name'));
    }

    /**
     * @dataProvider databases
     */
    public function testSetNamesReusesExistingAndCreatesMissing(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $vip = Fixtures::insert($db, 'tags', ['name' => 'VIP', 'color' => '#111111']);
        $cus = Fixtures::insert($db, 'customers', ['first_name' => 'A']);

        $tags = $t->kernel->get(Tags::class);
        $tags->setNames($cus, ['VIP', '  Nový  ', '']);

        $names = $tags->forCustomer($cus);
        self::assertSame(['VIP', 'Nový'], array_column($names, 'name'));
        self::assertSame('#111111', $names[0]['color'], 'existujúci štítok si zachová pôvodnú farbu');
        self::assertSame('#646970', $names[1]['color'], 'nový štítok dostane predvolenú farbu');
        self::assertSame($vip, $names[0]['id']);
    }

    public function testBadgesEscapesAndMarksAlert(): void
    {
        $tags = (new TestKernel())->kernel->get(Tags::class);
        $html = $tags->badges([
            ['alert' => true, 'color' => '#f00', 'note' => 'Pozor "citlivé"', 'name' => 'VIP'],
            ['alert' => false, 'color' => '#0f0', 'note' => '', 'name' => 'Nový<x>'],
        ]);
        self::assertStringContainsString('rzv-tag--alert', $html);
        self::assertStringContainsString(Html::attr('Pozor "citlivé"'), $html);
        self::assertStringContainsString(Html::esc('Nový<x>'), $html);
        self::assertStringNotContainsString('<x>', $html);
    }
}
