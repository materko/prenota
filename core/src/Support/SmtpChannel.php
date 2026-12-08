<?php

/**
 * - Spojenie so serverom SMTP pre SmtpTransport: čítanie riadkov, zápis a zapnutie TLS (STARTTLS).
 * - SmtpSocket je spojenie cez sieť; testy jadra používajú vlastné spojenie bez siete.
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

interface SmtpChannel
{
    /**
     * Jeden riadok odpovede bez konca riadka, alebo null pri konci spojenia či uplynutí času.
     */
    public function readLine(): ?string;

    /**
     * Zapíše údaje bez úprav (konce riadkov dodá volajúci).
     */
    public function write(string $data): bool;

    /**
     * Zapne šifrovanie TLS na otvorenom spojení (po odpovedi 220 na STARTTLS).
     */
    public function startTls(): bool;

    /**
     * Zatvorí spojenie.
     */
    public function close(): void;
}
