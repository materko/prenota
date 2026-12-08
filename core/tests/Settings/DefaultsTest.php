<?php

/**
 * - Test predvolených nastavení v jadre (Settings\Defaults): údaje webu, súhlasy, texty pre zákazníka a strip().
 * - Kľúče a hodnoty okrem textov sa porovnávajú s dev/standalone/settings.json (snímka nastavení WordPressu).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Settings;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Settings\Defaults;
use Prenota\Core\Tests\TestKernel;

final class DefaultsTest extends TestCase
{
    public function testAllMatchesStandaloneSnapshot(): void
    {
        $def  = (new TestKernel())->kernel->get(Defaults::class);
        $d    = $def->all('Demo', 'demo@example.test', '');
        $file = dirname(__DIR__, 3) . '/dev/standalone/settings.json';
        if (!is_file($file)) {
            self::markTestSkipped('dev/standalone/settings.json is missing.');
        }
        $snap = json_decode((string) file_get_contents($file), true);
        self::assertIsArray($snap);
        self::assertSame(array_keys($snap), array_keys($d), 'rovnaké kľúče v rovnakom poradí');
        $texts = array_flip($def->textKeys());
        self::assertSame(
            json_encode(array_diff_key($snap, $texts)),
            json_encode(array_diff_key($d, $texts)),
            'rovnaké hodnoty okrem textov (snímka je po slovensky)'
        );
    }

    public function testSiteValues(): void
    {
        $d = (new TestKernel())->kernel->get(Defaults::class)
            ->all('Salón', 'info@salon.test', 'https://salon.test/gdpr');
        self::assertSame('Salón', $d['business_name']);
        self::assertSame('Salón', $d['email_from_name']);
        self::assertSame('Salón', $d['beneficiary']);
        self::assertSame('info@salon.test', $d['business_email']);
        self::assertSame('info@salon.test', $d['email_from']);
        self::assertSame('https://salon.test/gdpr', $d['privacy_url']);
        self::assertSame(1, $d['consent_all'], 'súhlasy z Consents');
        self::assertFalse($d['hours'][6]['open']);
    }

    public function testTextKeysAndStrip(): void
    {
        $def  = (new TestKernel())->kernel->get(Defaults::class);
        $keys = $def->textKeys();
        self::assertSame(['voucher_intro', 'voucher_terms', 'terms_text'], array_slice($keys, 0, 3));
        self::assertContains('tpl_reminder_body', $keys);
        self::assertNotContains('currency', $keys);
        $en    = $def->all('A', 'a@b.test');
        $sk    = ['tpl_reminder_subject' => 'Pripomienka: {sluzba}'];
        $saved = $def->strip([
            'currency'             => '€',
            'tpl_reminder_body'    => "  " . str_replace("\n", "\r\n", (string) $en['tpl_reminder_body']) . "\n",
            'tpl_reminder_subject' => 'Pripomienka: {sluzba}',
            'tpl_pending_subject'  => 'Vlastný predmet',
            'voucher_terms'        => '   ',
        ], [$en, $sk]);
        self::assertSame(['currency' => '€', 'tpl_pending_subject' => 'Vlastný predmet'], $saved);
    }
}
