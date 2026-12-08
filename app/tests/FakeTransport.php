<?php

/**
 * - Zachytávač e-mailov pre testy app namiesto SMTP (port MailTransport jadra).
 */

declare(strict_types=1);

namespace Prenota\App\Tests;

use Prenota\Core\Port\MailTransport;

final class FakeTransport implements MailTransport
{
    /**
     * @var list<array{to:string,subject:string,body:string}>
     */
    public array $sent = [];

    public bool $ok = true;

    public function send(
        string|array $to,
        string $subject,
        string $body,
        array $headers = [],
        array $attachments = []
    ): bool {
        $this->sent[] = ['to' => is_array($to) ? implode(',', $to) : $to, 'subject' => $subject, 'body' => $body];
        return $this->ok;
    }
}
