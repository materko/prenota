<?php

/**
 * - Nájde trasu k požiadavke a zavolá jej obsluhu.
 * - Obsluha vráti pole alebo Response. Router z poľa urobí odpoveď JSON so stavom 200.
 * - Chybu obsluhy (DomainError) router nezachytí. Vrstva ju prevedie na svoj tvar chyby.
 * - add() pridá trasu vrstvy za trasy jadra (napr. trasa, ktorú jadro nemá, alebo test).
 */

declare(strict_types=1);

namespace Prenota\Core\Api;

use Prenota\Core\Kernel;

final class Router
{
    /**
     * @var list<Route>|null
     */
    private ?array $routes = null;

    public function __construct(private Kernel $k)
    {
    }

    /**
     * @return list<Route>
     */
    public function routes(): array
    {
        return $this->routes ??= Routes::all();
    }

    /**
     * Pridá trasu za trasy jadra.
     */
    public function add(Route $route): void
    {
        $this->routes   = $this->routes();
        $this->routes[] = $route;
    }

    /**
     * Trasa a parametre z cesty, alebo null.
     *
     * @return array{0:Route,1:array<string,string>}|null
     */
    public function find(string $method, string $path): ?array
    {
        foreach ($this->routes() as $route) {
            $args = $route->match($method, $path);
            if (null !== $args) {
                return [$route, $args];
            }
        }
        return null;
    }

    /**
     * Zavolá obsluhu trasy. Prístup kontroluje volajúci (Route::allows).
     */
    public function handle(Route $route, Request $request): Response
    {
        $handler = $this->k->get($route->handlerClass());
        $result  = $handler->{$route->action()}($request);
        return $result instanceof Response ? $result : Response::json($result);
    }
}
