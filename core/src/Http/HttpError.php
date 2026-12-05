<?php

/**
 * - Chyba spojenia HTTP (DNS, časový limit, TLS). Správa je od systému a nie je preložená.
 */

declare(strict_types=1);

namespace Prenota\Core\Http;

final class HttpError extends \RuntimeException
{
}
