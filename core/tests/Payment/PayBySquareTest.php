<?php

/**
 * - Test kódovača PAY by square v jadre.
 * - Očakávané hodnoty v fixtures/paybysquare.json vytvoril plugin 0.6.0 (pred presunom do jadra).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Payment;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Payment\PayBySquare;
use Prenota\Core\Text\Ascii;

final class PayBySquareTest extends TestCase
{
    /**
     * @return array<string,mixed>
     */
    private static function fixture(): array
    {
        $json = (string) file_get_contents(dirname(__DIR__) . '/fixtures/paybysquare.json');
        $data = json_decode($json, true);
        self::assertIsArray($data);
        return $data;
    }

    public function testEncodeMatchesPlugin(): void
    {
        foreach (self::fixture()['encode'] as $case) {
            self::assertSame($case['qr'], PayBySquare::encode($case['in']));
        }
    }

    public function testCleanMatchesWordPress(): void
    {
        foreach (self::fixture()['clean'] as $case) {
            self::assertSame($case['out'], PayBySquare::clean($case['in'], 140));
        }
    }

    public function testCleanCutsLength(): void
    {
        self::assertSame('abc', PayBySquare::clean('  abcdef ', 3));
    }

    public function testIban(): void
    {
        foreach (self::fixture()['iban'] as $case) {
            self::assertSame($case['ok'], PayBySquare::ibanValid($case['in']), $case['in']);
        }
    }

    public function testAmount(): void
    {
        foreach (self::fixture()['amount'] as [$in, $out]) {
            self::assertSame($out, PayBySquare::amount((float) $in));
        }
    }

    public function testAsciiKeepsOtherCharacters(): void
    {
        self::assertSame('Zlty kon 12 E', Ascii::fold('Žltý kôň 12 €'));
        self::assertSame('„x“', Ascii::fold('„x“'));
    }
}
