<?php

/**
 * - Test zostavenia jadra, miestneho času a funkcií prekladu.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Kernel;
use Prenota\Core\Port\Translator;
use Prenota\Core\Security\Secrets;

use function Prenota\Core\__;
use function Prenota\Core\_n;
use function Prenota\Core\_nx;
use function Prenota\Core\_x;

final class KernelTest extends TestCase
{
    protected function tearDown(): void
    {
        Kernel::reset();
    }

    public function testBootAndInstance(): void
    {
        self::assertFalse(Kernel::booted());
        $t = new TestKernel();
        self::assertSame($t->kernel, Kernel::boot($t->kernel));
        self::assertTrue(Kernel::booted());
        self::assertSame($t->kernel, Kernel::instance());
        Kernel::reset();
        $this->expectException(\LogicException::class);
        Kernel::instance();
    }

    public function testPortsAreReturned(): void
    {
        $t = new TestKernel(['currency' => 'EUR']);
        $k = $t->kernel;
        self::assertSame($t->clock, $k->clock());
        self::assertSame('EUR', $k->config()->get('currency'));
        self::assertSame($t, $k->mail());
        self::assertSame($t, $k->http());
        self::assertSame('https://firma.example/', $k->urls()->home());
        self::assertTrue($k->actor()->role() === 'guest');
        $k->cache()->set('a', 1, 60);
        self::assertSame(1, $k->cache()->get('a'));
        $seen = [];
        $k->events()->listen('x', function (int $n) use (&$seen): void {
            $seen[] = $n;
        });
        $k->events()->dispatch('x', 5);
        self::assertSame([5], $seen);
        self::assertSame('en_US', $k->translator()->locale());
    }

    public function testSecretsUseAppKey(): void
    {
        $k = (new TestKernel())->kernel;
        self::assertSame($k->secrets(), $k->secrets(), 'jeden objekt');
        $stored = $k->secrets()->encrypt('heslo');
        self::assertSame('heslo', (new Secrets('test-secret'))->decrypt($stored));
    }

    public function testLocalTime(): void
    {
        $t = new TestKernel();
        self::assertSame('2027-03-10 14:00:00', $t->kernel->localNow());
        self::assertSame('10.03.2027', $t->kernel->localNow('d.m.Y'));
        // Letný čas: 28. 3. 2027 o 1:00 UTC je 3:00 miestneho času.
        $ts = (new \DateTimeImmutable('2027-03-28 01:00:00', new \DateTimeZone('UTC')))->getTimestamp();
        self::assertSame('2027-03-28 03:00:00', $t->kernel->localTime($ts));
    }

    public function testTranslationFunctionsWithoutKernel(): void
    {
        self::assertSame('Booking', __('Booking', 'rezervacie'));
        self::assertSame('Date', _x('Date', 'column', 'rezervacie'));
        self::assertSame('1 booking', _n('1 booking', '%d bookings', 1, 'rezervacie'));
        self::assertSame('%d bookings', _nx('%d booking', '%d bookings', 3, 'list', 'rezervacie'));
    }

    public function testTranslationFunctionsUseTranslator(): void
    {
        $tr = new class implements Translator {
            /** @var list<string> */
            public array $calls = [];

            public function translate(string $text, string $context = ''): string
            {
                $this->calls[] = $context;
                return 'sk:' . $text;
            }

            public function plural(string $single, string $plural, int $number, string $context = ''): string
            {
                $this->calls[] = $context;
                return 'sk' . $number . ':' . $single;
            }

            public function locale(): string
            {
                return 'sk_SK';
            }

            public function siteLocale(): string
            {
                return 'sk_SK';
            }

            public function withLocale(string $locale, callable $callback): mixed
            {
                return $callback();
            }
        };
        Kernel::boot((new TestKernel([], $tr))->kernel);
        self::assertSame('sk:Booking', __('Booking', 'rezervacie'));
        self::assertSame('sk:Date', _x('Date', 'column', 'rezervacie'));
        self::assertSame('sk2:a', _n('a', 'b', 2, 'rezervacie'));
        self::assertSame('sk5:a', _nx('a', 'b', 5, 'list', 'rezervacie'));
        self::assertSame(['', 'column', '', 'list'], $tr->calls);
    }
}
