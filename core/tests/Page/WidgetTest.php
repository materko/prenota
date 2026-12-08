<?php

/**
 * - Test verejného formulára v jadre (Page\Widget): vzhľad, konfigurácia data-config, texty a HTML kontajnera.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Page;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Page\Widget;
use Prenota\Core\Settings\Defaults;
use Prenota\Core\Tests\TestKernel;

final class WidgetTest extends TestCase
{
    /**
     * @param array<string,mixed> $config Zmeny predvolených nastavení.
     */
    private static function kernel(array $config = []): TestKernel
    {
        $defaults = (new TestKernel())->kernel->get(Defaults::class)->all('Demo', 'demo@example.test');
        return new TestKernel($config + $defaults);
    }

    public function testLookDefaultsAndAttributes(): void
    {
        $w = self::kernel()->kernel->get(Widget::class);
        self::assertSame(
            [
                'rzv-widget rzv-preset--theme rzv-buttons--pill',
                '--rzv-fallback:#c2185b;--rzv-radius:14px;--rzv-width:880px;',
            ],
            $w->look()
        );
        [$class, $style] = $w->look([
            'preset'  => 'dark',
            'buttons' => 'square',
            'accent'  => '#123abc',
            'radius'  => '99',
            'class'   => 'moja  trieda%20x <b>',
        ]);
        self::assertSame('rzv-widget rzv-preset--dark rzv-buttons--square moja triedax b', $class);
        self::assertSame(
            '--rzv-fallback:#c2185b;--rzv-user-accent:#123abc;--rzv-radius:40px;--rzv-width:880px;',
            $style
        );
        [$class, $style] = $w->look(['preset' => 'zly', 'accent' => 'red', 'radius' => '0']);
        self::assertStringContainsString('rzv-preset--theme', $class, 'neznámy štýl = nastavenie');
        self::assertStringNotContainsString('user-accent', $style, 'neplatná farba sa nepoužije');
        self::assertStringContainsString('--rzv-radius:0px;', $style);
    }

    public function testLookCustomPresetAndFilter(): void
    {
        $t = self::kernel([
            'look_preset'   => 'custom',
            'look_color_bg' => 'zlá',
            'look_width'    => 100,
        ]);
        $t->kernel->events()->listen('rezervacie_widget_style', function (array $vars, array $atts): array {
            $vars['--rzv-extra']  = (string) ($atts['x'] ?? '');
            $vars['--bad;']       = '1';
            $vars['--rzv-inject'] = 'red;}';
            return $vars;
        });
        [, $style] = $t->kernel->get(Widget::class)->look(['x' => '3px']);
        self::assertSame(
            '--rzv-fallback:#c2185b;--rzv-user-accent:#c2185b;--rzv-user-bg:#ffffff;--rzv-user-text:#222222;'
            . '--rzv-radius:14px;--rzv-width:320px;--rzv-extra:3px;',
            $style
        );
    }

    public function testConfig(): void
    {
        $t = self::kernel();
        $t->kernel->events()->listen('rezervacie_widget_modules', fn (array $m): array => $m + ['gift' => true]);
        $w   = $t->kernel->get(Widget::class);
        $cfg = $w->config(
            ['service' => '3', 'class' => 'x'],
            'booking',
            ['rzv_manage' => " ab<b>c\n ", 'rzv_pay' => '1'],
            'https://web.test/api/rzv/v1'
        );
        self::assertSame(
            ['api', 'nonce', 'color', 'preset', 'manage', 'paid', 'locale', 'i18n', 'modules'],
            array_keys($cfg)
        );
        self::assertSame(['category' => 0, 'service' => 3, 'worker' => 0], $cfg['preset']);
        self::assertSame('abc', $cfg['manage']);
        self::assertSame('cancel', $cfg['paid'], 'návrat z platby bez rzv_paid');
        self::assertSame('en_US', $cfg['locale']);
        self::assertSame(['gift' => true], $cfg['modules']);
        self::assertSame('#c2185b', $cfg['color']);
        $paid = $w->config([], 'booking', ['rzv_paid' => 'OK!', 'rzv_manage' => ['x']], 'a', 'n1');
        self::assertSame('ok', $paid['paid']);
        self::assertSame('', $paid['manage'], 'pole v adrese sa ignoruje');
        self::assertSame('n1', $paid['nonce']);
        $v = $w->config(['service' => 1], 'vouchers', ['rzv_manage' => 'x'], 'a');
        self::assertSame(['api', 'nonce', 'mode', 'i18n'], array_keys($v));
        self::assertSame('vouchers', $v['mode']);
    }

    public function testI18n(): void
    {
        $i18n = self::kernel()->kernel->get(Widget::class)->i18n();
        self::assertCount(97, $i18n);
        self::assertSame('Select a category', $i18n['category']);
        self::assertSame('services', $i18n['services5']);
        self::assertIsArray($i18n['months']);
        self::assertCount(12, $i18n['months']);
        self::assertSame(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'], $i18n['days']);
        self::assertSame('(%s remaining)', $i18n['dueRemaining']);
    }

    public function testMarkup(): void
    {
        $w    = self::kernel()->kernel->get(Widget::class);
        $look = ['rzv-widget a"b', 'x:1;'];
        $html = $w->markup(['api' => '/api', 'x' => '<"&\'>'], $look, 'rzv-1');
        self::assertSame(
            '<div id="rzv-1" class="rzv-widget a&quot;b" style="x:1;" data-config="'
            . htmlspecialchars((string) json_encode(['api' => '/api', 'x' => '<"&\'>']), ENT_QUOTES)
            . '"><noscript>Booking requires JavaScript.</noscript><div class="rzv-loading">Loading…</div></div>',
            $html
        );
        self::assertStringStartsWith('<div class="', $w->markup(['mode' => 'booking'], $look), 'bez id');
        $shop = $w->markup(['mode' => 'vouchers'], $look);
        self::assertStringContainsString('class="rzv-widget a&quot;b rzv-shop"', $shop);
        self::assertStringNotContainsString('noscript', $shop);
        $raw = (string) preg_replace('/^.*data-config="([^"]*)".*$/s', '$1', $html);
        $cfg = json_decode(html_entity_decode($raw), true);
        self::assertSame(['api' => '/api', 'x' => '<"&\'>'], $cfg, 'data-config sa dá prečítať späť');
    }
}
