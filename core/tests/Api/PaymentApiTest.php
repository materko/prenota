<?php

/**
 * - Test obsluhy trás platieb, zľavových kódov a poukážok (PaymentApi).
 * - Volá sa cez smerovač, nech sa overí aj tabuľka trás; chybové vetvy volajú obsluhu priamo.
 * - Stripe odpovede sa podsúvajú cez TestKernel->responses.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Api;

use Prenota\Core\Api\PaymentApi;
use Prenota\Core\Api\Request;
use Prenota\Core\Api\Route;
use Prenota\Core\Api\Router;
use Prenota\Core\Domain\Booking;
use Prenota\Core\Domain\Format;
use Prenota\Core\Domain\Payments;
use Prenota\Core\DomainError;
use Prenota\Core\Http\HttpError;
use Prenota\Core\Http\HttpResponse;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Text\Url;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class PaymentApiTest extends DomainTestCase
{
    /**
     * @dataProvider databases
     */
    public function testQuoteReturnsTotalsAndAppliesCouponWithLabel(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $sid = Fixtures::insert($db, 'services', ['name' => 'Masáž', 'price' => 50]);
        Fixtures::insert($db, 'coupons', [
            'code' => 'ZLACNI10', 'type' => 'percent', 'value' => 10, 'scope' => 'all', 'active' => 1,
        ]);

        [$route, $args] = $this->findRoute($t, 'POST', '/quote');
        $req = (new Request('POST', '/quote', [], [
            'service_id' => $sid, 'addons' => [], 'codes' => ['zlacni10'], 'email' => '',
        ]))->withParams($args);
        $data = $t->kernel->get(Router::class)->handle($route, $req)->data();

        self::assertSame(50.0, $data['base']);
        self::assertSame(5.0, $data['discount']);
        self::assertSame(45.0, $data['total']);
        self::assertCount(1, $data['applied']);
        self::assertStringStartsWith('−', $data['applied'][0]['amount_label']);
        self::assertSame($t->kernel->get(Format::class)->money(45.0), $data['total_label']);
    }

    /**
     * @dataProvider databases
     */
    public function testQuoteThrowsDomainErrorWithStatus400ForInvalidService(string $driver): void
    {
        $t = $this->kernel($driver);
        [$route, $args] = $this->findRoute($t, 'POST', '/quote');
        $req = (new Request('POST', '/quote', [], ['service_id' => 999]))->withParams($args);
        try {
            $t->kernel->get(Router::class)->handle($route, $req);
            self::fail('Expected DomainError for an invalid service.');
        } catch (DomainError $e) {
            self::assertSame('rzv_input', $e->errorCode());
            self::assertSame(400, $e->status());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testManagePayReturnsStripeCheckoutRedirectUrl(string $driver): void
    {
        $t = $this->kernel($driver, [
            'online_enabled' => true, 'stripe_secret' => 'sk_test_abc', 'payment_mode' => 'full',
        ]);
        $b = $this->dueBooking($t);
        $t->responses[] = new HttpResponse(
            200,
            json_encode(['id' => 'cs_1', 'url' => 'https://checkout.stripe.com/pay/cs_1']) ?: ''
        );

        [$route, $args] = $this->findRoute($t, 'POST', '/manage/' . $b['token'] . '/pay');
        $req = (new Request('POST', '/manage/' . $b['token'] . '/pay'))->withParams($args);
        $data = $t->kernel->get(Router::class)->handle($route, $req)->data();

        self::assertSame(['redirect' => 'https://checkout.stripe.com/pay/cs_1'], $data);
    }

    /**
     * @dataProvider databases
     */
    public function testManagePayThrows404WhenTokenUnknown(string $driver): void
    {
        $t = $this->kernel($driver);
        try {
            $t->kernel->get(PaymentApi::class)->managePay(new Request('POST', '', ['token' => 'neexistuje']));
            self::fail('Expected DomainError for an unknown token.');
        } catch (DomainError $e) {
            self::assertSame('rzv_404', $e->errorCode());
            self::assertSame(404, $e->status());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testManagePayThrows400WhenOnlinePaymentNotAvailable(string $driver): void
    {
        $t = $this->kernel($driver); // bez online_enabled a bez qr_enabled.
        $b = $this->dueBooking($t);
        try {
            $t->kernel->get(PaymentApi::class)->managePay(new Request('POST', '', ['token' => $b['token']]));
            self::fail('Expected DomainError when online payment is not available.');
        } catch (DomainError $e) {
            self::assertSame('rzv_pay', $e->errorCode());
            self::assertSame(400, $e->status());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testPayRedirectRedirectsToAfterPayUrlWhenAlreadyPaid(string $driver): void
    {
        $t = $this->kernel($driver);
        $b = $this->dueBooking($t);
        $p = $t->kernel->get(Payments::class);
        $id = $p->create(['booking_id' => $b['id'], 'method' => 'cash', 'status' => 'paid', 'amount' => 10]);

        [$route, $args] = $this->findRoute($t, 'GET', '/pay/' . $id);
        $req = (new Request('GET', '/pay/' . $id, ['k' => $p->sign($id)]))->withParams($args);
        $res = $t->kernel->get(Router::class)->handle($route, $req);

        self::assertSame(303, $res->status());
        self::assertSame($t->kernel->get(Booking::class)->manageUrl($b), $res->redirectUrl());
    }

    /**
     * @dataProvider databases
     */
    public function testPayRedirectCreatesStripeCheckoutSessionWhenPending(string $driver): void
    {
        $t = $this->kernel($driver, ['stripe_secret' => 'sk_test_abc']);
        $b = $this->dueBooking($t);
        $p = $t->kernel->get(Payments::class);
        $id = $p->create(['booking_id' => $b['id'], 'method' => 'pending', 'amount' => 20]);
        $t->responses[] = new HttpResponse(
            200,
            json_encode(['id' => 'cs_2', 'url' => 'https://checkout.stripe.com/pay/cs_2']) ?: ''
        );

        [$route, $args] = $this->findRoute($t, 'GET', '/pay/' . $id);
        $req = (new Request('GET', '/pay/' . $id, ['k' => $p->sign($id)]))->withParams($args);
        $res = $t->kernel->get(Router::class)->handle($route, $req);

        self::assertSame(303, $res->status());
        self::assertSame('https://checkout.stripe.com/pay/cs_2', $res->redirectUrl());
    }

    /**
     * @dataProvider databases
     */
    public function testPayRedirectThrows404WhenSignatureInvalid(string $driver): void
    {
        $t = $this->kernel($driver);
        $p = $t->kernel->get(Payments::class);
        $id = $p->create(['booking_id' => 1, 'method' => 'pending', 'amount' => 10]);
        try {
            $t->kernel->get(PaymentApi::class)->payRedirect(
                new Request('GET', '', ['id' => (string) $id, 'k' => 'bad'])
            );
            self::fail('Expected DomainError for an invalid signature.');
        } catch (DomainError $e) {
            self::assertSame('rzv_404', $e->errorCode());
            self::assertSame(404, $e->status());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testQrPageShowsPendingInstructionsWithQrAndIban(string $driver): void
    {
        $t = $this->kernel($driver, [
            'qr_enabled' => true, 'iban' => 'SK8975000000000012345671', 'business_name' => 'Krása s.r.o.',
        ]);
        $p  = $t->kernel->get(Payments::class);
        $id = $p->create(['booking_id' => 7, 'method' => 'pending', 'amount' => 20]);

        [$route, $args] = $this->findRoute($t, 'GET', '/qr/' . $id);
        $req = (new Request('GET', '/qr/' . $id, ['k' => $p->sign($id)]))->withParams($args);
        $res = $t->kernel->get(Router::class)->handle($route, $req);

        self::assertSame(200, $res->status());
        self::assertSame(
            ['Content-Type' => 'text/html; charset=utf-8', 'X-Robots-Tag' => 'noindex'],
            $res->headers()
        );
        $body = $res->body();
        self::assertStringContainsString('Scan the QR code in your banking app.', $body);
        self::assertStringContainsString('data-qr="', $body);
        self::assertStringContainsString('IBAN', $body);
        self::assertStringContainsString($t->kernel->get(Format::class)->money(20), $body);
        self::assertStringContainsString('Krása s.r.o.', $body);
    }

    /**
     * @dataProvider databases
     */
    public function testQrPageShowsAlreadySettledMessageWhenPaid(string $driver): void
    {
        $t  = $this->kernel($driver, ['qr_enabled' => true]);
        $p  = $t->kernel->get(Payments::class);
        $id = $p->create(['voucher_id' => 3, 'method' => 'pending', 'amount' => 10, 'status' => 'paid']);

        $body = $t->kernel->get(PaymentApi::class)->qrPage(
            new Request('GET', '', ['id' => (string) $id, 'k' => $p->sign($id)])
        )->body();

        self::assertStringContainsString('This payment is already settled. Thank you.', $body);
        self::assertStringNotContainsString('data-qr="', $body);
    }

    /**
     * @dataProvider databases
     */
    public function testQrPageShowsNoLongerValidWhenCancelled(string $driver): void
    {
        $t  = $this->kernel($driver, ['qr_enabled' => true]);
        $p  = $t->kernel->get(Payments::class);
        $id = $p->create(['booking_id' => 1, 'method' => 'pending', 'amount' => 10, 'status' => 'cancelled']);

        $body = $t->kernel->get(PaymentApi::class)->qrPage(
            new Request('GET', '', ['id' => (string) $id, 'k' => $p->sign($id)])
        )->body();

        self::assertStringContainsString('This payment is no longer valid.', $body);
    }

    /**
     * @dataProvider databases
     */
    public function testQrPageThrows404WhenSignatureInvalid(string $driver): void
    {
        $t  = $this->kernel($driver, ['qr_enabled' => true]);
        $id = $t->kernel->get(Payments::class)->create(['booking_id' => 1, 'method' => 'pending', 'amount' => 10]);
        try {
            $t->kernel->get(PaymentApi::class)->qrPage(new Request('GET', '', ['id' => (string) $id, 'k' => 'bad']));
            self::fail('Expected DomainError for an invalid signature.');
        } catch (DomainError $e) {
            self::assertSame('rzv_404', $e->errorCode());
            self::assertSame(404, $e->status());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testQrPageThrows404WhenQrDisabled(string $driver): void
    {
        $t  = $this->kernel($driver); // bez qr_enabled.
        $p  = $t->kernel->get(Payments::class);
        $id = $p->create(['booking_id' => 1, 'method' => 'pending', 'amount' => 10]);
        try {
            $t->kernel->get(PaymentApi::class)->qrPage(
                new Request('GET', '', ['id' => (string) $id, 'k' => $p->sign($id)])
            );
            self::fail('Expected DomainError when qr_enabled is off.');
        } catch (DomainError $e) {
            self::assertSame('rzv_404', $e->errorCode());
            self::assertSame(404, $e->status());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testStripeReturnVerifiesSessionAndRedirectsWithPaidFlag(string $driver): void
    {
        $t = $this->kernel($driver);
        $b = $this->dueBooking($t);
        $p = $t->kernel->get(Payments::class);
        $id = $p->create(['booking_id' => $b['id'], 'method' => 'pending', 'amount' => 20]);
        $t->responses[] = new HttpResponse(200, json_encode([
            'id' => 'cs_3', 'metadata' => ['rzv_payment' => (string) $id], 'payment_status' => 'paid',
            'payment_intent' => 'pi_1',
        ]) ?: '');

        [$route, $args] = $this->findRoute($t, 'GET', '/stripe/return');
        $req = (new Request('GET', '/stripe/return', [
            'pid' => (string) $id, 'k' => $p->sign($id), 'session_id' => 'cs_3',
        ]))->withParams($args);
        $res = $t->kernel->get(Router::class)->handle($route, $req);

        self::assertSame(303, $res->status());
        self::assertSame(
            Url::withQuery($t->kernel->get(Booking::class)->manageUrl($b), ['rzv_paid' => '1']),
            $res->redirectUrl()
        );
        self::assertSame('paid', ((array) $p->get($id))['status']);
    }

    /**
     * @dataProvider databases
     */
    public function testStripeReturnThrows404WhenSignatureInvalid(string $driver): void
    {
        $t = $this->kernel($driver);
        $p = $t->kernel->get(Payments::class);
        $id = $p->create(['booking_id' => 1, 'method' => 'pending', 'amount' => 10]);
        try {
            $t->kernel->get(PaymentApi::class)->stripeReturn(
                new Request('GET', '', ['pid' => (string) $id, 'k' => 'bad'])
            );
            self::fail('Expected DomainError for an invalid signature.');
        } catch (DomainError $e) {
            self::assertSame('rzv_404', $e->errorCode());
            self::assertSame(404, $e->status());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testStripeWebhookMarksPaymentPaidAndReturnsReceivedTrue(string $driver): void
    {
        $t = $this->kernel($driver, ['stripe_webhook_secret' => 'whsec_abc']);
        $p = $t->kernel->get(Payments::class);
        $id = $p->create(['booking_id' => 1, 'method' => 'pending', 'amount' => 10]);
        $object  = [
            'payment_status' => 'paid', 'metadata' => ['rzv_payment' => (string) $id], 'payment_intent' => 'pi_9',
        ];
        $payload = json_encode(['type' => 'checkout.session.completed', 'data' => ['object' => $object]]) ?: '';
        $header = $this->stripeHeader($t, $payload, 'whsec_abc');

        [$route, $args] = $this->findRoute($t, 'POST', '/stripe/webhook');
        $req = (new Request('POST', '/stripe/webhook', [], null, ['Stripe-Signature' => $header], $payload))
            ->withParams($args);
        $data = $t->kernel->get(Router::class)->handle($route, $req)->data();

        self::assertSame(['received' => true], $data);
        self::assertSame('paid', ((array) $p->get($id))['status']);
    }

    public function testStripeWebhookThrowsOnInvalidSignature(): void
    {
        $t = new TestKernel(['stripe_webhook_secret' => 'whsec_abc']);
        try {
            $t->kernel->get(PaymentApi::class)->stripeWebhook(
                new Request('POST', '', [], null, ['Stripe-Signature' => 'garbage'], '{}')
            );
            self::fail('Expected DomainError for an invalid signature.');
        } catch (DomainError $e) {
            self::assertSame('rzv_sig', $e->errorCode());
            self::assertSame(400, $e->status());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testVoucherTypesListsActiveSellOnlineTypesWithLabels(string $driver): void
    {
        $t = $this->kernel($driver, [
            'online_enabled' => true, 'stripe_secret' => 'sk_test_abc', 'voucher_intro' => 'Vitajte',
            'voucher_terms' => 'Podmienky', 'terms_url' => 'https://firma.example/terms',
            'privacy_url' => 'https://firma.example/privacy', 'business_name' => 'Firma', 'currency' => '€',
        ]);
        $db = $t->kernel->db();
        Fixtures::insert($db, 'voucher_types', $this->voucherType50());
        Fixtures::insert(
            $db,
            'voucher_types',
            ['name' => 'Neaktívny', 'kind' => 'value', 'active' => 0, 'sell_online' => 1]
        );
        Fixtures::insert(
            $db,
            'voucher_types',
            ['name' => 'Nepredajný', 'kind' => 'value', 'active' => 1, 'sell_online' => 0]
        );
        Fixtures::insert($db, 'coupons', ['code' => 'VOUCH', 'scope' => 'all', 'active' => 1]);

        [$route, $args] = $this->findRoute($t, 'GET', '/voucher-types');
        $req = (new Request('GET', '/voucher-types'))->withParams($args);
        $data = $t->kernel->get(Router::class)->handle($route, $req)->data();

        self::assertCount(1, $data['types']);
        self::assertSame('Darček 50', $data['types'][0]['name']);
        self::assertSame($t->kernel->get(Format::class)->money(50), $data['types'][0]['price_label']);
        self::assertSame($t->kernel->get(Format::class)->money(50), $data['types'][0]['value_label']);
        self::assertSame('Vitajte', $data['intro']);
        self::assertTrue($data['online']);
        self::assertTrue($data['coupons']);
    }

    /**
     * @dataProvider databases
     */
    public function testVoucherOrderCreatesUnpaidVoucherWithPaymentInstructionsAndNoRedirect(string $driver): void
    {
        $t = $this->kernel($driver);
        $db = $t->kernel->db();
        $typeId = Fixtures::insert($db, 'voucher_types', $this->voucherType50());

        [$route, $args] = $this->findRoute($t, 'POST', '/vouchers/order');
        $req = (new Request('POST', '/vouchers/order', [], [
            'type_id' => $typeId, 'terms' => 1, 'buyer_name' => 'Jana',
            'buyer_email' => 'jana@example.com', 'pay_online' => 1,
        ]))->withParams($args);
        $data = $t->kernel->get(Router::class)->handle($route, $req)->data();

        self::assertTrue($data['ok']);
        self::assertSame('unpaid', $data['status']);
        self::assertNull($data['code'], 'kód sa vráti len pre aktívnu poukážku');
        self::assertNotNull($data['payment']);
        self::assertNull($data['redirect'], 'bez nakonfigurovaného Stripe sa nepresmeruje');
    }

    /**
     * @dataProvider databases
     */
    public function testVoucherOrderRedirectsToStripeCheckoutWhenOnlineConfigured(string $driver): void
    {
        $t = $this->kernel($driver, ['online_enabled' => true, 'stripe_secret' => 'sk_test_abc']);
        $db = $t->kernel->db();
        $typeId = Fixtures::insert($db, 'voucher_types', $this->voucherType50());
        $t->responses[] = new HttpResponse(
            200,
            json_encode(['id' => 'cs_4', 'url' => 'https://checkout.stripe.com/pay/cs_4']) ?: ''
        );

        $data = $t->kernel->get(PaymentApi::class)->voucherOrder(new Request('POST', '', [], [
            'type_id' => $typeId, 'terms' => 1, 'buyer_name' => 'Jana',
            'buyer_email' => 'jana@example.com', 'pay_online' => 1,
        ]));

        self::assertSame('https://checkout.stripe.com/pay/cs_4', $data['redirect']);
    }

    /**
     * @dataProvider databases
     */
    public function testVoucherOrderIgnoresStripeFailureAndStillReturnsOrder(string $driver): void
    {
        $t = $this->kernel($driver, ['online_enabled' => true, 'stripe_secret' => 'sk_test_abc']);
        $db = $t->kernel->db();
        $typeId = Fixtures::insert($db, 'voucher_types', $this->voucherType50());
        $t->responses[] = new HttpError('Connection refused');

        $data = $t->kernel->get(PaymentApi::class)->voucherOrder(new Request('POST', '', [], [
            'type_id' => $typeId, 'terms' => 1, 'buyer_name' => 'Jana',
            'buyer_email' => 'jana@example.com', 'pay_online' => 1,
        ]));

        self::assertTrue($data['ok']);
        self::assertNull($data['redirect'], 'originál ticho ignoruje zlyhanie Stripe pri objednávke poukážky');
    }

    public function testVoucherOrderThrowsOnHoneypotOrMissingTerms(): void
    {
        $t = new TestKernel();
        $api = $t->kernel->get(PaymentApi::class);
        try {
            $api->voucherOrder(new Request('POST', '', [], ['website' => 'spam']));
            self::fail('Expected DomainError for the honeypot field.');
        } catch (DomainError $e) {
            self::assertSame('rzv_spam', $e->errorCode());
            self::assertSame(400, $e->status());
        }
        try {
            $api->voucherOrder(new Request('POST', '', [], []));
            self::fail('Expected DomainError for missing terms.');
        } catch (DomainError $e) {
            self::assertSame('rzv_input', $e->errorCode());
            self::assertSame(400, $e->status());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testAdminPaymentCreatesPaidPaymentAndCancelsPendingOnes(string $driver): void
    {
        $t = $this->kernel($driver);
        $b = $this->dueBooking($t);
        $pending = $t->kernel->get(Payments::class)->create([
            'booking_id' => $b['id'], 'method' => 'pending', 'amount' => 20,
        ]);

        [$route, $args] = $this->findRoute($t, 'POST', '/admin/payments');
        $req = (new Request('POST', '/admin/payments', [], [
            'booking_id' => $b['id'], 'amount' => 20, 'method' => 'cash', 'note' => 'na mieste',
        ]))->withParams($args);
        $data = $t->kernel->get(Router::class)->handle($route, $req)->data();

        self::assertSame('paid', $data['status']);
        self::assertSame('cash', $data['method']);
        self::assertSame('cancelled', ((array) $t->kernel->get(Payments::class)->get($pending))['status']);
    }

    public function testAdminPaymentThrowsWhenAmountMissingAndNoTarget(): void
    {
        $api = (new TestKernel())->kernel->get(PaymentApi::class);
        try {
            $api->adminPayment(new Request('POST', '', [], ['amount' => 0]));
            self::fail('Expected DomainError when no amount or target is given.');
        } catch (DomainError $e) {
            self::assertSame('rzv_input', $e->errorCode());
            self::assertSame(400, $e->status());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testAdminPaymentPaidMarksPendingPaymentPaid(string $driver): void
    {
        $t = $this->kernel($driver);
        $b = $this->dueBooking($t);
        $id = $t->kernel->get(Payments::class)->create([
            'booking_id' => $b['id'], 'method' => 'pending', 'amount' => 20,
        ]);

        $path = '/admin/payments/' . $id . '/paid';
        [$route, $args] = $this->findRoute($t, 'POST', $path);
        $req = (new Request('POST', $path, [], ['method' => 'transfer']))->withParams($args);
        $data = $t->kernel->get(Router::class)->handle($route, $req)->data();

        self::assertSame('paid', $data['status']);
        self::assertSame('transfer', $data['method']);
    }

    /**
     * @dataProvider databases
     */
    public function testAdminPaymentPaidThrows404WhenMissing(string $driver): void
    {
        $t = $this->kernel($driver);
        try {
            $t->kernel->get(PaymentApi::class)->adminPaymentPaid(new Request('POST', '', ['id' => '999']));
            self::fail('Expected DomainError for an unknown payment.');
        } catch (DomainError $e) {
            self::assertSame('rzv_404', $e->errorCode());
            self::assertSame(404, $e->status());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testAdminVoucherPaidMarksPendingPaymentPaidWhenItExists(string $driver): void
    {
        $t = $this->kernel($driver);
        $db = $t->kernel->db();
        $vid = Fixtures::insert($db, 'vouchers', ['status' => 'unpaid', 'kind' => 'value', 'balance' => 0]);
        $t->kernel->get(Payments::class)->create(['voucher_id' => $vid, 'method' => 'pending', 'amount' => 30]);

        [$route, $args] = $this->findRoute($t, 'POST', '/admin/vouchers/' . $vid . '/paid');
        $req = (new Request('POST', '/admin/vouchers/' . $vid . '/paid'))->withParams($args);
        $data = $t->kernel->get(Router::class)->handle($route, $req)->data();

        self::assertSame('active', $data['status'], 'zaplatenie čakajúcej platby aktivuje poukážku');
    }

    /**
     * @dataProvider databases
     */
    public function testAdminVoucherPaidActivatesDirectlyWhenNoPendingPayment(string $driver): void
    {
        $t = $this->kernel($driver);
        $db = $t->kernel->db();
        $vid = Fixtures::insert($db, 'vouchers', ['status' => 'unpaid', 'kind' => 'value', 'balance' => 0]);

        $data = $t->kernel->get(PaymentApi::class)->adminVoucherPaid(new Request('POST', '', ['id' => (string) $vid]));

        self::assertSame('active', $data['status']);
    }

    /**
     * @dataProvider databases
     */
    public function testAdminVoucherPaidThrows404WhenMissing(string $driver): void
    {
        $t = $this->kernel($driver);
        try {
            $t->kernel->get(PaymentApi::class)->adminVoucherPaid(new Request('POST', '', ['id' => '999']));
            self::fail('Expected DomainError for an unknown voucher.');
        } catch (DomainError $e) {
            self::assertSame('rzv_404', $e->errorCode());
            self::assertSame(404, $e->status());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testPaymentBlockNullWhenNothingDueOrStatusFinal(string $driver): void
    {
        $t = $this->kernel($driver, ['qr_enabled' => true, 'iban' => 'SK8975000000000012345671']);
        $api = $t->kernel->get(PaymentApi::class);
        $paid = $this->dueBooking($t, ['paid' => 20]);
        self::assertNull($api->paymentBlock($paid), 'nič sa nedoplatí');
        $cancelled = $this->dueBooking($t, ['status' => 'cancelled']);
        self::assertNull($api->paymentBlock($cancelled), 'zrušená rezervácia sa už nemá platiť');
    }

    /**
     * @dataProvider databases
     */
    public function testPaymentBlockNullWhenNoPaymentMethodConfigured(string $driver): void
    {
        $t = $this->kernel($driver);
        $b = $this->dueBooking($t);
        self::assertNull($t->kernel->get(PaymentApi::class)->paymentBlock($b));
    }

    /**
     * @dataProvider databases
     */
    public function testPaymentBlockReturnsInstructionsWithRequiredFlagAndExpiry(string $driver): void
    {
        $t = $this->kernel($driver, ['qr_enabled' => true, 'iban' => 'SK8975000000000012345671']);
        $b = $this->dueBooking($t, ['status' => 'awaiting_payment', 'expires_at' => '2027-04-01 10:15:00']);
        $ins = $t->kernel->get(PaymentApi::class)->paymentBlock($b);

        self::assertNotNull($ins);
        self::assertTrue($ins['required']);
        self::assertSame('10:15', $ins['expires']);
        self::assertSame($t->kernel->get(Format::class)->money($ins['amount']), $ins['amount_label']);
    }

    /**
     * @dataProvider databases
     */
    public function testCodesEnabledReflectsActiveCouponsAndVouchers(string $driver): void
    {
        $t = $this->kernel($driver);
        $api = $t->kernel->get(PaymentApi::class);
        self::assertFalse($api->codesEnabled());

        $db = $t->kernel->db();
        Fixtures::insert($db, 'coupons', ['code' => 'ONLYVOUCH', 'scope' => 'vouchers', 'active' => 1]);
        self::assertFalse($api->codesEnabled(), 'kód pre poukážky sa do formulára rezervácie nepočíta');

        Fixtures::insert($db, 'coupons', ['code' => 'ALLSCOPE', 'scope' => 'all', 'active' => 1]);
        self::assertTrue($api->codesEnabled());

        $t2 = $this->kernel($driver);
        Fixtures::insert($t2->kernel->db(), 'vouchers', ['status' => 'active', 'kind' => 'value', 'balance' => 10]);
        self::assertTrue($t2->kernel->get(PaymentApi::class)->codesEnabled());
    }

    /**
     * Trasa a parametre z cesty (overí aj tabuľku trás); zlyhá, ak trasa neexistuje.
     *
     * @return array{0:Route,1:array<string,string>}
     */
    private function findRoute(TestKernel $t, string $method, string $path): array
    {
        $found = $t->kernel->get(Router::class)->find($method, $path);
        self::assertNotNull($found, "Trasa neexistuje: $method $path");
        return $found;
    }

    /**
     * Typ poukážky na 50 (hodnotová, aktívna, na predaj online).
     *
     * @return array<string,scalar|null>
     */
    private function voucherType50(): array
    {
        return [
            'name' => 'Darček 50', 'kind' => 'value', 'value' => 50, 'price' => 50, 'active' => 1, 'sell_online' => 1,
        ];
    }

    /**
     * Rezervácia s nedoplatkom 20 (cena 20, nič nezaplatené).
     *
     * @param array<string,mixed> $extra Stĺpce, ktoré prepíšu predvolené hodnoty.
     * @return array<string,mixed>
     */
    private function dueBooking(TestKernel $t, array $extra = []): array
    {
        $db  = $t->kernel->db();
        $sid = Fixtures::insert($db, 'services', ['name' => 'Masáž', 'price' => 20]);
        $cid = Fixtures::insert($db, 'customers', ['email' => 'jana@example.com']);
        $bid = Fixtures::insert($db, 'bookings', array_merge([
            'customer_id' => $cid, 'service_id' => $sid, 'status' => 'confirmed',
            'price' => 20, 'paid' => 0, 'start_at' => '2027-04-01 10:00:00',
            'token' => $t->kernel->get(Booking::class)->token(),
        ], $extra));
        return (array) $t->kernel->get(Booking::class)->get($bid);
    }

    /**
     * Zostaví platnú hlavičku Stripe-Signature pre aktuálny čas jadra.
     */
    private function stripeHeader(TestKernel $t, string $payload, string $secret): string
    {
        $time = $t->kernel->clock()->now();
        return 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $payload, $secret);
    }
}
