<?php

/**
 * - Skúšobná obsluha trás pre ApiTest.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Api;

use Prenota\Core\Api\Request;
use Prenota\Core\Api\Response;
use Prenota\Core\DomainError;
use Prenota\Core\Kernel;

final class ApiTestHandler
{
    public function __construct(Kernel $k)
    {
        unset($k);
    }

    /**
     * @return array<string,mixed>
     */
    public function ok(Request $r): array
    {
        return $r->params();
    }

    public function created(Request $r): Response
    {
        return Response::json(['id' => 1], 201);
    }

    /**
     * @return array<string,mixed>
     */
    public function fail(Request $r): array
    {
        throw new DomainError('rzv_x', 'x', 400);
    }
}
