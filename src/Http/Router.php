<?php

declare(strict_types=1);

namespace App\Http;

use App\Domain\Role;
use App\Exception\MethodNotAllowedException;

/**
 * Roteador simples com parâmetros nomeados: '/tickets/{id}' casa com '/tickets/42'.
 * Cada rota declara se exige login e quais perfis podem acessá-la.
 */
final class Router
{
    /** @var list<Route> */
    private array $routes = [];

    /**
     * @param array{0: class-string, 1: string} $handler
     * @param list<Role>|null $roles null = qualquer usuário logado
     */
    public function get(string $pattern, array $handler, bool $auth = true, ?array $roles = null): void
    {
        $this->add('GET', $pattern, $handler, $auth, $roles);
    }

    /**
     * @param array{0: class-string, 1: string} $handler
     * @param list<Role>|null $roles
     */
    public function post(string $pattern, array $handler, bool $auth = true, ?array $roles = null): void
    {
        $this->add('POST', $pattern, $handler, $auth, $roles);
    }

    /**
     * @param array{0: class-string, 1: string} $handler
     * @param list<Role>|null $roles
     */
    public function add(string $method, string $pattern, array $handler, bool $auth, ?array $roles): void
    {
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>\d+)', $pattern) . '$#';
        $this->routes[] = new Route($method, $pattern, $regex, $handler, $auth, $roles);
    }

    /**
     * @return array{0: Route, 1: array<string, string>}|null
     *
     * @throws MethodNotAllowedException se o caminho existe mas com outro método
     */
    public function match(string $method, string $path): ?array
    {
        $method = $method === 'HEAD' ? 'GET' : $method;
        $pathMatched = false;
        foreach ($this->routes as $route) {
            if (preg_match($route->regex, $path, $matches) !== 1) {
                continue;
            }
            $pathMatched = true;
            if ($route->method !== $method) {
                continue;
            }
            $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);

            return [$route, array_map('strval', $params)];
        }
        if ($pathMatched) {
            throw new MethodNotAllowedException();
        }

        return null;
    }

    /**
     * @return list<Route>
     */
    public function routes(): array
    {
        return $this->routes;
    }
}
