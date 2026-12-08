<?php

/**
 * - Test klienta cURL bez siete: voľby cURL, rozbor hlavičiek a chyba spojenia na zatvorený port 127.0.0.1.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Support;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Http\HttpError;
use Prenota\Core\Support\CurlHttpClient;

final class CurlHttpClientTest extends TestCase
{
    protected function setUp(): void
    {
        if (!function_exists('curl_init')) {
            self::markTestSkipped('cURL is not available.');
        }
    }

    public function testOptionsForPostWithForm(): void
    {
        [$url, $o] = (new CurlHttpClient('Test/1'))->options('post', 'https://api.example/v1/x', [
            'headers' => ['Authorization' => 'Bearer k', 'Content-Type' => 'application/x-www-form-urlencoded'],
            'body'    => ['a' => 1, 'b' => ['c' => 'd e']],
            'timeout' => 12.5,
        ]);
        self::assertSame('https://api.example/v1/x', $url);
        self::assertSame('POST', $o[CURLOPT_CUSTOMREQUEST]);
        self::assertSame('a=1&b%5Bc%5D=d+e', $o[CURLOPT_POSTFIELDS]);
        self::assertSame(
            ['Authorization: Bearer k', 'Content-Type: application/x-www-form-urlencoded'],
            $o[CURLOPT_HTTPHEADER]
        );
        self::assertSame(13, $o[CURLOPT_TIMEOUT]);
        self::assertSame(10, $o[CURLOPT_CONNECTTIMEOUT]);
        self::assertSame('Test/1', $o[CURLOPT_USERAGENT]);
        self::assertTrue($o[CURLOPT_FOLLOWLOCATION]);
        self::assertSame(5, $o[CURLOPT_MAXREDIRS]);
        self::assertTrue($o[CURLOPT_SSL_VERIFYPEER]);
        self::assertSame(2, $o[CURLOPT_SSL_VERIFYHOST]);
        self::assertSame(CURLPROTO_HTTP | CURLPROTO_HTTPS, $o[CURLOPT_PROTOCOLS]);
    }

    public function testOptionsForGetAndRawBody(): void
    {
        $c          = new CurlHttpClient();
        [$url, $o]  = $c->options('GET', 'https://x.example/a?z=1', ['body' => ['q' => 'v'], 'redirection' => 0]);
        self::assertSame('https://x.example/a?z=1&q=v', $url, 'pole pri GET ide do adresy');
        self::assertArrayNotHasKey(CURLOPT_POSTFIELDS, $o);
        self::assertFalse($o[CURLOPT_FOLLOWLOCATION]);
        self::assertSame('Prenota', $o[CURLOPT_USERAGENT]);
        self::assertSame(5, $o[CURLOPT_TIMEOUT], 'predvolený čas 5 s');
        $opt    = ['body' => '<xml/>', 'user-agent' => 'UA', 'sslverify' => false];
        [, $o] = $c->options('REPORT', 'https://dav.example/', $opt);
        self::assertSame('REPORT', $o[CURLOPT_CUSTOMREQUEST]);
        self::assertSame('<xml/>', $o[CURLOPT_POSTFIELDS]);
        self::assertSame('UA', $o[CURLOPT_USERAGENT]);
        self::assertFalse($o[CURLOPT_SSL_VERIFYPEER]);
        self::assertSame(0, $o[CURLOPT_SSL_VERIFYHOST]);
        [, $o] = $c->options('HEAD', 'https://x.example/');
        self::assertTrue($o[CURLOPT_NOBODY]);
        [$url] = $c->options('GET', 'https://x.example/', ['body' => []]);
        self::assertSame('https://x.example/', $url, 'prázdne pole nemení adresu');
    }

    public function testParseKeepsLastHeaderBlock(): void
    {
        $head = "HTTP/1.1 301 Moved\r\nLocation: /b\r\nX-Old: 1\r\n\r\n"
            . "HTTP/1.1 100 Continue\r\n\r\n"
            . "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nETag: \"a\"\r\n"
            . "Set-Cookie: x=1\r\nSet-Cookie: y=2\r\n\r\n";
        $res = CurlHttpClient::parse(200, $head, '{"ok":true}');
        self::assertSame(200, $res->status);
        self::assertSame('application/json', $res->header('content-type'));
        self::assertSame('"a"', $res->header('ETag'));
        self::assertSame('y=2', $res->header('set-cookie'), 'opakovaná hlavička: posledná hodnota');
        self::assertSame('', $res->header('x-old'), 'hlavičky presmerovania sa nepočítajú');
        self::assertSame(['ok' => true], $res->json());
    }

    public function testConnectionErrorThrows(): void
    {
        $this->expectException(HttpError::class);
        (new CurlHttpClient())->request('GET', 'http://127.0.0.1:1/', ['timeout' => 2]);
    }

    public function testOtherProtocolsAreRefused(): void
    {
        $this->expectException(HttpError::class);
        (new CurlHttpClient())->request('GET', 'file:///etc/hostname');
    }
}
