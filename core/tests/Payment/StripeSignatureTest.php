<?php

/**
 * - Test overenia podpisu webhooku Stripe.
 * - Scenáre sú prevzaté z testu pluginu dev/tests/f2-vouchers.php (časť 7).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Payment;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Payment\StripeSignature;

final class StripeSignatureTest extends TestCase
{
    private const SECRET  = 'whsec_test123';
    private const PAYLOAD = '{"type":"x"}';
    private const NOW     = 1_800_000_000;

    private static function header(int $t, string $payload = self::PAYLOAD, string $secret = self::SECRET): string
    {
        return 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $payload, $secret);
    }

    public function testValid(): void
    {
        self::assertTrue(StripeSignature::verify(self::PAYLOAD, self::header(self::NOW), self::SECRET, 300, self::NOW));
    }

    public function testChangedPayload(): void
    {
        $h = self::header(self::NOW);
        self::assertFalse(StripeSignature::verify(self::PAYLOAD . ' ', $h, self::SECRET, 300, self::NOW));
    }

    public function testOldTimestamp(): void
    {
        $h = self::header(self::NOW - 1000);
        self::assertFalse(StripeSignature::verify(self::PAYLOAD, $h, self::SECRET, 300, self::NOW));
    }

    public function testOtherSecretAndMissingParts(): void
    {
        $h = self::header(self::NOW, self::PAYLOAD, 'iny');
        self::assertFalse(StripeSignature::verify(self::PAYLOAD, $h, self::SECRET, 300, self::NOW));
        self::assertFalse(StripeSignature::verify(self::PAYLOAD, '', self::SECRET, 300, self::NOW));
        self::assertFalse(StripeSignature::verify(self::PAYLOAD, self::header(self::NOW), '', 300, self::NOW));
        self::assertFalse(StripeSignature::verify(self::PAYLOAD, 't=' . self::NOW, self::SECRET, 300, self::NOW));
    }

    public function testSecondSignatureMatches(): void
    {
        $h = 't=' . self::NOW . ',v1=deadbeef,' . explode(',', self::header(self::NOW))[1];
        self::assertTrue(StripeSignature::verify(self::PAYLOAD, $h, self::SECRET, 300, self::NOW));
    }
}
