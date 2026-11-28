<?php

declare(strict_types=1);

namespace tests\Exhaust\Routing;

use Exhaust\Request\Request;
use Exhaust\Response\Response;
use Exhaust\Routing\Route;
use Exhaust\Routing\Router;
use PHPUnit\Framework\TestCase;

final class DispatchTestController
{
    /** @var array<int, mixed> */
    public static array $calls = [];

    public function show(string $storeId, string $orderId, array $payload): Response
    {
        self::$calls[] = [$storeId, $orderId, $payload];
        return Response::json(['store' => $storeId, 'order' => $orderId], 202);
    }

    public function typed(int $id): array
    {
        return ['id' => $id, 'type' => get_debug_type($id)];
    }

    public function receive(): Response
    {
        return Response::text('ok');
    }
}

final class InvokableTestController
{
    public function __invoke(string $id, array $payload): array
    {
        return ['id' => $id, 'payload' => $payload];
    }
}

final class RouterDispatchTest extends TestCase
{
    protected function setUp(): void
    {
        DispatchTestController::$calls = [];
    }

    private function router(callable $define): Router
    {
        $routes = new Route();
        $define($routes);
        return new Router($routes->all());
    }

    public function test_group_prefix_type_and_middleware(): void
    {
        $routes = new Route();
        $outer = static fn (Request $r, \Closure $n) => $n($r);
        $inner = static fn (Request $r, \Closure $n) => $n($r);
        $routes->group(['prefix' => 'webhooks', 'type' => 'api', 'middleware' => [$outer], 'as' => 'wh.'], function (Route $r) use ($inner): void {
            $r->post('/uber', [DispatchTestController::class, 'receive'])->middleware($inner)->name('uber');
        });

        $route = $routes->all('POST')['wh.uber'];
        $this->assertSame('/webhooks/uber', $route['path']);
        $this->assertSame('api', $route['type']);
        $this->assertSame([$outer, $inner], $route['pipeline']);
    }

    public function test_nested_groups_accumulate_prefixes(): void
    {
        $routes = new Route();
        $routes->group(['prefix' => '/api/', 'type' => 'api'], function (Route $r): void {
            $r->group(['prefix' => 'v1', 'type' => 'raw'], function (Route $r): void {
                $r->get('/', [DispatchTestController::class, 'receive'])->name('root');
            });
            $r->get('/ping', [DispatchTestController::class, 'receive'])->name('ping');
        });

        $this->assertSame('/api/v1', $routes->all('GET')['root']['path']);
        $this->assertSame('raw', $routes->all('GET')['root']['type']);
        $this->assertSame('api', $routes->all('GET')['ping']['type']);
    }

    public function test_route_type_helpers(): void
    {
        $routes = new Route();
        $routes->post('/a', ['C', 'a'])->api()->name('a');
        $routes->post('/b', ['C', 'b'])->raw()->name('b');
        $routes->get('/c', ['C', 'c'])->name('c');

        $this->assertSame('api', $routes->all('POST')['a']['type']);
        $this->assertSame('raw', $routes->all('POST')['b']['type']);
        $this->assertSame('spa', $routes->all('GET')['c']['type']);
    }

    public function test_unknown_type_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Route())->get('/a', ['C', 'a'])->type('soap');
    }

    public function test_match_extracts_params_and_checks_every_literal_segment(): void
    {
        $router = $this->router(function (Route $r): void {
            $r->get('/stores/{store}/orders/{order}', [DispatchTestController::class, 'show'])->name('order');
        });

        $match = $router->match('GET', '/stores/s1/orders/o%2F9');
        $this->assertSame('order', $match['name']);
        $this->assertSame(['store' => 's1', 'order' => 'o/9'], $match['params']);

        // the old matcher only compared the first segment
        $this->assertNull($router->match('GET', '/stores/s1/WRONG/o9'));
        $this->assertNull($router->match('POST', '/stores/s1/orders/o9'));
    }

    public function test_head_falls_back_to_get(): void
    {
        $router = $this->router(fn (Route $r) => $r->get('/ping', ['C', 'x'])->name('ping'));
        $this->assertSame('ping', $router->match('HEAD', '/ping')['name']);
    }

    public function test_root_path_matches_route_of_that_method(): void
    {
        $router = $this->router(function (Route $r): void {
            $r->get('/', ['C', 'home'])->name('base');
            $r->post('/', ['C', 'hook'])->name('post.root');
        });

        $this->assertSame('base', $router->match('GET', '/')['name']);
        $this->assertSame('post.root', $router->match('POST', '/')['name']);
    }

    public function test_dispatch_passes_path_params_then_payload(): void
    {
        $router = $this->router(fn (Route $r) => $r->post('/stores/{store}/orders/{order}', [DispatchTestController::class, 'show'])->api()->name('o'));
        $request = Request::create('POST', '/stores/s1/orders/o9', [], ['qty' => '2']);

        $response = $router->dispatch($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(202, $response->getStatus());
        $this->assertSame([['s1', 'o9', ['qty' => 2]]], DispatchTestController::$calls);
        $this->assertSame('o', $request->route['name']);
        $this->assertSame('s1', $request->routeParam('store'));
    }

    public function test_numeric_path_param_reaches_int_parameter(): void
    {
        $router = $this->router(fn (Route $r) => $r->get('/items/{id}', [DispatchTestController::class, 'typed'])->name('i'));

        $this->assertSame(['id' => 5, 'type' => 'int'], $router->dispatch(Request::create('GET', '/items/5')));
    }

    public function test_dispatch_invokable_controller(): void
    {
        $router = $this->router(fn (Route $r) => $r->get('/things/{id}', [InvokableTestController::class])->name('t'));

        $this->assertSame(['id' => 'x', 'payload' => []], $router->dispatch(Request::create('GET', '/things/x')));
    }

    public function test_middlewares_run_in_order_and_can_short_circuit(): void
    {
        $log = [];
        $first = function (Request $r, \Closure $next) use (&$log) { $log[] = 'first'; return $next($r); };
        $block = function (Request $r, \Closure $next) use (&$log) { $log[] = 'block'; return Response::error(401); };

        $router = $this->router(fn (Route $r) => $r->post('/hook', [DispatchTestController::class, 'receive'])->api()->middleware([$first, $block])->name('h'));
        $response = $router->dispatch(Request::create('POST', '/hook'));

        $this->assertSame(['first', 'block'], $log);
        $this->assertSame(401, $response->getStatus());
    }

    public function test_unmatched_json_request_gets_404_response(): void
    {
        $router = $this->router(fn (Route $r) => $r->get('/a', ['C', 'a'])->name('a'));
        $response = $router->dispatch(Request::create('POST', '/nope', ['Accept' => 'application/json']));

        $this->assertSame(404, $response->getStatus());
        $this->assertSame(404, $response->getJson()['code']);
    }

    public function test_wrong_method_gets_405_with_allow_header(): void
    {
        $router = $this->router(fn (Route $r) => $r->get('/a', ['C', 'a'])->name('a'));
        $response = $router->dispatch(Request::create('DELETE', '/a'));

        $this->assertSame(405, $response->getStatus());
        $this->assertSame('GET', $response->getHeader('Allow'));
    }

    public function test_add_route_if_missing_does_not_override_app_route(): void
    {
        $router = $this->router(fn (Route $r) => $r->get('/health', ['App', 'mine'])->name('health'));

        $this->assertFalse($router->addRouteIfMissing('GET', 'builtin', ['path' => '/health', 'class' => 'X', 'function' => 'y']));
        $this->assertTrue($router->addRouteIfMissing('GET', 'ready', ['path' => '/ready', 'class' => 'X', 'function' => 'y']));
        $this->assertSame('ready', $router->match('GET', '/ready')['name']);
    }

    public function test_router_accepts_route_arrays_without_new_keys(): void
    {
        $router = new Router(['GET' => ['base' => ['path' => '/', 'class' => 'C', 'function' => 'f']], 'POST' => [], 'PUT' => [], 'DELETE' => []]);

        $this->assertSame('spa', $router->match('GET', '/')['type']);
    }
}
