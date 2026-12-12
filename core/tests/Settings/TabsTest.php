<?php

/**
 * - Test záložiek nastavení: poradie a polia, stránky z doplnkov vrstvy, filter v pôvodnom tvare a tvar pre API.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Settings;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Settings\SettingsExtras;
use Prenota\Core\Settings\Tabs;
use Prenota\Core\Tests\TestKernel;

final class TabsTest extends TestCase
{
    public function testTabsAndFields(): void
    {
        $t    = new TestKernel();
        $tabs = $t->kernel->get(Tabs::class)->all();
        self::assertSame(
            ['general', 'booking', 'hours', 'emails', 'consents', 'cancel', 'payments', 'vouchers', 'ratings',
                'loyalty', 'look'],
            array_keys($tabs)
        );
        self::assertSame('Business', $tabs['general'][0]);
        self::assertSame(
            ['business_name', 'business_address', 'business_phone', 'business_email', 'booking_page', 'currency'],
            array_column($tabs['general'][1], 'key')
        );
        self::assertSame([], $tabs['general'][1][4]['options'], 'bez doplnkov vrstvy žiadne stránky');
        self::assertSame(
            ['key' => 'hours_before', 'label' => 'Create booking at the latest', 'type' => 'number', 'step' => '0.5',
                'suffix' => 'hours before the appointment'],
            $tabs['booking'][1][0]
        );
        self::assertSame([5, 10, 15, 20, 30, 45, 60], array_keys($tabs['booking'][1][2]['options']));
        self::assertSame(
            [['calendar_buffer_before', 'number', 'min'], ['calendar_buffer_after', 'number', 'min']],
            [
                [$tabs['booking'][1][3]['key'], $tabs['booking'][1][3]['type'], $tabs['booking'][1][3]['suffix']],
                [$tabs['booking'][1][4]['key'], $tabs['booking'][1][4]['type'], $tabs['booking'][1][4]['suffix']],
            ],
            'rezerva okolo udalosti z kalendára'
        );
        self::assertSame(['hours', 'Business hours', 'hours'], [
            $tabs['hours'][1][0]['key'], $tabs['hours'][1][0]['label'], $tabs['hours'][1][0]['type'],
        ]);
        self::assertSame('levels', $tabs['loyalty'][1][2]['type']);
    }

    public function testEmailTemplates(): void
    {
        $fields = (new TestKernel())->kernel->get(Tabs::class)->fields('emails');
        self::assertNotNull($fields);
        $keys = array_column($fields, 'key');
        self::assertCount(12 + 12, $keys);
        self::assertSame(['tpl_pending_subject', 'tpl_pending_body'], array_slice($keys, 12, 2));
        self::assertSame('tpl_waitlist_body', end($keys));
        $byKey = array_column($fields, null, 'key');
        self::assertSame('Confirmed – Subject', $byKey['tpl_confirmed_subject']['label']);
        self::assertSame(
            ['key' => 'tpl_confirmed_body', 'label' => 'Confirmed – Body', 'type' => 'textarea', 'rows' => 7],
            $byKey['tpl_confirmed_body']
        );
    }

    public function testWebhookUrlEscaped(): void
    {
        $fields = (new TestKernel())->kernel->get(Tabs::class)->fields('payments');
        self::assertNotNull($fields);
        $help = array_column($fields, 'help', 'key')['stripe_webhook_secret'];
        self::assertStringStartsWith(
            'whsec_… Webhook URL: <code>https://firma.example/api/rzv/v1/stripe/webhook</code>, events',
            $help
        );
        self::assertStringEndsWith('when the customer returns from Stripe.', $help);
    }

    public function testPagesFromExtras(): void
    {
        $t = new TestKernel();
        $t->kernel->bind(SettingsExtras::class, new class extends SettingsExtras {
            public function pages(): array
            {
                return ['0' => '— None —', 5 => 'Rezervácia'];
            }
        });
        $tabs = $t->kernel->get(Tabs::class)->all();
        self::assertSame([0 => '— None —', 5 => 'Rezervácia'], $tabs['general'][1][4]['options']);
        self::assertSame('voucher_page', $tabs['vouchers'][1][0]['key']);
        self::assertSame([0 => '— None —', 5 => 'Rezervácia'], $tabs['vouchers'][1][0]['options']);
    }

    public function testFilterGetsOldShape(): void
    {
        $t = new TestKernel();
        $t->kernel->events()->listen('rezervacie_settings_tabs', function (array $tabs): array {
            self::assertSame('Payments', $tabs['payments'][0]);
            self::assertSame('5 min', $tabs['booking'][1][2]['options'][5]);
            unset($tabs['look']);
            $tabs['extra'] = ['Extra', [['key' => 'x_mode', 'label' => 'Mode', 'type' => 'select',
                'options' => [3 => 'Three', 'a' => 'A']]]];
            return $tabs;
        });
        $tabs = $t->kernel->get(Tabs::class);
        self::assertNull($tabs->fields('look'));
        self::assertSame('x_mode', $tabs->fields('extra')[0]['key'] ?? null);
        $api  = $tabs->forApi();
        $last = $api[count($api) - 1];
        self::assertSame('extra', $last['key']);
        self::assertSame('Extra', $last['label']);
        self::assertSame([['3', 'Three'], ['a', 'A']], $last['fields'][0]['options']);
    }

    public function testFilterResultNotArray(): void
    {
        $t = new TestKernel();
        $t->kernel->events()->listen('rezervacie_settings_tabs', fn(): string => 'zlé');
        self::assertSame([], $t->kernel->get(Tabs::class)->all());
        self::assertNull($t->kernel->get(Tabs::class)->fields('general'));
    }

    public function testForApiPairs(): void
    {
        $api = (new TestKernel())->kernel->get(Tabs::class)->forApi();
        self::assertSame('general', $api[0]['key']);
        self::assertSame('Business', $api[0]['label']);
        self::assertSame(['key', 'label', 'fields'], array_keys($api[0]));
        self::assertSame('booking', $api[1]['key']);
        $interval = $api[1]['fields'][2];
        self::assertSame('interval', $interval['key']);
        self::assertSame(['5', '5 min'], $interval['options'][0]);
        self::assertSame(['60', '60 min'], $interval['options'][6]);
        self::assertSame(
            ['key', 'label', 'type', 'options', 'help'],
            array_keys($interval),
            'poradie kľúčov poľa ostáva'
        );
    }
}
