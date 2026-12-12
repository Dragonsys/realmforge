<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * A module's routes: every path is put under /m/<name>/, so a module cannot take over another page. A ruleset class's
 * pages use it too, under /r/<key>/.
 */
final class ModuleRoutes
{
    public function __construct(private Router $router, private string $name, private string $prefix = '/m/') {}

    public function get(string $path, callable $handler): void
    {
        $this->router->get($this->full($path), $handler);
    }

    public function post(string $path, callable $handler): void
    {
        $this->router->post($this->full($path), $handler);
    }

    private function full(string $path): string
    {
        $path = trim($path, '/');
        if (str_contains($path, '..')) {
            throw new \InvalidArgumentException("Bad module path: $path");
        }
        return $this->prefix . $this->name . ($path === '' ? '' : '/' . $path);
    }
}
