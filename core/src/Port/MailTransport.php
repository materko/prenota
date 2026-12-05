<?php

/**
 * - Port pre odoslanie e-mailu.
 * - Hlavičky a telo pripraví jadro, port správu len odovzdá ďalej.
 */

declare(strict_types=1);

namespace Prenota\Core\Port;

interface MailTransport
{
    /**
     * Odošle e-mail.
     *
     * @param string|list<string> $to          Príjemca alebo príjemcovia.
     * @param list<string>        $headers     Hlavičky v tvare „Meno: hodnota“.
     * @param list<string>        $attachments Cesty k prílohám.
     * @return bool True, ak systém správu prijal.
     */
    public function send(
        string|array $to,
        string $subject,
        string $body,
        array $headers = [],
        array $attachments = []
    ): bool;
}
