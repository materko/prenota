<?php

/**
 * - Spojenie SMTP bez siete pre testy: odpovede servera sú pripravené v poradí, zapísané príkazy sú v $written.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Support;

use Prenota\Core\Support\SmtpChannel;

final class FakeSmtpChannel implements SmtpChannel
{
    /** @var list<string> */
    public array $written = [];

    public bool $tlsOn = false;

    public bool $closed = false;

    /**
     * @param list<string> $replies Riadky odpovedí servera.
     * @param bool         $tls     Či sa podarí zapnúť TLS.
     */
    public function __construct(private array $replies, private bool $tls = true)
    {
    }

    public function readLine(): ?string
    {
        return array_shift($this->replies);
    }

    public function write(string $data): bool
    {
        $this->written[] = $data;
        return true;
    }

    public function startTls(): bool
    {
        $this->tlsOn = $this->tls;
        return $this->tls;
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
