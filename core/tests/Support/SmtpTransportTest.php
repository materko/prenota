<?php

/**
 * - Test odoslania cez SMTP (SmtpTransport) proti spojeniu bez siete s pripravenými odpoveďami servera.
 * - Test zostavenia správy (MimeMessage): hlavičky, kódovanie, príjemcovia Cc a Bcc, príloha .ics.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Support;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Support\MimeMessage;
use Prenota\Core\Support\SmtpChannel;
use Prenota\Core\Support\SmtpTransport;

final class SmtpTransportTest extends TestCase
{
    private const CFG = [
        'host' => 'mail.example.test', 'port' => 587, 'from' => 'noreply@prenota.test', 'from_name' => 'Prenota',
        'helo' => 'app.prenota.test',
    ];

    /**
     * @param list<string> $replies Riadky odpovedí.
     */
    private function channel(array $replies, bool $tls = true): FakeSmtpChannel
    {
        return new FakeSmtpChannel($replies, $tls);
    }

    /**
     * @param array<string,mixed> $cfg
     * @param list<string>        $log
     */
    private function transport(array $cfg, SmtpChannel $channel, array &$log): SmtpTransport
    {
        return new SmtpTransport(
            $cfg + self::CFG,
            static fn (array $c): SmtpChannel => $channel,
            static function (string $m) use (&$log): void {
                $log[] = $m;
            }
        );
    }

    public function testStartTlsAuthPlainAndAttachment(): void
    {
        $c = $this->channel([
            '220 mail.example.test ESMTP',
            '250-mail.example.test', '250-PIPELINING', '250-STARTTLS', '250 8BITMIME',
            '220 Go ahead',
            '250-mail.example.test', '250-AUTH LOGIN PLAIN', '250 SIZE 1000000',
            '235 OK', '250 OK', '250 OK', '250 OK', '354 Go', '250 Queued', '221 Bye',
        ]);
        $log = [];
        $ics = tempnam(sys_get_temp_dir(), 'rzv') . '.ics';
        file_put_contents($ics, "BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n");
        $t  = $this->transport(['encryption' => 'starttls', 'username' => 'user', 'password' => 'p4ss'], $c, $log);
        $ok = $t->send(
            'Eva Nová <eva@example.test>',
            'Rezervácia potvrdená',
            ".bodka na začiatku\nriadok 2",
            ['From: Salón Krása <salon@example.test>', 'Reply-To: owner@example.test', 'Bcc: copy@example.test'],
            [$ics]
        );
        unlink($ics);
        self::assertTrue($ok, implode(', ', $log));
        self::assertSame([], $log);
        self::assertTrue($c->tlsOn);
        self::assertTrue($c->closed);
        $w = $c->written;
        self::assertSame("EHLO app.prenota.test\r\n", $w[0]);
        self::assertSame("STARTTLS\r\n", $w[1]);
        self::assertSame("EHLO app.prenota.test\r\n", $w[2]);
        self::assertSame('AUTH PLAIN ' . base64_encode("\0user\0p4ss") . "\r\n", $w[3]);
        self::assertSame("MAIL FROM:<noreply@prenota.test>\r\n", $w[4]);
        self::assertSame("RCPT TO:<eva@example.test>\r\n", $w[5]);
        self::assertSame("RCPT TO:<copy@example.test>\r\n", $w[6]);
        self::assertSame("DATA\r\n", $w[7]);
        $data = $w[8];
        self::assertStringEndsWith("\r\n.\r\n", $data);
        $from = 'From: =?UTF-8?B?' . base64_encode('Salón Krása') . '?= <salon@example.test>';
        self::assertStringContainsString($from, $data);
        self::assertStringContainsString('To: =?UTF-8?B?' . base64_encode('Eva Nová') . '?= <eva@example.test>', $data);
        self::assertStringContainsString("Reply-To: owner@example.test\r\n", $data);
        self::assertStringNotContainsString('copy@example.test', $data, 'Bcc nie je v hlavičkách');
        self::assertStringContainsString('Subject: =?UTF-8?B?' . base64_encode('Rezervácia potvrdená') . '?=', $data);
        self::assertStringContainsString("\r\n..bodka na za", $data, 'bodka na začiatku riadka je zdvojená');
        self::assertStringContainsString('Content-Type: multipart/mixed; boundary=', $data);
        self::assertStringContainsString('Content-Type: text/calendar; charset=utf-8; name="', $data);
        self::assertStringContainsString(base64_encode("BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n"), $data);
        self::assertSame("QUIT\r\n", $w[9]);
    }

    public function testAuthLoginAndHtml(): void
    {
        $c = $this->channel([
            '220 hi', '250-x', '250 AUTH LOGIN', '334 VXNlcm5hbWU6', '334 UGFzc3dvcmQ6', '235 ok',
            '250 ok', '250 ok', '354 go', '250 ok', '221 bye',
        ]);
        $log = [];
        $ok  = $this->transport(['username' => 'u', 'password' => 'secret-pw'], $c, $log)->send(
            ['a@example.test'],
            'Hello',
            '<p>Hi</p>',
            ['Content-Type: text/html; charset=UTF-8']
        );
        self::assertTrue($ok, implode(', ', $log));
        self::assertSame(["EHLO app.prenota.test\r\n", "AUTH LOGIN\r\n", base64_encode('u') . "\r\n",
            base64_encode('secret-pw') . "\r\n"], array_slice($c->written, 0, 4));
        self::assertStringContainsString('From: "Prenota" <noreply@prenota.test>', $c->written[7]);
        self::assertStringContainsString("Content-Type: text/html; charset=utf-8\r\n", $c->written[7]);
        self::assertStringContainsString("Subject: Hello\r\n", $c->written[7]);
    }

    public function testFailuresReturnFalseAndNeverLogPassword(): void
    {
        $log = [];
        $c   = $this->channel(['220 hi', '250-x', '250 AUTH PLAIN', '535 Authentication failed']);
        $t   = $this->transport(['username' => 'u', 'password' => 'top-secret'], $c, $log);
        self::assertFalse($t->send('a@example.test', 'S', 'B'));
        self::assertSame('AUTH PLAIN rejected (535)', $t->lastError());
        self::assertStringNotContainsString('top-secret', implode("\n", $log));
        self::assertStringNotContainsString(base64_encode("\0u\0top-secret"), implode("\n", $log));
        self::assertTrue($c->closed);

        $log = [];
        $c   = $this->channel(['220 hi', '250 x']);
        $t   = $this->transport(['encryption' => 'starttls'], $c, $log);
        self::assertFalse($t->send('a@example.test', 'S', 'B'));
        self::assertSame('the server does not offer STARTTLS', $t->lastError());

        $c = $this->channel(['220 hi', '250-x', '250 STARTTLS', '220 go'], false);
        $t = $this->transport(['encryption' => 'starttls'], $c, $log);
        self::assertFalse($t->send('a@example.test', 'S', 'B'), 'zlyhané TLS nepošle správu bez šifrovania');
        self::assertNotContains("MAIL FROM:<noreply@prenota.test>\r\n", $c->written);

        $c = $this->channel(['220 hi', '250 x', '250 ok', '550 No such user']);
        $t = $this->transport([], $c, $log);
        self::assertFalse($t->send('a@example.test', 'S', 'B'));
        self::assertSame('RCPT TO rejected: No such user', $t->lastError());

        $c = $this->channel(['554 go away']);
        $t = $this->transport([], $c, $log);
        self::assertFalse($t->send('a@example.test', 'S', 'B'));
        self::assertSame('no greeting', $t->lastError());

        $t = new SmtpTransport(self::CFG, static fn (): ?SmtpChannel => null);
        self::assertFalse($t->send('a@example.test', 'S', 'B'));
        self::assertSame('SMTP connection failed', $t->lastError());

        $t = new SmtpTransport(['from' => ''] + self::CFG, static fn (): ?SmtpChannel => null);
        self::assertFalse($t->send('not an address', 'S', 'B'));
        self::assertSame('no sender or recipient', $t->lastError());
    }

    public function testMimeHeaderInjectionAndEncoding(): void
    {
        $m = MimeMessage::build(
            "a@example.test\r\nBcc: evil@example.test",
            "Subject\r\nBcc: evil@example.test",
            'Body',
            ["X-Custom: ok\r\nBcc: evil@example.test", 'Bad Header: x', 'Cc: Ján <cc@example.test>'],
            ['/does/not/exist.ics'],
            'noreply@prenota.test',
            '',
            'prenota.test',
            1800000000
        );
        self::assertSame('noreply@prenota.test', $m->sender());
        self::assertSame(['cc@example.test'], $m->recipients(), 'zlá adresa sa vynechá, Cc je príjemca');
        $head = explode("\r\n\r\n", $m->data(), 2)[0];
        foreach (explode("\r\n", $head) as $line) {
            self::assertDoesNotMatchRegularExpression('/^Bcc:/i', $line);
        }
        self::assertStringContainsString("Date: Fri, 15 Jan 2027 08:00:00 +0000\r\n", $head);
        self::assertStringContainsString("X-Custom: ok  Bcc: evil@example.test\r\n", $head);
        self::assertStringNotContainsString('Bad Header', $head);
        self::assertStringContainsString('Cc: =?UTF-8?B?' . base64_encode('Ján') . '?= <cc@example.test>', $head);
        self::assertStringContainsString('Message-ID: <', $head);
        self::assertStringContainsString("@prenota.test>\r\n", $head);
        self::assertStringEndsWith('Content-Transfer-Encoding: quoted-printable', $head);
        self::assertSame('a=?UTF-8?B?w6E=?=', 'a' . MimeMessage::encode('á'));
        self::assertSame('plain', MimeMessage::encode('plain'));
        self::assertStringContainsString("\r\n ", MimeMessage::encode(str_repeat('č', 40)), 'dlhý text sa zalomí');
        self::assertSame('x@example.test', MimeMessage::email('Meno <x@example.test>'));
        self::assertSame('', MimeMessage::email('Meno <nie>'));
    }
}
