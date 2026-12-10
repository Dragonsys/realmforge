<?php

declare(strict_types=1);

namespace Realmforge\Core;

/**
 * Maps a method and path to a handler. Paths may hold {name} parameters, which match one path segment and are passed
 * to the handler in order. A handler returns the response body (string) or null when it sent its own output.
 */
class Router
{
    /** @var list<array{method:string, path:string, regex:string, handler:callable}> */
    private array $routes = [];

    public function get(string $path, callable $handler): void
    {
        $this->add('GET', $path, $handler);
    }

    public function post(string $path, callable $handler): void
    {
        $this->add('POST', $path, $handler);
    }

    public function add(string $method, string $path, callable $handler): void
    {
        $regex = '#^' . preg_replace('#\\\\\{([a-zA-Z_][a-zA-Z0-9_]*)\\\\\}#', '([^/]+)', preg_quote($path, '#')) . '$#';
        $this->routes[] = ['method' => strtoupper($method), 'path' => $path, 'regex' => $regex, 'handler' => $handler];
    }

    /**
     * Find the route for a request.
     * @return array{status:int, handler?:callable, params?:list<string>, allow?:list<string>}
     *   status 200 with the handler and its parameters, 404 for no such path, 405 (with allow) for a wrong method
     */
    public function match(string $method, string $uri): array
    {
        $path = (string)(parse_url($uri, PHP_URL_PATH) ?: '/');
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }
        $method = strtoupper($method) === 'HEAD' ? 'GET' : strtoupper($method);
        $allow = [];
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $path, $m)) {
                continue;
            }
            if ($route['method'] !== $method) {
                $allow[] = $route['method'];
                continue;
            }
            array_shift($m);
            return ['status' => 200, 'handler' => $route['handler'], 'params' => array_map('rawurldecode', $m)];
        }
        return $allow === [] ? ['status' => 404] : ['status' => 405, 'allow' => array_values(array_unique($allow))];
    }

    /** Run the handler for a request and print its result; prints $notFound's output for 404 and 405. */
    public function dispatch(string $method, string $uri, callable $notFound): void
    {
        $match = $this->match($method, $uri);
        if ($match['status'] !== 200) {
            if ($match['status'] === 405) {
                header('Allow: ' . implode(', ', $match['allow'] ?? []));
            }
            http_response_code($match['status']);
            echo $notFound($match['status']);
            return;
        }
        $result = ($match['handler'])(...($match['params'] ?? []));
        if (is_string($result)) {
            echo $result;
        }
    }
}
