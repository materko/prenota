<?php

/**
 * - Test šifrovania hesiel a tokenov.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Security;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Security\Secrets;

final class SecretsTest extends TestCase
{
    public function testRoundTrip(): void
    {
        $s      = new Secrets('test-secret');
        $stored = $s->encrypt('heslo k CalDAV');
        self::assertStringStartsWith(Secrets::PREFIX, $stored);
        self::assertStringNotContainsString('heslo', $stored);
        self::assertSame('heslo k CalDAV', $s->decrypt($stored));
        self::assertNotSame($stored, $s->encrypt('heslo k CalDAV'), 'každé šifrovanie má iný nonce');
    }

    public function testEmptyAndInvalid(): void
    {
        $s = new Secrets('test-secret');
        self::assertSame(hash_hmac('sha256', 'rzv-pay-5', 'test-secret'), $s->hmac('rzv-pay-5'));
        self::assertSame('', $s->encrypt(''));
        self::assertSame('', $s->decrypt(''));
        self::assertSame('', $s->decrypt('bez-prefixu'));
        self::assertSame('', $s->decrypt(Secrets::PREFIX . '!!!'));
        self::assertSame('', $s->decrypt(Secrets::PREFIX . base64_encode('krátke')));
    }

    public function testOtherKeyCannotDecrypt(): void
    {
        $stored = (new Secrets('a'))->encrypt('token');
        self::assertSame('', (new Secrets('b'))->decrypt($stored));
    }

    public function testTamperedText(): void
    {
        $s      = new Secrets('test-secret');
        $stored = $s->encrypt('token');
        $raw    = (string) base64_decode(substr($stored, strlen(Secrets::PREFIX)), true);
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);
        self::assertSame('', $s->decrypt(Secrets::PREFIX . base64_encode($raw)));
    }

    public function testEmptySecretIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Secrets('');
    }
}
