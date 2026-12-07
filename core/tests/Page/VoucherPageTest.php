<?php

/**
 * - Test stránky poukážky na tlač (VoucherPage): stav, hlavičky a kľúčové časti tela.
 * - Znak po znaku zhodu s pôvodnou šablónou overí hlavný agent snímkou (dev/tests/f11-pages.sh).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Page;

use Prenota\Core\Domain\Payments;
use Prenota\Core\Page\VoucherPage;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;

final class VoucherPageTest extends DomainTestCase
{
    /**
     * @dataProvider databases
     */
    public function testRenderReturnsNullForUnknownToken(string $driver): void
    {
        $t = $this->kernel($driver);
        self::assertNull($t->kernel->get(VoucherPage::class)->render('neexistujuci-token-xxxxxxx'));
    }

    /**
     * @dataProvider databases
     */
    public function testRenderActiveValueVoucherShowsCodeAndEscapesRecipientAndMessage(string $driver): void
    {
        $t = $this->kernel($driver, [
            'business_name' => 'Krása s.r.o.', 'color_primary' => '#ff0000', 'voucher_terms' => 'Podmienky.',
        ]);
        $db    = $t->kernel->db();
        $token = 'tok' . bin2hex(random_bytes(12));
        Fixtures::insert($db, 'vouchers', [
            'token' => $token, 'code' => 'DAR-AAAA-BBBB', 'kind' => 'value', 'name' => 'Darček 50',
            'status' => 'active', 'initial_value' => 50, 'balance' => 30, 'valid_to' => '2027-06-01',
            'recipient' => 'Ján <b>Novák</b>', 'message' => "Riadok 1\nRiadok 2",
        ]);

        $res = $t->kernel->get(VoucherPage::class)->render($token);

        self::assertNotNull($res);
        self::assertSame(200, $res->status());
        self::assertSame(
            ['Content-Type' => 'text/html; charset=utf-8', 'X-Robots-Tag' => 'noindex'],
            $res->headers()
        );
        $body = $res->body();
        self::assertStringContainsString('DAR-AAAA-BBBB', $body);
        self::assertStringContainsString('Ján &lt;b&gt;Novák&lt;/b&gt;', $body, 'recipient sa escapuje');
        self::assertStringNotContainsString('<b>Novák</b>', $body, 'recipient sa nevypíše ako HTML');
        self::assertStringContainsString(
            "Riadok 1\nRiadok 2",
            $body,
            'nové riadky v správe ostávajú (nl2br sa nerobí)'
        );
        self::assertStringContainsString('class="value"', $body);
        self::assertStringContainsString(
            '<span class="code">DAR-AAAA-BBBB</span>',
            $body,
            'aktívna poukážka ukáže kód'
        );
        self::assertStringContainsString('Remaining', $body, 'hodnotová poukážka ukáže zostatok');
        self::assertStringContainsString($t->kernel->urls()->booking(), $body);
        self::assertStringNotContainsString('class="warn"', $body, 'aktívna poukážka nemá upozornenie');
    }

    /**
     * @dataProvider databases
     */
    public function testRenderUnpaidVoucherShowsWarningAndPaymentInstructions(string $driver): void
    {
        $t = $this->kernel($driver, [
            'business_name' => 'Krása s.r.o.', 'color_primary' => '#ff0000', 'voucher_terms' => 'Podmienky.',
            'qr_enabled' => true, 'iban' => 'SK8975000000000012345671',
        ]);
        $db    = $t->kernel->db();
        $token = 'tok' . bin2hex(random_bytes(12));
        $vid   = Fixtures::insert($db, 'vouchers', [
            'token' => $token, 'code' => 'DAR-CCCC-DDDD', 'kind' => 'value', 'name' => 'Darček 20',
            'status' => 'unpaid', 'initial_value' => 20, 'balance' => 20,
        ]);
        $t->kernel->get(Payments::class)->create(['voucher_id' => $vid, 'method' => 'pending', 'amount' => 20]);

        $body = (string) $t->kernel->get(VoucherPage::class)->render($token)?->body();

        self::assertStringContainsString('class="warn"', $body);
        self::assertStringContainsString('awaiting payment', $body);
        self::assertStringNotContainsString(
            '<span class="code">',
            $body,
            'nezaplatená poukážka nemá kód ani dátum'
        );
        self::assertStringContainsString('id="rzv-pay"', $body);
        self::assertStringContainsString('data-qr="', $body);
        self::assertStringContainsString('qrcode.js', $body);
    }

    /**
     * @dataProvider databases
     */
    public function testRenderOtherInactiveStatusShowsTranslatedStatusLabelAndSkipsRemainingForServiceKind(
        string $driver
    ): void {
        $t = $this->kernel($driver, [
            'business_name' => 'Krása s.r.o.', 'color_primary' => '#ff0000', 'voucher_terms' => 'Podmienky.',
        ]);
        $db    = $t->kernel->db();
        $sid   = Fixtures::insert($db, 'services', ['name' => 'Masáž']);
        $token = 'tok' . bin2hex(random_bytes(12));
        Fixtures::insert($db, 'vouchers', [
            'token' => $token, 'code' => 'DAR-EEEE-FFFF', 'kind' => 'service', 'service_id' => $sid,
            'name' => 'Poukaz na masáž', 'status' => 'expired', 'entries_total' => 1, 'entries_left' => 0,
        ]);

        $body = (string) $t->kernel->get(VoucherPage::class)->render($token)?->body();

        self::assertStringContainsString('class="warn"', $body);
        self::assertStringContainsString('not active: Expired.', $body);
        self::assertStringNotContainsString('Remaining', $body, 'poukážka na službu nemá riadok Remaining');
    }

    /**
     * @dataProvider databases
     */
    public function testRenderEscapesImageAndOnlinePaymentUrl(string $driver): void
    {
        $t = $this->kernel($driver, [
            'business_name' => 'Krása s.r.o.', 'voucher_terms' => 'Podmienky.',
            'online_enabled' => true, 'stripe_secret' => 'sk_test_abc',
        ]);
        $db     = $t->kernel->db();
        $typeId = Fixtures::insert($db, 'voucher_types', [
            'name' => 'Darček 50', 'kind' => 'value', 'value' => 50, 'price' => 50,
            'image' => 'https://img.example/a.jpg?x=1&y=2', 'color' => '#00aa88',
        ]);
        $token = 'tok' . bin2hex(random_bytes(12));
        $vid   = Fixtures::insert($db, 'vouchers', [
            'token' => $token, 'code' => 'DAR-GGGG-HHHH', 'kind' => 'value', 'name' => 'Darček 50',
            'status' => 'unpaid', 'initial_value' => 50, 'balance' => 50, 'type_id' => $typeId,
        ]);
        $t->kernel->get(Payments::class)->create([
            'voucher_id' => $vid, 'method' => 'pending', 'amount' => 50,
        ]);

        $body = (string) $t->kernel->get(VoucherPage::class)->render($token)?->body();

        self::assertStringContainsString(
            'src="https://img.example/a.jpg?x=1&#038;y=2"',
            $body,
            'esc_url poľa & → &#038;'
        );
        self::assertStringContainsString(':root{--c:#00aa88}', $body, 'farba z typu poukážky');
        self::assertStringContainsString('Pay by card online', $body);
    }
}
