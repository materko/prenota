<?php

/**
 * - Zostaví správu e-mailu (RFC 5322 a MIME) z volania MailTransport::send pre SmtpTransport.
 * - Hlavičky jadra sú riadky „Meno: hodnota“; Content-Type text/html pošle telo ako HTML.
 * - From, Reply-To, Cc a Bcc nastavia adresy; Bcc sa do hlavičiek nezapíše, len medzi príjemcov.
 * - Bez hlavičky From platí odosielateľ z nastavení SMTP.
 * - Text mimo ASCII v predmete a v menách je kódovaný podľa RFC 2047, telo cez quoted-printable.
 * - Prílohy (napr. .ics) sú base64 v multipart/mixed; typ určí prípona súboru.
 * - Znaky konca riadka v hodnotách hlavičiek sa odstránia (žiadne vloženie hlavičky).
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

final class MimeMessage
{
    private const TYPES = [
        'ics' => 'text/calendar; charset=utf-8',
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'csv' => 'text/csv; charset=utf-8',
    ];

    /**
     * @param string       $sender     Adresa odosielateľa obálky (MAIL FROM).
     * @param list<string> $recipients Adresy príjemcov (RCPT TO) vrátane Cc a Bcc.
     * @param string       $data       Celá správa s koncami riadkov CRLF.
     */
    private function __construct(private string $sender, private array $recipients, private string $data)
    {
    }

    /**
     * Zostaví správu.
     *
     * @param string|list<string> $to          Príjemca alebo príjemcovia.
     * @param list<string>        $headers     Hlavičky „Meno: hodnota“.
     * @param list<string>        $attachments Cesty k prílohám.
     * @param string              $from        Odosielateľ z nastavení (adresa).
     * @param string              $fromName    Meno odosielateľa z nastavení.
     * @param string              $domain      Doména pre Message-ID.
     */
    public static function build(
        string|array $to,
        string $subject,
        string $body,
        array $headers,
        array $attachments,
        string $from,
        string $fromName = '',
        string $domain = 'localhost',
        int $time = 0
    ): self {
        $html    = false;
        $fromHdr = '' !== $from ? self::address($fromName, $from) : '';
        $lists   = ['reply-to' => [], 'cc' => [], 'bcc' => []];
        $other   = [];
        foreach ($headers as $line) {
            $pos = strpos($line, ':');
            if (false === $pos) {
                continue;
            }
            $name  = trim(self::clean(substr($line, 0, $pos)));
            $value = trim(self::clean(substr($line, $pos + 1)));
            $lower = strtolower($name);
            if ('content-type' === $lower) {
                $html = str_contains(strtolower($value), 'text/html');
            } elseif ('from' === $lower) {
                $fromHdr = $value;
            } elseif (isset($lists[$lower])) {
                $lists[$lower] = array_merge($lists[$lower], self::split($value));
            } elseif ('' !== $value && 1 === preg_match('/^[A-Za-z0-9-]+$/', $name)) {
                $other[] = $name . ': ' . $value;
            }
        }
        $to    = self::split(self::clean(is_array($to) ? implode(',', $to) : $to));
        $rcpt  = [];
        foreach (array_merge($to, $lists['cc'], $lists['bcc']) as $a) {
            $email = self::email($a);
            if ('' !== $email && !in_array($email, $rcpt, true)) {
                $rcpt[] = $email;
            }
        }
        $sender = '' !== $from ? $from : self::email($fromHdr);
        $time   = $time > 0 ? $time : time();
        $out    = [
            'Date: ' . gmdate('D, d M Y H:i:s', $time) . ' +0000',
            'From: ' . self::encodeAddress($fromHdr),
            'To: ' . implode(', ', array_map([self::class, 'encodeAddress'], $to)),
        ];
        if ($lists['cc']) {
            $out[] = 'Cc: ' . implode(', ', array_map([self::class, 'encodeAddress'], $lists['cc']));
        }
        if ($lists['reply-to']) {
            $out[] = 'Reply-To: ' . implode(', ', array_map([self::class, 'encodeAddress'], $lists['reply-to']));
        }
        $out[] = 'Subject: ' . self::encode(self::clean($subject));
        $out[] = 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . self::clean($domain) . '>';
        $out[] = 'MIME-Version: 1.0';
        $out   = array_merge($out, $other);
        $type  = ($html ? 'text/html' : 'text/plain') . '; charset=utf-8';
        $text  = self::lines(quoted_printable_encode(self::lines($body)));
        $files = array_values(array_filter($attachments, 'is_file'));
        if (!$files) {
            $out[] = 'Content-Type: ' . $type;
            $out[] = 'Content-Transfer-Encoding: quoted-printable';
            return new self($sender, $rcpt, implode("\r\n", $out) . "\r\n\r\n" . $text . "\r\n");
        }
        $boundary = '=_prenota_' . bin2hex(random_bytes(8));
        $out[]    = 'Content-Type: multipart/mixed; boundary="' . $boundary . '"';
        $parts    = '--' . $boundary . "\r\nContent-Type: " . $type
            . "\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . $text . "\r\n";
        foreach ($files as $path) {
            $name   = self::clean(basename($path));
            $ext    = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $parts .= '--' . $boundary . "\r\nContent-Type: " . (self::TYPES[$ext] ?? 'application/octet-stream')
                . '; name="' . addcslashes($name, '"\\') . '"'
                . "\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\""
                . addcslashes($name, '"\\') . "\"\r\n\r\n"
                . rtrim(chunk_split(base64_encode((string) file_get_contents($path)), 76, "\r\n")) . "\r\n";
        }
        $parts .= '--' . $boundary . "--\r\n";
        return new self($sender, $rcpt, implode("\r\n", $out) . "\r\n\r\n" . $parts);
    }

    public function sender(): string
    {
        return $this->sender;
    }

    /**
     * @return list<string>
     */
    public function recipients(): array
    {
        return $this->recipients;
    }

    /**
     * Celá správa s koncami riadkov CRLF (bez bodkového zdvojenia SMTP).
     */
    public function data(): string
    {
        return $this->data;
    }

    /**
     * Adresa z „Meno <adresa>“ alebo samotnej adresy; neplatná adresa dá prázdny reťazec.
     */
    public static function email(string $address): string
    {
        $address = trim($address);
        if (preg_match('/<([^<>]+)>\s*$/', $address, $m)) {
            $address = trim($m[1]);
        }
        return false !== filter_var($address, FILTER_VALIDATE_EMAIL) ? $address : '';
    }

    /**
     * Text hlavičky podľa RFC 2047 (base64 UTF-8), ak obsahuje znaky mimo ASCII.
     */
    public static function encode(string $text): string
    {
        if (1 !== preg_match('/[^\x20-\x7e]/', $text)) {
            return $text;
        }
        $out   = [];
        $chunk = '';
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            if (strlen($chunk . $char) > 45) {
                $out[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
                $chunk = '';
            }
            $chunk .= $char;
        }
        $out[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
        return implode("\r\n ", $out);
    }

    /**
     * „Meno <adresa>“ s menom kódovaným podľa RFC 2047.
     */
    private static function encodeAddress(string $address): string
    {
        $address = trim($address);
        if (!preg_match('/^(.*?)\s*<([^<>]+)>\s*$/', $address, $m)) {
            return $address;
        }
        return self::address(trim($m[1], " \t\""), $m[2]);
    }

    private static function address(string $name, string $email): string
    {
        $name = trim(self::clean($name));
        if ('' === $name) {
            return $email;
        }
        $name = 1 === preg_match('/[^\x20-\x7e]/', $name) ? self::encode($name) : '"' . addcslashes($name, '"\\') . '"';
        return $name . ' <' . $email . '>';
    }

    /**
     * Adresy oddelené čiarkou (aj „Meno <adresa>“).
     *
     * @return list<string>
     */
    private static function split(string $list): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $list)), fn (string $a): bool => '' !== $a));
    }

    /**
     * Text bez znakov konca riadka a bez nulového znaku.
     */
    private static function clean(string $value): string
    {
        return str_replace(["\r", "\n", "\0"], ' ', $value);
    }

    /**
     * Konce riadkov CRLF.
     */
    private static function lines(string $text): string
    {
        return (string) preg_replace('/\r\n|\r|\n/', "\r\n", $text);
    }
}
