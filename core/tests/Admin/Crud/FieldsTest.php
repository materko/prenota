<?php

/**
 * - Test polí obrazovky CRUD: čistenie hodnoty každého typu, popis poľa pre API a hodnota vo formulári.
 * - Výsledky čistenia sú rovnaké ako v Crud::sanitize pluginu.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Admin\Crud;

use Prenota\Core\Admin\Crud\Fields;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class FieldsTest extends DomainTestCase
{
    /**
     * @param array<string,mixed> $config Nastavenia.
     */
    private function fields(array $config = []): Fields
    {
        return (new TestKernel($config))->kernel->get(Fields::class);
    }

    public function testStaticHelpers(): void
    {
        self::assertSame('text', Fields::type(['key' => 'a']));
        self::assertSame('money', Fields::type(['type' => 'money']));
        self::assertSame('code', Fields::key(['key' => 'code']));
        self::assertSame('', Fields::key([]));
        self::assertSame(['p', 'a', 'b'], Fields::pivot(['pivot' => ['p', 'a', 'b']]));
        self::assertNull(Fields::pivot(['pivot' => ['p', 'a']]));
        self::assertNull(Fields::pivot([]));
        self::assertTrue(Fields::stored(['key' => 'a']));
        self::assertFalse(Fields::stored(['key' => 'a', 'type' => 'html']));
        self::assertFalse(Fields::stored(['key' => 'a', 'readonly' => true]));
    }

    public function testSanitizeEveryType(): void
    {
        $f = $this->fields();
        $s = fn (string $type, mixed $v, array $extra = []): mixed => $f->sanitize(['type' => $type] + $extra, $v);

        self::assertSame('Ahoj svet', $s('text', " <b>Ahoj</b>\n  svet "));
        self::assertSame('', $s('text', null));
        self::assertSame('', $s('text', ['x']));
        self::assertSame("a\nb", $s('textarea', "a\n<i>b</i>"));
        self::assertSame(12, $s('number', '12.7'));
        self::assertSame(0, $s('number', 'abc'));
        self::assertSame(0, $s('number', ''));
        self::assertNull($s('number', '', ['nullable' => true]));
        self::assertNull($s('number', null, ['nullable' => true]));
        self::assertSame(0, $s('number', '0', ['nullable' => true]));
        self::assertSame(12.26, $s('money', '12,255'));
        self::assertSame(0.0, $s('money', ''));
        self::assertSame(5.5, $s('decimal', '5.5'));
        self::assertSame(1, $s('checkbox', '1'));
        self::assertSame(0, $s('checkbox', '0'));
        self::assertSame(0, $s('checkbox', null));
        self::assertSame('', $s('select', ''));
        self::assertNull($s('select', '', ['nullable' => true]));
        self::assertSame('5', $s('select', ' 5 '));
        self::assertSame([1, 2, 0], $s('multi', ['1', '2', 'x']));
        self::assertSame([], $s('multi', null));
        self::assertSame('#AbC', $s('color', '#AbC'));
        self::assertNull($s('color', 'red'));
        self::assertSame('a@b.sk', $s('email', 'a@b.sk'));
        self::assertSame('', $s('email', 'zlý'));
        self::assertSame('https://x.sk/a%20b', $s('url', 'https://x.sk/a b'));
        self::assertSame('', $s('media', 'javascript:alert(1)'));
        self::assertSame('2027-01-02 10:30:00', $s('datetime', '2027-01-02T10:30'));
        self::assertNull($s('datetime', '2027-01-02'));
        self::assertSame('2027-01-02', $s('date', '2027-01-02'));
        self::assertNull($s('date', '2.1.2027'));
        self::assertSame(
            '{"custom":true,"days":{"1":{"open":true,"intervals":[["08:00","12:00"]]},'
            . '"2":{"open":false,"intervals":[]},"3":{"open":false,"intervals":[]},'
            . '"4":{"open":false,"intervals":[]},"5":{"open":false,"intervals":[]},'
            . '"6":{"open":false,"intervals":[]},"7":{"open":false,"intervals":[]}}}',
            $s('hours', ['custom' => '1', 'days' => [1 => ['open' => '1', 'intervals' => '8:00-12:00']]])
        );
        self::assertStringStartsWith('{"custom":false,', (string) $s('hours', 'x'));
    }

    public function testHours(): void
    {
        $json = json_decode(Fields::hours(['days' => [2 => ['open' => '1', 'intervals' => '18:00-09:00']]]), true);
        self::assertFalse($json['custom']);
        self::assertSame(['open' => false, 'intervals' => []], $json['days'][2], 'zlý interval vypadne');
        self::assertCount(7, $json['days']);
    }

    public function testOptions(): void
    {
        $f = $this->fields();
        self::assertSame([['a', 'A'], ['1', 'Jeden']], $f->options(['options' => ['a' => 'A', 1 => 'Jeden']]));
        self::assertSame([['3', 'C']], $f->options(['options' => fn (): array => [3 => 'C']]));
        self::assertSame([['x', '']], $f->options(['options' => ['x' => ['nie text']]]));
        self::assertSame([], $f->options([]));
    }

    public function testMeta(): void
    {
        $f = $this->fields(['currency' => 'Kč']);
        self::assertSame(
            ['key' => 'code', 'label' => 'Kód', 'type' => 'text', 'required' => true, 'help' => '<b>x</b>'],
            $f->meta(['key' => 'code', 'label' => 'Kód', 'required' => true, 'help' => '<b>x</b>', 'default' => 'z'])
        );
        self::assertSame(
            ['key' => 'n', 'label' => 'N', 'type' => 'number', 'nullable' => true, 'step' => '1', 'min' => '0',
                'suffix' => 'dní'],
            $f->meta(['key' => 'n', 'label' => 'N', 'type' => 'number', 'nullable' => true, 'step' => 1, 'min' => 0,
                'suffix' => 'dní'])
        );
        self::assertSame(
            ['key' => 't', 'label' => '', 'type' => 'textarea', 'readonly' => true, 'rows' => 2],
            $f->meta(['key' => 't', 'type' => 'textarea', 'readonly' => true, 'rows' => 2])
        );
        $select = $f->meta(['key' => 's', 'type' => 'select', 'options' => [1 => 'A']]);
        $multi  = $f->meta(['key' => 'm', 'type' => 'multi', 'options' => fn () => [1 => 'A']]);
        self::assertSame([[['1', 'A']], [['1', 'A']]], [$select['options'], $multi['options']]);
        self::assertSame('Yes', $f->meta(['key' => 'c', 'type' => 'checkbox'])['cb_label']);
        self::assertSame('Áno!', $f->meta(['key' => 'c', 'type' => 'checkbox', 'cb_label' => 'Áno!'])['cb_label']);
        self::assertSame('Kč', $f->meta(['key' => 'p', 'type' => 'money'])['currency']);
        self::assertSame('€', $this->fields()->meta(['key' => 'p', 'type' => 'money'])['currency']);
        self::assertArrayNotHasKey('html', $f->meta(['key' => 'h', 'type' => 'html', 'html' => fn () => 'x']));
    }

    /**
     * @dataProvider databases
     */
    public function testValue(string $driver): void
    {
        $t  = $this->kernel($driver, ['hours' => [1 => ['open' => true, 'intervals' => [['09:00', '17:00']]]]]);
        $db = $t->kernel->db();
        $f  = $t->kernel->get(Fields::class);
        $c  = self::insert($db);
        Fixtures::insert($db, 'coupon_service', ['coupon_id' => $c, 'service_id' => 7]);
        Fixtures::insert($db, 'coupon_service', ['coupon_id' => $c, 'service_id' => 3]);
        $pivot = ['key' => 'services', 'type' => 'multi', 'pivot' => ['coupon_service', 'coupon_id', 'service_id']];
        $ids   = $f->value($pivot, ['id' => $c]);
        sort($ids);
        self::assertSame([3, 7], $ids);
        self::assertSame([], $f->value($pivot, []));
        self::assertSame([2], $f->value($pivot + ['default' => [2]], []));
        self::assertSame('X', $f->value(['key' => 'code'], ['code' => 'X']));
        self::assertSame(1, $f->value(['key' => 'active', 'default' => 1], ['active' => null]), 'null → predvolená');
        self::assertSame('', $f->value(['key' => 'note'], []));
        $hours = $f->value(['key' => 'h', 'type' => 'hours'], ['h' => '{"custom":true,"days":{"2":{"open":true}}}']);
        self::assertSame(['custom' => true, 'days' => ['2' => ['open' => true]]], $hours);
        $hours = $f->value(['key' => 'h', 'type' => 'hours'], ['h' => '']);
        self::assertSame(
            ['custom' => false, 'days' => [1 => ['open' => true, 'intervals' => [['09:00', '17:00']]]]],
            $hours
        );
    }

    /**
     * Zľavový kód pre testy väzieb.
     */
    private static function insert(\Prenota\Core\Port\Connection $db): int
    {
        return Fixtures::insert($db, 'coupons', ['code' => 'C' . random_int(1, 999999)]);
    }
}
