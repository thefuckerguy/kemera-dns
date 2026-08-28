<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Core;

final class Router
{
    /** @var list<array{method:string,pattern:string,handler:callable}> */
    private array $routes = [];

    public function get(string $pattern, callable $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    public function add(string $method, string $pattern, callable $handler): void
    {
        $this->routes[] = ['method' => $method, 'pattern' => $pattern, 'handler' => $handler];
    }

    /**
     * @param string $path Canonical path produced by CanonicalPath before host and RBAC checks.
     */
    public function dispatch(string $method, string $path): void
    {
        $method = strtoupper($method);
        // VPN-клиенты часто делают HEAD перед загрузкой подписки. Для маршрутизации
        // HEAD использует тот же обработчик, что и GET; контроллер не выводит тело.
        $routeMethod = $method === 'HEAD' ? 'GET' : $method;
        foreach ($this->routes as $route) {
            if ($route['method'] !== $routeMethod) {
                continue;
            }
            $names = [];
            $regex = preg_replace_callback('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', static function (array $match) use (&$names): string {
                $names[] = $match[1];
                return '([^/]+)';
            }, $route['pattern']);
            if (!preg_match('#^' . $regex . '$#', $path, $matches)) {
                continue;
            }
            array_shift($matches);
            $params = [];
            foreach ($names as $index => $name) {
                $params[$name] = $matches[$index] ?? null;
            }
            ($route['handler'])(...array_values($params));
            return;
        }

        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><title>404</title><h1>Страница не найдена</h1>';
    }
}
