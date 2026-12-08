<?php

/**
 * - Test prekladu zo súborov .l10n.php a pravidiel množného čísla.
 * - Súbory prekladu vznikajú v dočasnom priečinku; posledný test číta aj skutočný preklad pluginu, ak existuje.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Support;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Support\L10nTranslator;
use Prenota\Core\Support\PluralForms;

final class L10nTranslatorTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/prenota-l10n-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $sk = [
            'domain'       => 'rezervacie',
            'plural-forms' => 'nplurals=3; plural=(n==1) ? 0 : (n>=2 && n<=4) ? 1 : 2;',
            'messages'     => [
                'Hello'                     => 'Ahoj',
                "month name\x04May"         => 'máj',
                '%d day'                    => "%d deň\0%d dni\0%d dní",
                "service count\x04service"  => "služba\0služby\0služieb",
                'Empty'                     => '',
            ],
        ];
        $cs = ['plural-forms' => 'nplurals=3; plural=(n==1) ? 0 : (n>=2 && n<=4) ? 1 : 2;',
            'messages' => ['Hello' => 'Ahoj (cs)']];
        file_put_contents($this->dir . '/rezervacie-sk_SK.l10n.php', '<?php return ' . var_export($sk, true) . ';');
        file_put_contents($this->dir . '/rezervacie-cs_CZ.l10n.php', '<?php return ' . var_export($cs, true) . ';');
        file_put_contents($this->dir . '/other-de_DE.l10n.php', '<?php return [];');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
    }

    public function testTranslateContextAndPlural(): void
    {
        $t = new L10nTranslator($this->dir, 'sk_SK');
        self::assertSame('Ahoj', $t->translate('Hello'));
        self::assertSame('máj', $t->translate('May', 'month name'));
        self::assertSame('May', $t->translate('May'), 'bez kontextu iný kľúč');
        self::assertSame('Missing', $t->translate('Missing'));
        self::assertSame('Empty', $t->translate('Empty'), 'prázdny preklad = pôvodný text');
        self::assertSame('%d deň', $t->translate('%d day'), 'jednotné číslo z tvarov');
        self::assertSame('%d deň', $t->plural('%d day', '%d days', 1));
        self::assertSame('%d dni', $t->plural('%d day', '%d days', 3));
        self::assertSame('%d dní', $t->plural('%d day', '%d days', 5));
        self::assertSame('%d dní', $t->plural('%d day', '%d days', 0));
        self::assertSame('služieb', $t->plural('service', 'services', 7, 'service count'));
        self::assertSame('items', $t->plural('item', 'items', 2), 'bez prekladu anglické pravidlo');
    }

    public function testLocalesAndSanitize(): void
    {
        $t = new L10nTranslator($this->dir, 'sk');
        self::assertSame(['en_US', 'cs_CZ', 'sk_SK'], $t->locales());
        self::assertSame('sk_SK', $t->locale(), 'sk → sk_SK');
        self::assertSame('sk_SK', $t->siteLocale());
        self::assertSame('cs_CZ', $t->sanitize('cs-CZ'));
        self::assertSame('cs_CZ', $t->sanitize('cs'));
        self::assertSame('en_US', $t->sanitize('en_GB'));
        self::assertSame('', $t->sanitize('de_DE'), 'jazyk inej domény sa nepočíta');
        self::assertSame('', $t->sanitize('../x'));
        self::assertSame('', $t->sanitize(''));
        $de = new L10nTranslator($this->dir, 'de_DE', 'cs');
        self::assertSame('en_US', $de->locale(), 'jazyk bez prekladu = en_US');
        self::assertSame('cs_CZ', $de->siteLocale());
        self::assertSame('Hello', $de->translate('Hello'));
    }

    public function testWithLocale(): void
    {
        $t   = new L10nTranslator($this->dir, 'sk_SK');
        $out = $t->withLocale('cs', fn (): string => $t->locale() . ' ' . $t->translate('Hello'));
        self::assertSame('cs_CZ Ahoj (cs)', $out);
        self::assertSame('sk_SK', $t->locale(), 'jazyk sa vráti');
        self::assertSame('Hello', $t->withLocale('en_US', fn (): string => $t->translate('Hello')));
        self::assertSame('sk_SK', $t->withLocale('xx', fn (): string => $t->locale()), 'neznámy jazyk = bez zmeny');
        try {
            $t->withLocale('cs_CZ', function (): void {
                throw new \RuntimeException('x');
            });
        } catch (\RuntimeException $e) {
            self::assertSame('sk_SK', $t->locale(), 'jazyk sa vráti aj po výnimke');
        }
    }

    public function testPluginTranslationFile(): void
    {
        $dir = dirname(__DIR__, 3) . '/rezervacie/languages';
        if (!is_file($dir . '/rezervacie-sk_SK.l10n.php')) {
            self::markTestSkipped('Plugin translations are not available.');
        }
        $t = new L10nTranslator($dir, 'sk_SK');
        self::assertSame('január', $t->translate('January', 'month name'));
        self::assertSame('služby', $t->plural('service', 'services', 2, 'service count'));
    }

    public function testPluralForms(): void
    {
        $sk = new PluralForms('nplurals=3; plural=(n==1) ? 0 : (n>=2 && n<=4) ? 1 : 2;');
        self::assertSame(3, $sk->count());
        self::assertSame([2, 0, 1, 1, 1, 2, 2], array_map([$sk, 'index'], [0, 1, 2, 3, 4, 5, 11]));
        $en = new PluralForms('nplurals=2; plural=(n != 1);');
        self::assertSame([1, 0, 1], array_map([$en, 'index'], [0, 1, 2]));
        $pl = new PluralForms('nplurals=3; plural=(n==1 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2);');
        self::assertSame([0, 1, 2, 2, 1, 2], array_map([$pl, 'index'], [1, 2, 5, 12, 22, 25]));
        $one = new PluralForms('nplurals=1; plural=0;');
        self::assertSame(0, $one->index(5));
        $ops = new PluralForms('nplurals=9; plural=!(n-1)+n*2/2-(n>1)+(n<=0)+(n/0);');
        self::assertSame(2, $ops->index(1), '!0 + 1 - 0 + 0 + 0');
        $bad = new PluralForms('nplurals=3; plural=n +* 2;');
        self::assertSame(2, $bad->count(), 'neplatný výraz = angličtina');
        self::assertSame(1, $bad->index(3));
        self::assertSame(1, (new PluralForms(''))->index(0), 'bez hlavičky = angličtina');
        self::assertSame(1, (new PluralForms('nplurals=2; plural=(n==1 ? 0 : 1'))->index(2), 'chýba zátvorka');
        self::assertSame(1, (new PluralForms('nplurals=2; plural=n ? 1'))->index(2), 'chýba dvojbodka');
    }
}
