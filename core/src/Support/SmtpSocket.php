<?php

/**
 * - Spojenie SMTP cez sieť (stream_socket_client) pre SmtpTransport.
 * - Šifrovanie tls otvorí spojenie hneď cez TLS (port 465); starttls ho zapne až príkazom STARTTLS (port 587).
 * - Certifikát servera sa overuje; overenie vypne len nastavenie verify = false (lokálne testy).
 * - open() vráti null, ak sa spojenie nepodarí; dôvod je v $error.
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

final class SmtpSocket implements SmtpChannel
{
    /**
     * @param resource $stream
     */
    private function __construct(private $stream)
    {
    }

    /**
     * Otvorí spojenie, alebo vráti null.
     *
     * @param string $encryption none, starttls alebo tls.
     * @param string $error      Dôvod chyby (výstup).
     */
    public static function open(
        string $host,
        int $port,
        string $encryption,
        int $timeout,
        bool $verify,
        string &$error = ''
    ): ?self {
        $context = stream_context_create(['ssl' => [
            'verify_peer'       => $verify,
            'verify_peer_name'  => $verify,
            'allow_self_signed' => !$verify,
            'peer_name'         => $host,
        ]]);
        $scheme = 'tls' === $encryption ? 'ssl' : 'tcp';
        $errno  = 0;
        $errstr = '';
        $stream = @stream_socket_client(
            $scheme . '://' . $host . ':' . $port,
            $errno,
            $errstr,
            max(1, $timeout),
            STREAM_CLIENT_CONNECT,
            $context
        );
        if (!is_resource($stream)) {
            $error = 'SMTP connection failed: ' . ('' !== $errstr ? $errstr : 'error ' . $errno);
            return null;
        }
        stream_set_timeout($stream, max(1, $timeout));
        return new self($stream);
    }

    public function readLine(): ?string
    {
        $line = fgets($this->stream, 1024);
        return false === $line ? null : rtrim($line, "\r\n");
    }

    public function write(string $data): bool
    {
        $len = strlen($data);
        for ($done = 0; $done < $len; $done += $n) {
            $n = fwrite($this->stream, substr($data, $done));
            if (false === $n || 0 === $n) {
                return false;
            }
        }
        return true;
    }

    public function startTls(): bool
    {
        $method = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
        if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
            $method |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
        }
        return true === @stream_socket_enable_crypto($this->stream, true, $method);
    }

    public function close(): void
    {
        fclose($this->stream);
    }
}
