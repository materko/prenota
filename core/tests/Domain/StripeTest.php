<?php

/**
 * - Test Stripe Checkout (vytvorenie session, overenie po návrate, webhook, podpis).
 * - HTTP odpovede Stripe sa podsúvajú cez TestKernel->responses, požiadavky sa čítajú z ->requests.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Domain;

use Prenota\Core\Domain\Payments;
use Prenota\Core\Domain\Stripe;
use Prenota\Core\DomainError;
use Prenota\Core\Http\HttpError;
use Prenota\Core\Http\HttpResponse;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class StripeTest extends DomainTestCase
{
    public function testConfiguredAndTestMode(): void
    {
        self::assertTrue($this->stripe(['stripe_secret' => 'sk_test_abc'])->configured());
        self::assertTrue($this->stripe(['stripe_secret' => 'rk_live_abc'])->configured());
        self::assertFalse($this->stripe(['stripe_secret' => 'whsec_abc'])->configured());
        self::assertFalse($this->stripe([])->configured());
        self::assertTrue($this->stripe(['stripe_secret' => 'sk_test_abc'])->testMode());
        self::assertFalse($this->stripe(['stripe_secret' => 'sk_live_abc'])->testMode());
    }

    /**
     * @dataProvider databases
     */
    public function testCheckoutThrowsWhenPaymentAlreadyProcessed(string $driver): void
    {
        $t = $this->kernel($driver);
        $p = $t->kernel->get(Payments::class);
        $id = $p->create(['booking_id' => 1, 'method' => 'stripe', 'status' => 'paid', 'amount' => 10]);
        $this->expectCheckoutError($t, (array) $p->get($id), 'rzv_pay', 'Payment has already been processed.');
    }

    /**
     * @dataProvider databases
     */
    public function testCheckoutThrowsWhenBookingMissingOrInvalid(string $driver): void
    {
        $t = $this->kernel($driver);
        $p = $t->kernel->get(Payments::class);
        $id = $p->create(['booking_id' => 999, 'method' => 'pending', 'amount' => 10]);
        $this->expectCheckoutError($t, (array) $p->get($id), 'rzv_pay', 'Booking is no longer valid.');
    }

    /**
     * @dataProvider databases
     */
    public function testCheckoutThrowsWhenVoucherMissingOrInvalid(string $driver): void
    {
        $t = $this->kernel($driver);
        $p = $t->kernel->get(Payments::class);
        $id = $p->create(['voucher_id' => 999, 'method' => 'pending', 'amount' => 10]);
        $this->expectCheckoutError($t, (array) $p->get($id), 'rzv_pay', 'Voucher is no longer available for payment.');
    }

    /**
     * @dataProvider databases
     */
    public function testCheckoutBuildsSessionForBookingAndStoresProviderRef(string $driver): void
    {
        $t   = $this->kernel($driver, ['stripe_secret' => 'sk_test_abc']);
        $db  = $t->kernel->db();
        $sid = Fixtures::insert($db, 'services', ['name' => 'Masáž']);
        $cid = Fixtures::insert($db, 'customers', ['email' => 'jana@example.com']);
        $bid = Fixtures::insert($db, 'bookings', [
            'customer_id' => $cid, 'service_id' => $sid, 'status' => 'confirmed', 'start_at' => '2027-04-01 10:00:00',
        ]);
        $p  = $t->kernel->get(Payments::class);
        $id = $p->create(['booking_id' => $bid, 'method' => 'pending', 'amount' => '19.90']);

        $session = ['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/pay/cs_test_1'];
        $t->responses[] = new HttpResponse(200, json_encode($session) ?: '');

        $s   = $t->kernel->get(Stripe::class);
        $url = $s->checkout((array) $p->get($id));
        self::assertSame('https://checkout.stripe.com/pay/cs_test_1', $url);
        self::assertSame('cs_test_1', ((array) $p->get($id))['provider_ref']);

        self::assertCount(1, $t->requests);
        [$method, $reqUrl, $opts] = $t->requests[0];
        self::assertSame('POST', $method);
        self::assertStringContainsString('checkout/sessions', $reqUrl);
        self::assertSame('Bearer sk_test_abc', $opts['headers']['Authorization']);
        self::assertSame((string) $id, $opts['body']['metadata[rzv_payment]']);
        self::assertSame('rzv-' . $id, $opts['body']['client_reference_id']);
        self::assertSame(1990, $opts['body']['line_items[0][price_data][unit_amount]']);
        self::assertSame('jana@example.com', $opts['body']['customer_email']);
    }

    /**
     * @dataProvider databases
     */
    public function testCheckoutBuildsSessionForVoucher(string $driver): void
    {
        $t   = $this->kernel($driver, ['stripe_secret' => 'sk_test_abc']);
        $db  = $t->kernel->db();
        $vid = Fixtures::insert($db, 'vouchers', [
            'status' => 'unpaid', 'name' => 'Darček', 'buyer_email' => 'jana@example.com',
        ]);
        $p   = $t->kernel->get(Payments::class);
        $id  = $p->create(['voucher_id' => $vid, 'method' => 'pending', 'amount' => 10]);

        $session = ['id' => 'cs_test_2', 'url' => 'https://checkout.stripe.com/pay/cs_test_2'];
        $t->responses[] = new HttpResponse(200, json_encode($session) ?: '');

        $s   = $t->kernel->get(Stripe::class);
        $url = $s->checkout((array) $p->get($id));
        self::assertSame('https://checkout.stripe.com/pay/cs_test_2', $url);
    }

    /**
     * @dataProvider databases
     */
    public function testCheckoutConnectionErrorThrowsDomainError(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $sid = Fixtures::insert($db, 'services', ['name' => 'Masáž']);
        $cid = Fixtures::insert($db, 'customers', ['email' => 'jana@example.com']);
        $bid = Fixtures::insert($db, 'bookings', [
            'customer_id' => $cid, 'service_id' => $sid, 'status' => 'confirmed',
        ]);
        $p   = $t->kernel->get(Payments::class);
        $id  = $p->create(['booking_id' => $bid, 'method' => 'pending', 'amount' => 10]);

        $t->responses[] = new HttpError('Connection refused');
        try {
            $t->kernel->get(Stripe::class)->checkout((array) $p->get($id));
            self::fail('Expected DomainError when the HTTP connection fails.');
        } catch (DomainError $e) {
            self::assertSame('http_request_failed', $e->errorCode());
            self::assertSame('Connection refused', $e->getMessage());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testCheckoutStripeApiErrorThrowsDomainError(string $driver): void
    {
        $t   = $this->kernel($driver, ['stripe_secret' => 'sk_test_abc']);
        $db  = $t->kernel->db();
        $sid = Fixtures::insert($db, 'services', ['name' => 'Masáž']);
        $cid = Fixtures::insert($db, 'customers', ['email' => 'jana@example.com']);
        $bid = Fixtures::insert($db, 'bookings', [
            'customer_id' => $cid, 'service_id' => $sid, 'status' => 'confirmed',
        ]);
        $p   = $t->kernel->get(Payments::class);
        $id  = $p->create(['booking_id' => $bid, 'method' => 'pending', 'amount' => 10]);

        $error = ['error' => ['message' => 'Card declined']];
        $t->responses[] = new HttpResponse(402, json_encode($error) ?: '');
        try {
            $t->kernel->get(Stripe::class)->checkout((array) $p->get($id));
            self::fail('Expected DomainError on Stripe HTTP error response.');
        } catch (DomainError $e) {
            self::assertSame('rzv_stripe', $e->errorCode());
            self::assertSame('Stripe: Card declined', $e->getMessage());
        }
    }

    public function testVerifySessionRejectsInvalidSessionIdFormat(): void
    {
        $t = new TestKernel();
        $s = $t->kernel->get(Stripe::class);
        self::assertFalse($s->verifySession(['id' => 1], 'not-a-session-id'));
        self::assertSame([], $t->requests, 'neplatný formát sa neposiela na Stripe API');
    }

    /**
     * @dataProvider databases
     */
    public function testVerifySessionMarksPaidWhenMetadataMatchesAndStatusPaid(string $driver): void
    {
        $t  = $this->kernel($driver);
        $p  = $t->kernel->get(Payments::class);
        $id = $p->create(['booking_id' => 1, 'method' => 'pending', 'amount' => 10]);

        $t->responses[] = new HttpResponse(200, json_encode([
            'id' => 'cs_test_1', 'metadata' => ['rzv_payment' => (string) $id], 'payment_status' => 'paid',
            'payment_intent' => 'pi_1',
        ]) ?: '');

        $s = $t->kernel->get(Stripe::class);
        self::assertTrue($s->verifySession((array) $p->get($id), 'cs_test_1'));
        self::assertSame('paid', ((array) $p->get($id))['status']);
        self::assertSame('pi_1', ((array) $p->get($id))['provider_ref']);
    }

    /**
     * @dataProvider databases
     */
    public function testVerifySessionReturnsFalseWhenMetadataDoesNotMatch(string $driver): void
    {
        $t  = $this->kernel($driver);
        $p  = $t->kernel->get(Payments::class);
        $id = $p->create(['booking_id' => 1, 'method' => 'pending', 'amount' => 10]);
        $t->responses[] = new HttpResponse(200, json_encode([
            'metadata' => ['rzv_payment' => 'other'], 'payment_status' => 'paid',
        ]) ?: '');
        self::assertFalse($t->kernel->get(Stripe::class)->verifySession((array) $p->get($id), 'cs_test_1'));
        self::assertSame('pending', ((array) $p->get($id))['status']);
    }

    /**
     * @dataProvider databases
     */
    public function testVerifySessionReturnsFalseWhenNotPaidOrOnHttpError(string $driver): void
    {
        $t  = $this->kernel($driver);
        $p  = $t->kernel->get(Payments::class);
        $id = $p->create(['booking_id' => 1, 'method' => 'pending', 'amount' => 10]);
        $t->responses[] = new HttpResponse(200, json_encode([
            'metadata' => ['rzv_payment' => (string) $id], 'payment_status' => 'unpaid',
        ]) ?: '');
        self::assertFalse($t->kernel->get(Stripe::class)->verifySession((array) $p->get($id), 'cs_test_1'));

        $t->responses[] = new HttpError('timeout');
        self::assertFalse($t->kernel->get(Stripe::class)->verifySession((array) $p->get($id), 'cs_test_2'));
    }

    public function testWebhookThrowsOnInvalidSignature(): void
    {
        $t = new TestKernel(['stripe_webhook_secret' => 'whsec_abc']);
        $s = $t->kernel->get(Stripe::class);
        try {
            $s->webhook('{}', 'garbage');
            self::fail('Expected DomainError for an invalid Stripe-Signature header.');
        } catch (DomainError $e) {
            self::assertSame('rzv_sig', $e->errorCode());
            self::assertSame(400, $e->status());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testWebhookMarksMatchingPaymentAsPaid(string $driver): void
    {
        $t      = $this->kernel($driver, ['stripe_webhook_secret' => 'whsec_abc']);
        $p      = $t->kernel->get(Payments::class);
        $id     = $p->create(['booking_id' => 1, 'method' => 'pending', 'amount' => 10]);
        $object  = [
            'payment_status' => 'paid', 'metadata' => ['rzv_payment' => (string) $id], 'payment_intent' => 'pi_9',
        ];
        $payload = json_encode(['type' => 'checkout.session.completed', 'data' => ['object' => $object]]) ?: '';
        $header  = $this->stripeHeader($t, $payload, 'whsec_abc');

        $s   = $t->kernel->get(Stripe::class);
        $out = $s->webhook($payload, $header);
        self::assertSame(['received' => true], $out);
        self::assertSame('paid', ((array) $p->get($id))['status']);
        self::assertSame('pi_9', ((array) $p->get($id))['provider_ref']);
    }

    /**
     * @dataProvider databases
     */
    public function testWebhookIgnoresUnrelatedEventTypesAndUnknownPaymentId(string $driver): void
    {
        $t = $this->kernel($driver, ['stripe_webhook_secret' => 'whsec_abc']);
        $s = $t->kernel->get(Stripe::class);

        $unrelated = ['type' => 'payment_intent.created', 'data' => ['object' => ['payment_status' => 'paid']]];
        $payload   = json_encode($unrelated) ?: '';
        $header1   = $this->stripeHeader($t, $payload, 'whsec_abc');
        self::assertSame(['received' => true], $s->webhook($payload, $header1));

        $payload2 = json_encode([
            'type' => 'checkout.session.completed',
            'data' => ['object' => ['payment_status' => 'paid', 'metadata' => ['rzv_payment' => '999999']]],
        ]) ?: '';
        self::assertSame(['received' => true], $s->webhook($payload2, $this->stripeHeader($t, $payload2, 'whsec_abc')));
    }

    public function testVerifySignatureUsesKernelClockAsNow(): void
    {
        $t       = new TestKernel();
        $s       = $t->kernel->get(Stripe::class);
        $payload = '{"a":1}';
        $header  = $this->stripeHeader($t, $payload, 'whsec_abc');
        self::assertTrue($s->verifySignature($payload, $header, 'whsec_abc'));
        self::assertFalse($s->verifySignature($payload, $header, 'wrong-secret'));
        self::assertFalse($s->verifySignature($payload, 'garbage', 'whsec_abc'));
    }

    /**
     * @param array<string,mixed> $config
     */
    private function stripe(array $config): Stripe
    {
        return (new TestKernel($config))->kernel->get(Stripe::class);
    }

    /**
     * Zostaví platnú hlavičku Stripe-Signature pre aktuálny čas jadra.
     */
    private function stripeHeader(TestKernel $t, string $payload, string $secret): string
    {
        $time = $t->kernel->clock()->now();
        return 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $payload, $secret);
    }

    /**
     * @param array<string,mixed> $p
     */
    private function expectCheckoutError(TestKernel $t, array $p, string $code, string $message): void
    {
        try {
            $t->kernel->get(Stripe::class)->checkout($p);
            self::fail('Expected DomainError.');
        } catch (DomainError $e) {
            self::assertSame($code, $e->errorCode());
            self::assertSame($message, $e->getMessage());
        }
    }
}
