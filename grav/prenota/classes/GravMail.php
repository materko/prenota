<?php

/**
 * - Odoslanie e-mailu jadra cez plugin Email (Grav), služba $grav['Email'].
 * - Telo je text; hlavička Content-Type text/html ho pošle ako HTML.
 * - Hlavičky From, Reply-To, Cc a Bcc nastavia adresy; ostatné hlavičky sa pridajú ako text.
 * - Bez hlavičky From platí plugins.email.from.
 * - Prílohy (napr. .ics) sa načítajú hneď, lebo jadro ich po odoslaní zmaže.
 * - Chýbajúci alebo vypnutý plugin Email: send() vráti false a zapíše chybu do logu Grav.
 */

declare(strict_types=1);

namespace Grav\Plugin\Prenota;

use Grav\Common\Grav;
use Prenota\Core\Port\MailTransport;

final class GravMail implements MailTransport
{
    private const TYPES = ['ics' => 'text/calendar', 'pdf' => 'application/pdf', 'png' => 'image/png'];

    public function __construct(private Grav $grav)
    {
    }

    public function send(
        string|array $to,
        string $subject,
        string $body,
        array $headers = [],
        array $attachments = []
    ): bool {
        if (!isset($this->grav['Email'])) {
            $this->log('Prenota: e-mail "' . $subject . '" was not sent, the Email plugin is not enabled.');
            return false;
        }
        $email   = $this->grav['Email'];
        $html    = false;
        $from    = '';
        $address = [];
        $other   = [];
        foreach ($headers as $line) {
            $pos = strpos($line, ':');
            if (false === $pos) {
                continue;
            }
            $name  = strtolower(trim(substr($line, 0, $pos)));
            $value = trim(substr($line, $pos + 1));
            if ('content-type' === $name) {
                $html = str_contains(strtolower($value), 'text/html');
            } elseif ('from' === $name) {
                $from = $value;
            } elseif (in_array($name, ['reply-to', 'cc', 'bcc'], true)) {
                $address[$name] = array_merge($address[$name] ?? [], self::split($value));
            } elseif ('' !== $value) {
                $other[trim(substr($line, 0, $pos))] = $value;
            }
        }
        $message = $email->message($subject, $body, $html ? 'text/html' : 'text/plain');
        $symfony = $message->getEmail();
        $symfony->to(...self::split(is_array($to) ? implode(',', $to) : $to));
        $from = '' !== $from ? $from : (string) $this->grav['config']->get('plugins.email.from');
        if ('' !== $from) {
            $symfony->from($from);
        }
        foreach ($address as $name => $list) {
            match ($name) {
                'reply-to' => $symfony->replyTo(...$list),
                'cc'       => $symfony->cc(...$list),
                default    => $symfony->bcc(...$list),
            };
        }
        foreach ($other as $name => $value) {
            $symfony->getHeaders()->addTextHeader($name, $value);
        }
        foreach ($attachments as $path) {
            if (is_file($path)) {
                $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                $symfony->attach((string) file_get_contents($path), basename($path), self::TYPES[$ext] ?? null);
            }
        }
        try {
            $ok = 1 === (int) $email->send($message);
        } catch (\Throwable $e) {
            $this->log('Prenota: e-mail "' . $subject . '" failed: ' . $e->getMessage());
            return false;
        }
        if (!$ok) {
            $this->log('Prenota: e-mail "' . $subject . '" failed: ' . (string) $email->getLastSendMessage());
        }
        return $ok;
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

    private function log(string $message): void
    {
        if (isset($this->grav['log'])) {
            $this->grav['log']->error($message);
        }
    }
}
