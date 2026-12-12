<?php

/**
 * - Test čistenia a escapovania textu proti výstupom WordPressu (fixtures/text.json z dev/tests/gen-text-fixtures.php).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Text;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Security\Token;
use Prenota\Core\Text\Html;
use Prenota\Core\Text\Initials;
use Prenota\Core\Text\Sanitize;
use Prenota\Core\Text\Url;

final class TextTest extends TestCase
{
    /**
     * @return array<string,list<list<mixed>>>
     */
    private static function fixture(): array
    {
        $data = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/text.json'), true);
        self::assertIsArray($data);
        array_walk_recursive($data, static function (&$v): void {
            if (is_string($v) && str_starts_with($v, 'b64:')) {
                $v = (string) base64_decode(substr($v, 4), true);
            }
        });
        return $data;
    }

    public function testTextFields(): void
    {
        $f = self::fixture();
        foreach ($f['text'] as [$in, $out]) {
            self::assertSame($out, Sanitize::text($in), 'text: ' . $in);
        }
        foreach ($f['textarea'] as [$in, $out]) {
            self::assertSame($out, Sanitize::textarea($in), 'textarea: ' . $in);
        }
        foreach ($f['strip'] as [$in, $keep, $flat]) {
            self::assertSame($keep, Sanitize::stripTags($in), 'strip: ' . $in);
            self::assertSame($flat, Sanitize::stripTags($in, true), 'strip breaks: ' . $in);
        }
    }

    public function testEscape(): void
    {
        foreach (self::fixture()['esc'] as [$in, $html, $attr]) {
            self::assertSame($html, Html::esc($in), 'esc_html: ' . $in);
            self::assertSame($attr, Html::attr($in), 'esc_attr: ' . $in);
        }
    }

    public function testJs(): void
    {
        // Očakávané hodnoty sú výstup esc_js vo WordPresse (testovací web).
        $cases = [
            ["Unlink? It's \"ok\" & <b>x</b>", "Unlink? It\\'s &quot;ok&quot; &amp; &lt;b&gt;x&lt;/b&gt;"],
            ["a\\b\r\nc", 'ab\\nc'],
            ['Odpojiť od cenníka? Záznam ostane.', 'Odpojiť od cenníka? Záznam ostane.'],
            ["&amp; &#39; &#x27; it\\'s", "&amp; \\' \\' it\\'s"],
            ['plain', 'plain'],
            ["\xC3\x28", ''],
        ];
        foreach ($cases as [$in, $out]) {
            self::assertSame($out, Html::js($in), 'esc_js: ' . $in);
        }
    }

    public function testEmail(): void
    {
        $f = self::fixture();
        foreach ($f['is_email'] as [$in, $out]) {
            self::assertSame($out, Sanitize::isEmail($in), 'is_email: ' . $in);
        }
        foreach ($f['email'] as [$in, $out]) {
            self::assertSame($out, Sanitize::email($in), 'sanitize_email: ' . $in);
        }
    }

    public function testColorAndKey(): void
    {
        $f = self::fixture();
        foreach ($f['color'] as [$in, $out]) {
            self::assertSame($out, Sanitize::hexColor($in), 'color: ' . $in);
        }
        foreach ($f['key'] as [$in, $out]) {
            self::assertSame($out, Sanitize::key($in), 'key: ' . $in);
        }
    }

    public function testUrl(): void
    {
        foreach (self::fixture()['url'] as [$url, $args, $out]) {
            self::assertSame($out, Url::withQuery($url, $args), 'url: ' . $url);
        }
        self::assertSame('https://a.example/?x=a%20b%26c', Url::withQuery('https://a.example/', ['x' => 'a b&c']));
        self::assertSame('https://a.example/?b=2', Url::withQuery('https://a.example/?a=1&b=2', ['a' => null]));
        self::assertSame('https://a.example/', Url::withQuery('https://a.example/?a=1', ['a' => null]));
    }

    public function testEscUrl(): void
    {
        foreach (self::fixture()['url_esc'] as [$in, $out]) {
            // ftp je vo WordPresse povolená schéma, Html::url ju zámerne nepovoľuje (mimo rozsahu pluginu).
            if (str_starts_with($in, 'ftp:')) {
                self::assertSame('', Html::url($in), 'esc_url (schéma mimo rozsahu): ' . $in);
                continue;
            }
            self::assertSame($out, Html::url($in), 'esc_url: ' . $in);
        }
    }

    public function testToken(): void
    {
        $t = Token::random(24);
        self::assertSame(24, strlen($t));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9]+$/', $t);
        self::assertNotSame($t, Token::random(24));
    }

    public function testInitials(): void
    {
        self::assertSame('PD', Initials::of('Prenota demo'));
        self::assertSame('ŠB', Initials::of('  štúdio – Barber & co'));
        self::assertSame('S', Initials::of('Salón'));
        self::assertSame('', Initials::of(''));
    }
}
