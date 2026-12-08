<?php

/**
 * - Skúšobná obsluha trás pre DispatcherTest.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Api;

use Prenota\Core\Api\Request;
use Prenota\Core\Api\Response;
use Prenota\Core\DomainError;
use Prenota\Core\Kernel;

final class DispatcherTestHandler
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * @return array<string,mixed>
     */
    public function echo(Request $r): array
    {
        return [
            'params' => $r->params(),
            'json'   => $r->json(),
            'body'   => $r->body(),
            'method' => $r->method(),
            'route'  => $r->route(),
            'header' => $r->header('x-test'),
            'ip'     => $r->ip(),
            'locale' => $this->k->translator()->locale(),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public function fail(Request $r): array
    {
        if ('status' === $r->param('kind')) {
            throw new DomainError('rzv_x', 'Zlé', 422, ['field' => 'email']);
        }
        throw new DomainError('rzv_y', 'Bez stavu');
    }

    public function page(Request $r): Response
    {
        return Response::page('<p>ž</p>', 'text/html; charset=utf-8', 203, ['X-Robots-Tag' => 'noindex']);
    }

    public function go(Request $r): Response
    {
        return Response::redirect('https://pay.example/x');
    }
}
