<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Router;

final class RouterTest extends TestCase
{
    private function router(): Router
    {
        $r = new Router();
        $r->get('/', fn() => 'home');
        $r->get('/admin', fn() => 'admin');
        $r->post('/admin/tasks/{name}/run', fn(string $name) => "run $name");
        $r->get('/empire/{id}/land/{type}', fn(string $id, string $type) => "$id:$type");
        return $r;
    }

    public function testMatchesStaticPaths(): void
    {
        $m = $this->router()->match('GET', '/admin');
        $this->assertSame(200, $m['status']);
        $this->assertSame('admin', ($m['handler'])());
    }

    public function testPassesParametersInOrder(): void
    {
        $m = $this->router()->match('GET', '/empire/42/land/farm?x=1');
        $this->assertSame(['42', 'farm'], $m['params']);
        $this->assertSame('42:farm', ($m['handler'])(...$m['params']));
    }

    public function testDecodesParameters(): void
    {
        $m = $this->router()->match('POST', '/admin/tasks/a%20b/run');
        $this->assertSame(['a b'], $m['params']);
    }

    public function testParameterMatchesOneSegmentOnly(): void
    {
        $this->assertSame(404, $this->router()->match('POST', '/admin/tasks/a/b/run')['status']);
    }

    public function testUnknownPathIs404(): void
    {
        $this->assertSame(404, $this->router()->match('GET', '/nope')['status']);
    }

    public function testWrongMethodIs405WithAllow(): void
    {
        $m = $this->router()->match('POST', '/admin');
        $this->assertSame(405, $m['status']);
        $this->assertSame(['GET'], $m['allow']);
    }

    public function testTrailingSlashAndHead(): void
    {
        $this->assertSame(200, $this->router()->match('GET', '/admin/')['status']);
        $this->assertSame(200, $this->router()->match('HEAD', '/')['status']);
    }

    public function testRegexCharactersInPathsAreLiteral(): void
    {
        $r = new Router();
        $r->get('/a.b', fn() => 'x');
        $this->assertSame(404, $r->match('GET', '/aXb')['status']);
        $this->assertSame(200, $r->match('GET', '/a.b')['status']);
    }
}
