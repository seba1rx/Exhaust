<?php

declare(strict_types=1);

namespace tests\Exhaust\Routing;

use Exhaust\Cache\ArrayCache;
use Exhaust\Cache\Cache;
use Exhaust\Exceptions\HttpException;
use Exhaust\Http\Middleware\RateLimit;
use Exhaust\Idempotency\CacheIdempotencyStore;
use Exhaust\Idempotency\Idempotency;
use Exhaust\Request\Request;
use Exhaust\Routing\Route;
use PHPUnit\Framework\TestCase;

/**
 * routes.php runs on every request: a route without ->name() must get the same name each time,
 * because idempotency keys and rate limit budgets are scoped by it
 */
final class DefaultRouteNameTest extends TestCase
{
    protected function tearDown(): void
    {
        Cache::use(null);
        Idempotency::use(null);
    }

    /** what a new request sees: the routes built again */
    private static function declared(): array
    {
        $routes = new Route();
        $routes->post('/emit', ['App\\Emit', 'send']);
        $routes->get('/emit', ['App\\Emit', 'form']);
        $routes->group(['prefix' => 'api'], function (Route $r): void {
            $r->post('/emit', ['App\\Emit', 'send']);
        });
        return $routes->all();
    }

    public function test_the_names_are_the_same_on_every_request_and_differ_between_routes(): void
    {
        $first = self::declared();

        $this->assertSame($first, self::declared());
        $names = [...array_keys($first['POST']), ...array_keys($first['GET'])];
        $this->assertSame($names, array_unique($names));
    }

    public function test_the_same_path_declared_twice_keeps_both_routes(): void
    {
        $routes = new Route();
        $routes->get('/a', ['App\\A', 'one']);
        $routes->get('/a', ['App\\A', 'two']);

        $this->assertCount(2, $routes->all()['GET']);
    }

    private static function request(): Request
    {
        $request = Request::create('POST', '/emit', ['Idempotency-Key' => 'k']);
        $name = array_key_first(self::declared()['POST']);
        $request->route = ['name' => $name] + self::declared()['POST'][array_key_first(self::declared()['POST'])];
        return $request;
    }

    public function test_an_unnamed_route_is_throttled_across_requests(): void
    {
        Cache::use(new ArrayCache());
        $ok = static fn (): string => 'ok';
        (new RateLimit(1, 60))->handle(self::request(), $ok);

        $this->expectException(HttpException::class);
        (new RateLimit(1, 60))->handle(self::request(), $ok);
    }

    public function test_an_unnamed_route_recognises_a_repeated_idempotency_key(): void
    {
        Idempotency::use(new CacheIdempotencyStore(new ArrayCache()));

        $this->assertSame(Idempotency::scope(self::request(), 'k'), Idempotency::scope(self::request(), 'k'));
    }
}
