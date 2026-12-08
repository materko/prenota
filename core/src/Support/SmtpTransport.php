<?php

/**
 * - Odoslanie e-mailu jadra cez SMTP (samostatná app): EHLO, STARTTLS, AUTH PLAIN alebo LOGIN, MAIL, RCPT, DATA.
 * - Nastavenia: host, port, encryption (none, starttls, tls), username, password, from, from_name, helo, timeout.
 * - Šifrovanie starttls vyžaduje ponuku STARTTLS servera; bez nej sa správa nepošle.
 * - Prihlásenie beží len pri vyplnenom mene; AUTH PLAIN má prednosť pred AUTH LOGIN.
 * - Odosielateľ obálky je from z nastavení; hlavička From jadra ostane v správe (MimeMessage).
 * - Pri chybe send() vráti false a zapíše dôvod do logu cez funkciu vrstvy; heslo sa nikdy nezapíše.
 * - Spojenie vytvorí funkcia $connect; predvolene SmtpSocket cez sieť, v testoch spojenie bez siete.
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

use Prenota\Core\Port\MailTransport;

final class SmtpTransport implements MailTransport
{
    /**
     * @var array{host:string,port:int,encryption:string,username:string,password:string,from:string,
     *            from_name:string,helo:string,timeout:int,verify:bool}
     */
    private array $cfg;

    private ?\Closure $connect;

    private ?\Closure $log;

    private string $error = '';

    /**
     * @param array<string,mixed> $config  Nastavenia SMTP.
     * @param callable|null       $connect Funkcia (array $cfg): ?SmtpChannel; predvolene SmtpSocket::open.
     * @param callable|null       $log     Funkcia (string $message) pre chyby.
     */
    public function __construct(array $config, ?callable $connect = null, ?callable $log = null)
    {
        $enc       = (string) ($config['encryption'] ?? 'none');
        $this->cfg = [
            'host'       => (string) ($config['host'] ?? '127.0.0.1'),
            'port'       => (int) ($config['port'] ?? 25),
            'encryption' => in_array($enc, ['none', 'starttls', 'tls'], true) ? $enc : 'none',
            'username'   => (string) ($config['username'] ?? ''),
            'password'   => (string) ($config['password'] ?? ''),
            'from'       => (string) ($config['from'] ?? ''),
            'from_name'  => (string) ($config['from_name'] ?? ''),
            'helo'       => (string) ($config['helo'] ?? '') ?: 'localhost',
            'timeout'    => (int) ($config['timeout'] ?? 15),
            'verify'     => (bool) ($config['verify'] ?? true),
        ];
        $this->connect = null === $connect ? null : \Closure::fromCallable($connect);
        $this->log     = null === $log ? null : \Closure::fromCallable($log);
    }

    public function send(
        string|array $to,
        string $subject,
        string $body,
        array $headers = [],
        array $attachments = []
    ): bool {
        $this->error = '';
        $domain      = (string) (substr((string) strrchr($this->cfg['from'], '@'), 1) ?: $this->cfg['helo']);
        $msg         = MimeMessage::build(
            $to,
            $subject,
            $body,
            $headers,
            $attachments,
            $this->cfg['from'],
            $this->cfg['from_name'],
            $domain
        );
        if ('' === $msg->sender() || !$msg->recipients()) {
            return $this->fail('no sender or recipient');
        }
        $channel = $this->open();
        if (null === $channel) {
            return false;
        }
        try {
            return $this->transaction($channel, $msg);
        } finally {
            $channel->close();
        }
    }

    /**
     * Dôvod poslednej chyby (bez hesla), alebo prázdny reťazec.
     */
    public function lastError(): string
    {
        return $this->error;
    }

    private function open(): ?SmtpChannel
    {
        if (null !== $this->connect) {
            $channel = ($this->connect)($this->cfg);
            return $channel instanceof SmtpChannel ? $channel : $this->none('SMTP connection failed');
        }
        $error   = '';
        $channel = SmtpSocket::open(
            $this->cfg['host'],
            $this->cfg['port'],
            $this->cfg['encryption'],
            $this->cfg['timeout'],
            $this->cfg['verify'],
            $error
        );
        return $channel ?? $this->none($error);
    }

    private function transaction(SmtpChannel $c, MimeMessage $msg): bool
    {
        if (220 !== $this->reply($c)[0]) {
            return $this->fail('no greeting');
        }
        $ext = $this->ehlo($c);
        if (null === $ext) {
            return false;
        }
        if ('starttls' === $this->cfg['encryption']) {
            if (!isset($ext['STARTTLS'])) {
                return $this->fail('the server does not offer STARTTLS');
            }
            if (!$this->command($c, 'STARTTLS', [220]) || !$c->startTls()) {
                return $this->fail('STARTTLS failed');
            }
            $ext = $this->ehlo($c);
            if (null === $ext) {
                return false;
            }
        }
        if ('' !== $this->cfg['username'] && !$this->auth($c, $ext)) {
            return false;
        }
        if (!$this->command($c, 'MAIL FROM:<' . $msg->sender() . '>', [250])) {
            return false;
        }
        foreach ($msg->recipients() as $rcpt) {
            if (!$this->command($c, 'RCPT TO:<' . $rcpt . '>', [250, 251])) {
                return false;
            }
        }
        if (!$this->command($c, 'DATA', [354])) {
            return false;
        }
        // Riadok začínajúci bodkou dostane druhú bodku (RFC 5321, 4.5.2).
        $data = (string) preg_replace('/^\./m', '..', $msg->data());
        if (!$c->write($data . ".\r\n") || 250 !== $this->reply($c)[0]) {
            return $this->fail('the server did not accept the message');
        }
        $this->command($c, 'QUIT', [221]);
        return true;
    }

    /**
     * EHLO a ponuka rozšírení servera (meno => parametre), alebo null pri chybe.
     *
     * @return array<string,string>|null
     */
    private function ehlo(SmtpChannel $c): ?array
    {
        if (!$c->write('EHLO ' . $this->cfg['helo'] . "\r\n")) {
            return $this->none('EHLO failed');
        }
        [$code, $lines] = $this->reply($c);
        if (250 !== $code) {
            return $this->none('EHLO rejected (' . $code . ')');
        }
        $ext = [];
        foreach (array_slice($lines, 1) as $line) {
            $parts                         = explode(' ', trim($line), 2);
            $ext[strtoupper($parts[0])] = strtoupper($parts[1] ?? '');
        }
        return $ext;
    }

    /**
     * @param array<string,string> $ext Rozšírenia z EHLO.
     */
    private function auth(SmtpChannel $c, array $ext): bool
    {
        $methods = explode(' ', $ext['AUTH'] ?? '');
        $user    = $this->cfg['username'];
        $pass    = $this->cfg['password'];
        if (in_array('PLAIN', $methods, true)) {
            $token = base64_encode("\0" . $user . "\0" . $pass);
            return $this->secret($c, 'AUTH PLAIN ' . $token, [235], 'AUTH PLAIN');
        }
        if (in_array('LOGIN', $methods, true)) {
            return $this->secret($c, 'AUTH LOGIN', [334], 'AUTH LOGIN')
                && $this->secret($c, base64_encode($user), [334], 'AUTH LOGIN user')
                && $this->secret($c, base64_encode($pass), [235], 'AUTH LOGIN password');
        }
        return $this->fail('the server offers no AUTH PLAIN or LOGIN');
    }

    /**
     * Príkaz s tajnými údajmi; do logu ide len $label.
     *
     * @param list<int> $ok Očakávané kódy.
     */
    private function secret(SmtpChannel $c, string $line, array $ok, string $label): bool
    {
        if (!$c->write($line . "\r\n")) {
            return $this->fail($label . ' failed');
        }
        $code = $this->reply($c)[0];
        return in_array($code, $ok, true) || $this->fail($label . ' rejected (' . $code . ')');
    }

    /**
     * @param list<int> $ok Očakávané kódy.
     */
    private function command(SmtpChannel $c, string $line, array $ok): bool
    {
        if (!$c->write($line . "\r\n")) {
            return $this->fail(strtok($line, ':') . ' failed');
        }
        [$code, $lines] = $this->reply($c);
        if (in_array($code, $ok, true)) {
            return true;
        }
        return $this->fail(strtok($line, ':') . ' rejected: ' . ($lines[count($lines) - 1] ?? ''));
    }

    /**
     * Odpoveď servera: kód a riadky (viacriadková odpoveď končí riadkom „kód medzera“).
     *
     * @return array{0:int,1:list<string>}
     */
    private function reply(SmtpChannel $c): array
    {
        $lines = [];
        for ($i = 0; $i < 100; $i++) {
            $line = $c->readLine();
            if (null === $line) {
                return [0, $lines];
            }
            $lines[] = strlen($line) > 4 ? substr($line, 4) : '';
            if (strlen($line) < 4 || '-' !== $line[3]) {
                return [(int) substr($line, 0, 3), $lines];
            }
        }
        return [0, $lines];
    }

    private function fail(string $reason): bool
    {
        $this->error = $reason;
        if (null !== $this->log) {
            ($this->log)('Prenota SMTP: ' . $reason);
        }
        return false;
    }

    /**
     * Zapíše chybu a vráti null.
     *
     * @return null
     */
    private function none(string $reason): mixed
    {
        $this->fail($reason);
        return null;
    }
}
