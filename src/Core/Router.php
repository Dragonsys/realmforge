<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Finds the handler for a request (docs/CORE_SPEC.md#router). A route's path is compared one segment at a time: a
 * segment written {name} takes any one non-empty segment and hands it to the handler; every other segment must be
 * equal, character for character. A handler returns the page (string) or null when it sent its own output.
 */
class Router
{
    /** @var list<array{method:string, segments:list<string>, handler:callable}> */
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
        $this->routes[] = ['method' => strtoupper($method), 'segments' => self::segments($path), 'handler' => $handler];
    }

    /**
     * @return array{status:int, handler?:callable, params?:list<string>, allow?:list<string>}
     *   200 with the handler and its placeholder values, 404 for an unknown path, 405 with the allowed methods
     */
    public function match(string $method, string $uri): array
    {
        $method = strtoupper($method);
        if ($method === 'HEAD') {
            $method = 'GET';
        }
        $wanted = self::segments((string)parse_url($uri, PHP_URL_PATH));
        $allow = [];
        foreach ($this->routes as $route) {
            $values = self::bind($route['segments'], $wanted);
            if ($values === null) {
                continue;
            }
            if ($route['method'] === $method) {
                return ['status' => 200, 'handler' => $route['handler'], 'params' => $values];
            }
            if (!in_array($route['method'], $allow, true)) {
                $allow[] = $route['method'];
            }
        }
        return $allow === [] ? ['status' => 404] : ['status' => 405, 'allow' => $allow];
    }

    /** Run the matching handler and print its page; for 404 and 405, print what $notFound builds for the status. */
    public function dispatch(string $method, string $uri, callable $notFound): void
    {
        $found = $this->match($method, $uri);
        if ($found['status'] === 200) {
            $page = ($found['handler'])(...($found['params'] ?? []));
            if (is_string($page)) {
                echo $page;
            }
            return;
        }
        http_response_code($found['status']);
        if (isset($found['allow'])) {
            header('Allow: ' . implode(', ', $found['allow']));
        }
        echo $notFound($found['status']);
    }

    /**
     * The segments of a path; "/" and "" have none, and one trailing slash is ignored.
     * @return list<string>
     */
    private static function segments(string $path): array
    {
        $path = trim($path);
        if (str_ends_with($path, '/')) {
            $path = substr($path, 0, -1);
        }
        return $path === '' ? [] : explode('/', ltrim($path, '/'));
    }

    /**
     * The decoded placeholder values when $actual fits $pattern, or null when it doesn't.
     * @param list<string> $pattern @param list<string> $actual
     * @return list<string>|null
     */
    private static function bind(array $pattern, array $actual): ?array
    {
        if (count($pattern) !== count($actual)) {
            return null;
        }
        $values = [];
        foreach ($pattern as $i => $segment) {
            if (self::isPlaceholder($segment)) {
                if ($actual[$i] === '') {
                    return null;
                }
                $values[] = rawurldecode($actual[$i]);
            } elseif ($segment !== $actual[$i]) {
                return null;
            }
        }
        return $values;
    }

    private static function isPlaceholder(string $segment): bool
    {
        return strlen($segment) > 2 && $segment[0] === '{' && str_ends_with($segment, '}');
    }
}
