<?php

/**
 * - Požiadavky HTTP cez rozšírenie cURL (Grav, app) s voľbami ako wp_remote_request.
 * - Voľby: headers (pole meno => hodnota), body (reťazec alebo pole formulára), timeout (s, predvolene 5),
 *   redirection (počet presmerovaní, predvolene 5), user-agent a sslverify (predvolene true).
 * - Pole v body pri GET a HEAD pridá parametre do adresy, pri ostatných metódach sa pošle ako formulár.
 * - Mená hlavičiek odpovede sú malými písmenami; pri opakovanej hlavičke ostáva posledná hodnota.
 * - Chyba spojenia vyhodí HttpError.
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

use Prenota\Core\Http\HttpError;
use Prenota\Core\Http\HttpResponse;
use Prenota\Core\Port\HttpClient;

final class CurlHttpClient implements HttpClient
{
    public function __construct(private string $userAgent = 'Prenota')
    {
    }

    public function request(string $method, string $url, array $options = []): HttpResponse
    {
        if (!function_exists('curl_init')) {
            throw new HttpError('The cURL extension is not available.');
        }
        [$url, $curl] = $this->options($method, $url, $options);
        $ch = curl_init($url);
        if (false === $ch) {
            throw new HttpError('cURL could not be initialised.');
        }
        curl_setopt_array($ch, $curl);
        $raw = curl_exec($ch);
        if (!is_string($raw)) {
            $error = curl_error($ch);
            throw new HttpError('' !== $error ? $error : 'The request failed.');
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $size   = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        return self::parse($status, substr($raw, 0, $size), substr($raw, $size));
    }

    /**
     * Adresa a voľby cURL pre požiadavku.
     *
     * @param array<string,mixed> $options Voľby ako pri request().
     * @return array{0:string,1:array<int,mixed>}
     */
    public function options(string $method, string $url, array $options = []): array
    {
        $method  = strtoupper($method);
        $body    = $options['body'] ?? null;
        $headers = [];
        foreach ((array) ($options['headers'] ?? []) as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }
        $redirects = max(0, (int) ($options['redirection'] ?? 5));
        $timeout   = max(1, (int) ceil((float) ($options['timeout'] ?? 5)));
        $verify    = (bool) ($options['sslverify'] ?? true);
        $curl      = [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_FOLLOWLOCATION => $redirects > 0,
            CURLOPT_MAXREDIRS      => $redirects,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_SSL_VERIFYPEER => $verify,
            CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
            CURLOPT_USERAGENT      => (string) ($options['user-agent'] ?? $this->userAgent),
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER     => $headers,
        ];
        if ('HEAD' === $method) {
            $curl[CURLOPT_NOBODY] = true;
        }
        if (is_array($body) && in_array($method, ['GET', 'HEAD'], true)) {
            $url .= ($body ? (str_contains($url, '?') ? '&' : '?') . http_build_query($body) : '');
        } elseif (is_array($body)) {
            $curl[CURLOPT_POSTFIELDS] = http_build_query($body);
        } elseif (null !== $body && '' !== (string) $body) {
            $curl[CURLOPT_POSTFIELDS] = (string) $body;
        }
        return [$url, $curl];
    }

    /**
     * Odpoveď zo stavu, hlavičiek (aj po presmerovaniach) a tela.
     */
    public static function parse(int $status, string $head, string $body): HttpResponse
    {
        $blocks  = preg_split('/\r?\n\r?\n/', trim($head)) ?: [];
        $last    = (string) end($blocks);
        $headers = [];
        foreach (preg_split('/\r?\n/', $last) ?: [] as $line) {
            $pos = strpos($line, ':');
            if (false !== $pos) {
                $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
            }
        }
        return new HttpResponse($status, $body, $headers);
    }
}
