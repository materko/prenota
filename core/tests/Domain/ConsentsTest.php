<?php

/**
 * - Test súhlasov vo formulári: predvolené texty, nahradenie značiek a prevod na HTML.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Domain;

use Prenota\Core\Domain\Consents;
use Prenota\Core\Tests\TestKernel;

final class ConsentsTest extends DomainTestCase
{
    public function testDefaultsContainAllKeysAndHeadings(): void
    {
        $c = (new TestKernel())->kernel->get(Consents::class);
        $d = $c->defaults();
        self::assertSame(1, $d['consent_all']);
        self::assertSame(1, $d['marketing_enabled']);
        self::assertStringStartsWith('## 1. Introductory provisions', $d['terms_text']);
        self::assertStringContainsString('{storno}', $d['terms_text']);
        self::assertStringStartsWith('## Data controller', $d['privacy_text']);
        self::assertStringContainsString('{prevadzka}', $d['marketing_label']);
    }

    public function testTextReplacesTokensAndCollapsesEmptyParagraphs(): void
    {
        $c = (new TestKernel([
            'business_name'        => 'Salón Ela',
            'business_address'     => 'Hlavná 1',
            'business_email'       => 'a@b.sk',
            'business_phone'       => '+421900000000',
            'cancel_hours_before'  => 48,
            'cancel_policy'        => '',
            'terms_text'           => "Vitajte v {prevadzka}, {adresa}.\n\n{storno}\n\n"
                . 'Platí {storno_hodin} h. Píšte na {email} alebo volajte {telefon}.',
        ]))->kernel->get(Consents::class);

        self::assertSame(
            "Vitajte v Salón Ela, Hlavná 1.\n\nPlatí 48 h. Píšte na a@b.sk alebo volajte +421900000000.",
            $c->text('terms_text')
        );
    }

    public function testHtmlRendersHeadingsParagraphsAndEscapes(): void
    {
        $c    = (new TestKernel())->kernel->get(Consents::class);
        $html = $c->html("## Nadpis\n\nRiadok <b>tučne</b>\n\n\nDruhý odsek");
        self::assertStringContainsString('<h3>Nadpis</h3>', $html);
        self::assertStringContainsString('&lt;b&gt;tučne&lt;/b&gt;', $html);
        self::assertStringContainsString('<p>Druhý odsek</p>', $html);
        self::assertStringNotContainsString('<b>', $html);
    }

    public function testPublicConfigPrefersUrlOverTextAndCastsTypes(): void
    {
        $c = (new TestKernel([
            'consent_all'       => 0,
            'terms_url'         => 'https://example.sk/terms',
            'privacy_url'       => '',
            'marketing_enabled' => 1,
            'terms_text'        => 'T',
            'privacy_text'      => 'P',
            'marketing_label'   => 'L {prevadzka}',
            'marketing_detail'  => 'D',
            'business_name'     => 'Firma',
        ]))->kernel->get(Consents::class);

        $pc = $c->publicConfig();
        self::assertFalse($pc['all']);
        self::assertSame('https://example.sk/terms', $pc['terms_url']);
        self::assertSame('', $pc['terms_text'], 'ak je nastavená URL, text sa nevracia');
        self::assertSame('', $pc['privacy_url']);
        self::assertSame('P', $pc['privacy_text']);
        self::assertTrue($pc['marketing']);
        self::assertSame('L Firma', $pc['marketing_label']);
        self::assertSame('D', $pc['marketing_detail']);
    }

    public function testShortcodeRendersKnownTypeAndEmptyForUnknown(): void
    {
        $c = (new TestKernel([
            'terms_text'   => "## T\n\nObsah",
            'privacy_text' => 'Ochrana',
        ]))->kernel->get(Consents::class);

        $expected = '<div class="rzv-document"><h3>T</h3><p>Obsah</p></div>';
        self::assertSame($expected, $c->shortcode(['typ' => 'vop']));
        self::assertSame($expected, $c->shortcode('ignorovane'), 'reťazec vždy padne na vop');
        self::assertSame(
            '<div class="rzv-document"><p>Ochrana</p></div>',
            $c->shortcode(['typ' => 'OCHRANA']),
            'typ sa normalizuje na malé písmená'
        );
        self::assertSame('', $c->shortcode(['typ' => 'neznamy']));
    }
}
