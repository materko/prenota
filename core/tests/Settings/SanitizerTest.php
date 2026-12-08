<?php

/**
 * - Test predvoleného čistenia nastavení v jadre.
 * - Očakávané hodnoty sú výstupy funkcií WordPressu 6 pre rovnaký vstup (sanitize_text_field, esc_url_raw a ďalšie).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Settings;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Settings\Sanitizer;

final class SanitizerTest extends TestCase
{
    /**
     * Vstup a výstupy text, textarea, email, url a hexColor.
     *
     * @return array<string,array{0:string,1:string,2:string,3:string,4:string,5:string}>
     */
    public static function cases(): array
    {
        return [
            'značky a medzery' => [
                " <b>Ahoj</b>\n  svet  ", 'Ahoj svet', "Ahoj\n  svet", '', 'http://bAhoj/b%20%20svet%20%20', '',
            ],
            'diakritika' => [
                'Salón Ružička & syn', 'Salón Ružička & syn', 'Salón Ružička & syn', '',
                'http://Salón%20Ružička%20&%20syn', '',
            ],
            'prázdny' => ['', '', '', '', '', ''],
            'script' => [
                "Riadok 1\r\n<script>x</script> Riadok 2  \n", 'Riadok 1 Riadok 2', "Riadok 1\r\n Riadok 2", '',
                'http://Riadok%201scriptx/script%20Riadok%202%20%20', '',
            ],
            'osamelé <' => ['a < b <c', 'a &lt; b &lt;c', 'a &lt; b &lt;c', '', 'http://a%20%20b%20c', ''],
            '< pred zlomom' => ["x <\ny", 'x &lt; y', "x &lt;\ny", '', 'http://x%20y', ''],
            'percentá' => ['50%25 zľava %ab', '50 zľava', '50 zľava', '', 'http://50%25%20zľava%20%ab', ''],
            'tabulátor' => ["tab\there", 'tab here', "tab\there", '', 'http://tabhere', ''],
            'neplatné UTF-8' => ["bad \xC3\x28 utf", '', '', '', "http://bad%20\xC3(%20utf", ''],
            'e-mail s medzerami' => [
                ' Test@Example.com ', 'Test@Example.com', 'Test@Example.com', 'Test@Example.com',
                'http://Test@Example.com%20', '',
            ],
            'krátky e-mail' => ['a@b.c', 'a@b.c', 'a@b.c', '', 'http://a@b.c', ''],
            'e-mail s pomlčkami' => ['x@-ex-.com.', 'x@-ex-.com.', 'x@-ex-.com.', 'x@ex.com', 'http://x@-ex-.com.', ''],
            'e-mail bez mena' => ['@ab.com', '@ab.com', '@ab.com', '', 'http://@ab.com', ''],
            'adresa s medzerou' => [
                'https://example.com/a b?x=1&y=<2>', 'https://example.com/a b?x=1&y=', 'https://example.com/a b?x=1&y=',
                '', 'https://example.com/a%20b?x=1&y=2', '',
            ],
            'javascript' => ['javascript:alert(1)', 'javascript:alert(1)', 'javascript:alert(1)', '', '', ''],
            'relatívna' => ['/relative?a=1', '/relative?a=1', '/relative?a=1', '', '/relative?a=1', ''],
            'mailto' => ['mailto:a@b.sk', 'mailto:a@b.sk', 'mailto:a@b.sk', 'mailtoa@b.sk', 'mailto:a@b.sk', ''],
            'php' => ['index.php?x', 'index.php?x', 'index.php?x', '', 'index.php?x', ''],
            'kotva' => ['#frag', '#frag', '#frag', '', '#frag', ''],
            'zlom v adrese' => ['http://a.sk/%0d%0aX', 'http://a.sk/X', 'http://a.sk/X', '', 'http://a.sk/X', ''],
            'data' => ['data:text/html,1', 'data:text/html,1', 'data:text/html,1', '', '', ''],
            'farba 6' => ['#ABCDEF', '#ABCDEF', '#ABCDEF', '', '#ABCDEF', '#ABCDEF'],
            'farba 3' => ['#abc', '#abc', '#abc', '', '#abc', '#abc'],
            'meno farby' => ['red', 'red', 'red', '', 'http://red', ''],
            'farba 4' => ['#abcd', '#abcd', '#abcd', '', '#abcd', ''],
        ];
    }

    /**
     * @dataProvider cases
     */
    public function testLikeWordPress(
        string $in,
        string $text,
        string $textarea,
        string $email,
        string $url,
        string $color
    ): void {
        $s = new Sanitizer();
        self::assertSame($text, $s->text($in), 'text');
        self::assertSame($textarea, $s->textarea($in), 'textarea');
        self::assertSame($email, $s->email($in), 'email');
        self::assertSame($url, $s->url($in), 'url');
        self::assertSame($color, $s->hexColor($in), 'hexColor');
    }
}
