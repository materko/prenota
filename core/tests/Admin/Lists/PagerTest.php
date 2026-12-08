<?php

/**
 * - Test stránkovania: rovnaké položky ako paginate_links WordPressu (koniec 1, okolie 2, bodky).
 * - Overuje aj stranu za poslednou stranou, ktorú WordPress neopraví.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Admin\Lists;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Admin\Lists\Pager;

final class PagerTest extends TestCase
{
    private const TEXTS = ['« Prev', 'Next »'];

    /**
     * Položky ako krátky zápis: < a > sú odkazy späť a ďalej, [n] aktuálna strana, … bodky.
     */
    private static function brief(int $current, int $total): string
    {
        return implode(' ', array_map(static function (array $p): string {
            return match ($p['kind']) {
                'prev'    => '<' . $p['page'],
                'next'    => '>' . $p['page'],
                'current' => '[' . $p['page'] . ']',
                'dots'    => '…',
                default   => (string) $p['page'],
            };
        }, Pager::links($current, $total, self::TEXTS)));
    }

    public function testFewerThanTwoPagesHasNoLinks(): void
    {
        self::assertSame([], Pager::links(1, 1, self::TEXTS));
        self::assertSame([], Pager::links(1, 0, self::TEXTS));
    }

    public function testItemsMatchPaginateLinks(): void
    {
        self::assertSame('[1] 2 >2', self::brief(1, 2));
        self::assertSame('<1 1 [2]', self::brief(2, 2));
        self::assertSame('<4 1 … 3 4 [5] 6 7 … 10 >6', self::brief(5, 10));
        self::assertSame('[1] 2 3 … 10 >2', self::brief(1, 10));
        self::assertSame('<9 1 … 8 9 [10]', self::brief(10, 10));
        self::assertSame('<8 1 2', self::brief(9, 2), 'strana za koncom: odkaz späť, bez ďalšej strany');
    }

    public function testTextsAndShape(): void
    {
        self::assertSame([
            ['kind' => 'prev', 'page' => 1, 'text' => '« Prev'],
            ['kind' => 'page', 'page' => 1, 'text' => '1'],
            ['kind' => 'current', 'page' => 2, 'text' => '2'],
            ['kind' => 'page', 'page' => 3, 'text' => '3'],
            ['kind' => 'next', 'page' => 3, 'text' => 'Next »'],
        ], Pager::links(2, 3, self::TEXTS));
        self::assertSame(['kind' => 'dots', 'page' => null, 'text' => '…'], Pager::links(1, 5, self::TEXTS)[3]);
    }
}
