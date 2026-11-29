<?php

declare(strict_types=1);

namespace tests\Exhaust\Routing;

use Exhaust\Routing\Route;
use PHPUnit\Framework\TestCase;

final class RouteSessionTest extends TestCase
{
    public function test_read_only_session_sets_the_mode(): void
    {
        $routes = new Route();
        $routes->get('/a', ['C', 'a'])->readOnlySession()->name('a');
        $routes->get('/b', ['C', 'b'])->readOnlySession(false)->name('b');

        $this->assertSame('readonly', $routes->all('GET')['a']['session']);
        $this->assertSame('write', $routes->all('GET')['b']['session']);
    }

    public function test_routes_without_session_group_keep_the_1_1_shape(): void
    {
        $routes = new Route();
        $routes->get('/a', ['C', 'a'])->name('a');
        $routes->group(['prefix' => 'x'], fn (Route $r) => $r->get('/b', ['C', 'b'])->name('b'));

        $this->assertArrayNotHasKey('session', $routes->all('GET')['a']);
        $this->assertArrayNotHasKey('session', $routes->all('GET')['b']);
    }

    public function test_innermost_group_wins_and_route_method_overrides(): void
    {
        $routes = new Route();
        $routes->group(['session' => 'readonly'], function (Route $r): void {
            $r->get('/outer', ['C', 'o'])->name('outer');
            $r->group(['session' => 'write'], fn (Route $r) => $r->get('/inner', ['C', 'i'])->name('inner'));
            $r->group(['prefix' => 'p'], fn (Route $r) => $r->get('/kept', ['C', 'k'])->name('kept'));
            $r->get('/own', ['C', 'w'])->readOnlySession(false)->name('own');
        });

        $get = $routes->all('GET');
        $this->assertSame(['readonly', 'write', 'readonly', 'write'], [$get['outer']['session'], $get['inner']['session'], $get['kept']['session'], $get['own']['session']]);
    }

    public function test_null_group_mode_inherits(): void
    {
        $routes = new Route();
        $routes->group(['session' => 'readonly'], function (Route $r): void {
            $r->group(['session' => null], fn (Route $r) => $r->get('/a', ['C', 'a'])->name('a'));
        });
        $routes->group(['session' => null], fn (Route $r) => $r->get('/b', ['C', 'b'])->name('b'));

        $this->assertSame('readonly', $routes->all('GET')['a']['session']);
        $this->assertArrayNotHasKey('session', $routes->all('GET')['b']);
    }

    public function test_unknown_group_mode_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown session mode 'lazy'");
        (new Route())->group(['session' => 'lazy'], fn (Route $r) => null);
    }

    public function test_non_string_group_mode_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Route())->group(['session' => true], fn (Route $r) => null);
    }
}
