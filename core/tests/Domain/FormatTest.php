<?php

/**
 * - Test formátu sumy a dátumu domény.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Domain;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Domain\Format;
use Prenota\Core\Tests\TestKernel;

final class FormatTest extends TestCase
{
    public function testMoney(): void
    {
        $f = (new TestKernel(['currency' => 'Kč']))->kernel->get(Format::class);
        self::assertSame('12,50 Kč', $f->money('12.5'));
        self::assertSame('1 234,00 Kč', $f->money(1234));
        self::assertSame('0,00 Kč', $f->money('x'));
        self::assertSame('0,00 €', (new TestKernel())->kernel->get(Format::class)->money(null));
    }

    public function testDateAndTimestamp(): void
    {
        $f  = (new TestKernel())->kernel->get(Format::class);
        $ts = $f->ts('2027-03-10 14:00:00');
        self::assertSame(1804683600, $ts);
        self::assertSame('10. 3. 2027 14:00', $f->date('j. n. Y H:i', $ts));
    }

    public function testServiceIsSingleton(): void
    {
        $k = (new TestKernel())->kernel;
        self::assertSame($k->get(Format::class), $k->get(Format::class));
    }
}
