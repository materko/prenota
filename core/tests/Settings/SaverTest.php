<?php

/**
 * - Test uloženia záložky nastavení: čistenie podľa typu, kontrola platieb, udalosť a neznáma záložka.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Settings;

use PHPUnit\Framework\TestCase;
use Prenota\Core\DomainError;
use Prenota\Core\Settings\Saver;
use Prenota\Core\Tests\TestKernel;

final class SaverTest extends TestCase
{
    public function testBookingTab(): void
    {
        $t   = new TestKernel(['interval' => 15, 'other' => 'ostane']);
        $res = $t->kernel->get(Saver::class)->save('booking', [
            'hours_before'        => '12.50',
            'days_ahead'          => '3',
            'interval'            => 'neexistuje',
            'allow_worker_choice' => '1',
            'require_phone'       => '0',
            'waitlist'            => ['pole'],
        ]);
        self::assertNull($res['error']);
        $v = $res['values'];
        self::assertSame(12.5, $v['hours_before']);
        self::assertSame(3, $v['days_ahead']);
        self::assertSame('5', $v['interval'], 'neplatný výber dostane prvú možnosť');
        self::assertSame([1, 0, 1, 0, 0], [
            $v['allow_worker_choice'], $v['require_phone'], $v['waitlist'], $v['auto_complete'], $v['waitlist_auto'],
        ]);
        self::assertSame('ostane', $v['other']);
        self::assertSame($v, $t->kernel->config()->all(), 'uložené cez Config::save');

        $v = $t->kernel->get(Saver::class)->save('booking', ['interval' => 30, 'hours_before' => 'abc'])['values'];
        self::assertSame('30', $v['interval']);
        self::assertSame(0, $v['hours_before']);
    }

    public function testTextTypes(): void
    {
        $t = new TestKernel();
        $v = $t->kernel->get(Saver::class)->save('general', [
            'business_name'  => " <b>Ahoj</b>\n  svet  ",
            'business_email' => ' Test@Example.com ',
            'currency'       => ['pole'],
        ])['values'];
        self::assertSame('Ahoj svet', $v['business_name']);
        self::assertSame('', $v['business_address']);
        self::assertSame('Test@Example.com', $v['business_email']);
        self::assertSame('', $v['booking_page'], 'bez stránok nemá výber prvú možnosť');
        self::assertSame('', $v['currency']);

        $v = $t->kernel->get(Saver::class)->save('consents', [
            'terms_text'  => "Riadok 1\r\n<script>x</script> Riadok 2  \n",
            'terms_url'   => 'javascript:alert(1)',
            'privacy_url' => 'https://example.com/a b',
        ])['values'];
        self::assertSame("Riadok 1\r\n Riadok 2", $v['terms_text']);
        self::assertSame('', $v['terms_url']);
        self::assertSame('https://example.com/a%20b', $v['privacy_url']);
    }

    public function testColorsHoursLevels(): void
    {
        $t = new TestKernel();
        $v = $t->kernel->get(Saver::class)->save('look', [
            'color_primary'   => '#abc',
            'look_color_bg'   => 'red',
            'look_preset'     => 'dark',
        ])['values'];
        self::assertSame(['#abc', '#c2185b', '#c2185b'], [
            $v['color_primary'], $v['look_color_bg'], $v['look_color_text'],
        ]);
        self::assertSame('dark', $v['look_preset']);

        $v = $t->kernel->get(Saver::class)->save('hours', [
            'hours' => ['days' => [1 => ['open' => '1', 'intervals' => '8:00-12:00']]],
        ])['values'];
        self::assertSame(['open' => true, 'intervals' => [['08:00', '12:00']]], $v['hours'][1]);
        self::assertSame(['open' => false, 'intervals' => []], $v['hours'][7]);
        $v = $t->kernel->get(Saver::class)->save('hours', ['hours' => 'zlé'])['values'];
        self::assertCount(7, $v['hours']);

        $v = $t->kernel->get(Saver::class)->save('loyalty', [
            'loyalty_levels' => [
                ['name' => ' <i>Zlatá</i> ', 'min' => '10', 'discount' => '150'],
                ['name' => '', 'min' => '5', 'discount' => '5'],
                ['name' => 'Strieborná', 'min' => '0', 'discount' => '5'],
                ['name' => 'Bronz', 'min' => '2.5', 'discount' => '-3'],
                ['name' => 'Bez zľavy', 'min' => '1'],
                'nie pole',
            ],
        ])['values'];
        self::assertSame([
            ['name' => 'Zlatá', 'min' => 10.0, 'discount' => 100],
            ['name' => 'Bronz', 'min' => 2.5, 'discount' => 0],
            ['name' => 'Bez zľavy', 'min' => 1.0, 'discount' => 0],
        ], $v['loyalty_levels']);
        self::assertSame('visits', $v['loyalty_basis']);
    }

    public function testPaymentsChecks(): void
    {
        $t = new TestKernel(['qr_enabled' => 1]);
        $s = $t->kernel->get(Saver::class);
        $r = $s->save('payments', [
            'iban'           => 'sk31 1200 0000 1987 4263 7541',
            'qr_enabled'     => '1',
            'online_enabled' => '1',
            'stripe_secret'  => 'sk_test_abc',
        ]);
        self::assertNull($r['error']);
        self::assertSame(['SK3112000000198742637541', 1, 1], [
            $r['values']['iban'], $r['values']['qr_enabled'], $r['values']['online_enabled'],
        ]);

        $r = $s->save('payments', ['iban' => 'SK00 1234', 'qr_enabled' => '1']);
        self::assertSame('The IBAN is not valid – please check it.', $r['error']);
        self::assertSame(['SK001234', 0], [$r['values']['iban'], $r['values']['qr_enabled']]);

        $r = $s->save('payments', [
            'iban'           => 'SK00',
            'qr_enabled'     => '1',
            'online_enabled' => '1',
            'stripe_secret'  => 'pk_live_x',
        ]);
        self::assertSame('The Stripe Secret key must start with sk_test_ or sk_live_.', $r['error'], 'posledná chyba');
        self::assertSame([0, 0], [$r['values']['qr_enabled'], $r['values']['online_enabled']]);

        $r = $s->save('payments', []);
        self::assertNull($r['error'], 'prázdny IBAN a vypnutá online platba bez chyby');
        self::assertSame('deposit', $r['values']['payment_mode']);
    }

    public function testEventAfterSave(): void
    {
        $t    = new TestKernel();
        $seen = [];
        $t->kernel->events()->listen(
            'rezervacie_settings_saved',
            function (string $tab, array $in) use ($t, &$seen): void {
                $seen[] = [$tab, $in, $t->kernel->config()->get('cancel_hours_before')];
            }
        );
        $t->kernel->get(Saver::class)->save('cancel', ['cancel_hours_before' => '24', 'iný' => 'x']);
        self::assertSame([['cancel', ['cancel_hours_before' => '24', 'iný' => 'x'], 24]], $seen);
    }

    public function testUnknownTab(): void
    {
        $t = new TestKernel(['a' => 1]);
        try {
            $t->kernel->get(Saver::class)->save('neexistuje', ['a' => 2]);
            self::fail('neznáma záložka musí zlyhať');
        } catch (DomainError $e) {
            self::assertSame(['rzv_input', 400, 'Invalid request.'], [$e->errorCode(), $e->status(), $e->getMessage()]);
        }
        self::assertSame(['a' => 1], $t->kernel->config()->all(), 'nič sa neuložilo');
    }
}
