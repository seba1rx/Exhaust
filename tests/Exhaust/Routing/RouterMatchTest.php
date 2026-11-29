<?php

declare(strict_types=1);

namespace tests\Exhaust\Routing;

use Exhaust\Routing\Router;
use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\RouteFixtures;

final class RouterMatchTest extends TestCase
{
    /**
     * @param array<string, string> $paths name => path
     * @param bool $check
     * @return Router
     */
    private static function router(array $paths, bool $check = true): Router
    {
        $routes = ['GET' => []];
        foreach ($paths as $name => $path) {
            $routes['GET'][$name] = RouteFixtures::route($path);
        }
        return new Router($routes, $check);
    }

    public function test_literal_route_wins_whatever_the_declaration_order(): void
    {
        $first = self::router(['show' => '/users/{id}', 'me' => '/users/me']);
        $last = self::router(['me' => '/users/me', 'show' => '/users/{id}']);

        $this->assertSame('me', $first->match('GET', '/users/me')['name']);
        $this->assertSame('me', $last->match('GET', '/users/me')['name']);
        $this->assertSame(['id' => '7'], $first->match('GET', '/users/7')['params']);
    }

    public function test_tie_goes_to_the_first_declared_route(): void
    {
        $router = self::router(['a' => '/a/{x}', 'b' => '/{y}/b'], check: false);

        $this->assertSame('a', $router->match('GET', '/a/b')['name']);
    }

    public function test_head_root_base_and_decoding(): void
    {
        $router = self::router(['base' => '/', 'file' => '/files/{name}']);

        $this->assertSame('file', $router->match('HEAD', '/files/x')['name']);
        $this->assertSame(['name' => 'a b/c'], $router->match('GET', '/files/a%20b%2Fc')['params']);
        $this->assertSame('base', $router->match('GET', '')['name']);
        $this->assertNull($router->match('GET', '/files'));
    }

    public function test_base_route_answers_root_when_no_root_path_exists(): void
    {
        $router = new Router(['GET' => ['base' => RouteFixtures::route('/home')]]);

        $this->assertSame('base', $router->match('GET', '/')['name']);
        $this->assertNull($router->match('POST', '/'));
    }

    public function test_add_route_if_missing_keeps_the_literal_order(): void
    {
        $router = self::router(['show' => '/items/{id}']);

        $this->assertTrue($router->addRouteIfMissing('GET', 'latest', RouteFixtures::route('/items/latest')));
        $this->assertFalse($router->addRouteIfMissing('GET', 'dup', RouteFixtures::route('/items/{id}/')));

        $this->assertSame('latest', $router->match('GET', '/items/latest')['name']);
        $this->assertSame('show', $router->match('GET', '/items/3')['name']);
        $this->assertNull($router->getRoutes()['GET']['latest']['session']);
    }

    public function test_add_route_if_missing_replaces_a_route_with_the_same_name(): void
    {
        $router = self::router(['exhaust.health' => '/status/{check}', 'other' => '/other']);

        $this->assertTrue($router->addRouteIfMissing('GET', 'exhaust.health', RouteFixtures::route('/health')));

        $this->assertNull($router->match('GET', '/status/db'));
        $this->assertSame('exhaust.health', $router->match('GET', '/health')['name']);
        $this->assertSame('/health', $router->getRoutes()['GET']['exhaust.health']['path']);
        $this->assertTrue($router->addRouteIfMissing('GET', 'again', RouteFixtures::route('/status/{check}')), 'the old path is free');
        $this->assertFalse($router->addRouteIfMissing('GET', 'other', RouteFixtures::route('/other')), 'an existing path still wins');
    }

    public function test_every_app_route_is_reachable(): void
    {
        $routes = RouteFixtures::appRoutes();
        $router = new Router($routes);

        foreach ($routes as $method => $byName) {
            foreach ($byName as $name => $route) {
                $path = preg_replace('/\{[^}]+\}/', 'v', $route['path']);
                $this->assertSame($name, $router->match($method, $path)['name'] ?? null, "{$method} {$path}");
            }
        }
    }
}
