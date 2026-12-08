<?php

/**
 * - Odosielanie e-mailov firmy cez pravidlá stavu (TenantPolicy) pred SMTP.
 * - Firma v skúšobnej dobe pošle najviac trial_mail_limit e-mailov za deň (UTC), aby sa skúška nedala zneužiť na spam.
 * - Firma bez práva zápisu (expired, suspended) e-maily neposiela; system() povolí e-mail účtu (obnova hesla).
 * - Počítadlo dňa je voľba prenota_mail_day v databáze firmy; limit platí aj pre e-maily v system().
 * - Zablokovaný e-mail vráti false a zapíše do logu len dôvod a firmu, bez adries a obsahu.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Port\MailTransport;
use Prenota\Core\Port\Options;

final class MailGuard implements MailTransport
{
    /**
     * Voľba s počtom e-mailov dňa: „Y-m-d|počet“.
     */
    public const OPTION = 'prenota_mail_day';

    private int $system = 0;

    /**
     * @param \Closure(string):void $log
     */
    public function __construct(
        private MailTransport $inner,
        private Tenant $tenant,
        private TenantPolicy $policy,
        private Options $options,
        private \Closure $log
    ) {
    }

    public function send(
        string|array $to,
        string $subject,
        string $body,
        array $headers = [],
        array $attachments = []
    ): bool {
        $limit = $this->policy->mailLimit($this->tenant);
        if ($limit < 0 && 0 === $this->system) {
            ($this->log)('mail not sent: the tenant is ' . $this->policy->status($this->tenant));
            return false;
        }
        if ($limit > 0) {
            $day   = gmdate('Y-m-d', $this->policy->now());
            $value = explode('|', (string) $this->options->get(self::OPTION, ''), 2);
            $count = $day === $value[0] ? (int) ($value[1] ?? 0) : 0;
            if ($count >= $limit) {
                ($this->log)('mail not sent: the daily mail limit of the trial (' . $limit . ') is reached');
                return false;
            }
            $this->options->set(self::OPTION, $day . '|' . ($count + 1));
        }
        return $this->inner->send($to, $subject, $body, $headers, $attachments);
    }

    /**
     * Zavolá funkciu, v ktorej smie ísť e-mail účtu aj pri firme bez práva zápisu (obnova hesla, pozvánka).
     *
     * @template T
     * @param callable():T $callback
     * @return T
     */
    public function system(callable $callback): mixed
    {
        $this->system++;
        try {
            return $callback();
        } finally {
            $this->system--;
        }
    }
}
