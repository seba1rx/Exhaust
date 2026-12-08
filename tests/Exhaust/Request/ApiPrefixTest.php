<?php

declare(strict_types=1);

namespace tests\Exhaust\Request;

use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\Subprocess;

/** request.api_prefixes: paths that are an API whether or not a route matches */
final class ApiPrefixTest extends TestCase
{
    /**
     * Runs code in a subprocess whose app has "/api/" as API prefix and a route GET /api/me.
     *
     * @param string $code PHP code that sets $out
     * @return array<mixed>
     */
    private static function withApp(string $code): array
    {
        return Subprocess::run(<<<PHP
            function app(): Exhaust\App { return Exhaust\App::getInstance(); }
            app()->conf = json_decode(json_encode([
                'debug' => ['backend' => false],
                'exception' => ['show_trace' => false],
                'request' => ['api_prefixes' => ['/api/']],
            ]));
            \$routes = new Exhaust\Routing\Route();
            \$routes->get('/api/me', [stdClass::class, 'me'])->api()->name('me');
            app()->router = new Exhaust\Routing\Router(\$routes->all());
            \$ask = function (string \$method, string \$path, array \$headers = []): array {
                app()->request = Exhaust\Request\Request::create(\$method, \$path, \$headers);
                \$response = app()->handle();
                return [\$response->getStatus(), \$response->getJson()['code'] ?? null];
            };
            \$out = [];
            {$code}
            echo json_encode(\$out);
            PHP);
    }

    public function test_the_path_is_split_like_the_router_does(): void
    {
        $out = self::withApp(<<<'PHP'
            $make = fn (string $uri) => new Exhaust\Request\Request(['REQUEST_URI' => $uri, 'HTTP_HOST' => 'h'], '', []);
            $out['segments'] = $make('/api/v1/me/')->pathSegments();
            foreach (['//api/v1/me', '/api', '/apis/me', '/panel/api/me'] as $uri) {
                $out[$uri] = $make($uri)->isApiPath();
            }
            PHP);

        $this->assertSame(['segments' => ['api', 'v1', 'me'], '//api/v1/me' => true, '/api' => true, '/apis/me' => false, '/panel/api/me' => false], $out);
    }

    public function test_unknown_paths_and_wrong_methods_are_json_for_any_client(): void
    {
        $out = self::withApp(<<<'PHP'
            $out[] = $ask('GET', '/api/nothing');
            $out[] = $ask('GET', '/api/nothing', ['Accept' => 'text/html']);
            $out[] = $ask('GET', '/api/nothing', ['X-Requested-With' => 'fetch']);
            $out[] = $ask('POST', '/api/me', ['Accept' => 'text/html']);
            PHP);

        $this->assertSame([[404, 404], [404, 404], [404, 404], [405, 405]], $out);
    }

    public function test_a_route_without_type_under_the_prefix_reaches_its_controller(): void
    {
        $out = self::withApp(<<<'PHP'
            class Ping { public function __invoke(): array { return ['pong' => 1]; } }
            $routes = new Exhaust\Routing\Route();
            $routes->get('/api/ping', [Ping::class])->name('ping');
            app()->router = new Exhaust\Routing\Router($routes->all());
            app()->request = Exhaust\Request\Request::create('GET', '/api/ping', ['Accept' => 'text/html']);
            $response = app()->handle();
            $out = [$response->getStatus(), $response->getJson()];
            PHP);

        $this->assertSame([200, ['pong' => 1]], $out, 'no SPA shell under an API prefix: it needs a session');
    }

    public function test_a_replayed_route_under_the_prefix_stores_the_data_not_commands(): void
    {
        $out = self::withApp(<<<'PHP'
            class Emit { public function __invoke(): array { return [['log' => 'x']]; } }
            $routes = new Exhaust\Routing\Route();
            $routes->post('/api/emit', [Emit::class])->middleware('idempotent-replay:Idempotency-Key')->name('emit');
            app()->router = new Exhaust\Routing\Router($routes->all());
            app()->conf->request->csrf = false;
            Exhaust\Idempotency\Idempotency::use(new Exhaust\Idempotency\CacheIdempotencyStore(new Exhaust\Cache\ArrayCache()));
            app()->request = Exhaust\Request\Request::create('POST', '/api/emit', ['X-Requested-With' => 'fetch', 'Idempotency-Key' => 'k']);
            $response = app()->handle();
            $out = [$response->getStatus(), $response->getBody()];
            PHP);

        $this->assertSame([200, '[{"log":"x"}]'], $out);
    }

    public function test_no_session_is_used_under_the_prefix(): void
    {
        $out = self::withApp(<<<'PHP'
            foreach (['/panel', '/api/me'] as $path) {
                $out[$path] = Exhaust\App::usesSession(Exhaust\Request\Request::create('GET', $path));
            }
            PHP);

        $this->assertSame(['/panel' => true, '/api/me' => false], $out);
    }
}
