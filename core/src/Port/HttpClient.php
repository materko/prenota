<?php

/**
 * - Port pre požiadavky HTTP (Stripe, Google, CalDAV, .ics).
 * - Chyba spojenia vyhodí HttpError. Odpoveď so stavom 4xx alebo 5xx je normálna odpoveď.
 */

declare(strict_types=1);

namespace Prenota\Core\Port;

use Prenota\Core\Http\HttpError;
use Prenota\Core\Http\HttpResponse;

interface HttpClient
{
    /**
     * Pošle požiadavku.
     *
     * @param string               $method  GET, POST, PUT, DELETE, REPORT, PROPFIND…
     * @param array<string,mixed>  $options headers (array<string,string>), body (string alebo pole formulára),
     *                                      timeout (s), redirection (počet), user-agent.
     * @throws HttpError Ak spojenie zlyhá.
     */
    public function request(string $method, string $url, array $options = []): HttpResponse;
}
