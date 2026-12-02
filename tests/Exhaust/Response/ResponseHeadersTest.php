<?php

declare(strict_types=1);

namespace tests\Exhaust\Response;

use Exhaust\App;
use Exhaust\Request\Request;
use Exhaust\Response\Commands;
use Exhaust\Routing\Route;
use Exhaust\Routing\Router;
use PHPUnit\Framework\TestCase;

final class HeadersTestController
{
    public function secret(): array
    {
        Commands::header('X-Screen', 'secret');
        Commands::html('code', 'abc123');
        return Commands::all();
    }

    public function fail(): never
    {
        throw new \RuntimeException('x');
    }
}

final class ResponseHeadersTest extends TestCase
{
    protected function setUp(): void
    {
        Commands::reset();
        $routes = new Route();
        $routes->get('/secret', [HeadersTestController::class, 'secret'])->noStore()->name('secret');
        $routes->get('/plain', [HeadersTestController::class, 'secret'])->name('plain');
        $routes->group(['no_store' => true], function (Route $r): void {
            $r->get('/group/fail', [HeadersTestController::class, 'fail'])->name('group.fail');
            $r->get('/group/cacheable', [HeadersTestController::class, 'secret'])->noStore(false)->name('group.cacheable');
        });

        $app = App::getInstance();
        $app->conf = (object) ['debug' => (object) ['backend' => false], 'exception' => (object) ['show_trace' => false]];
        $app->router = new Router($routes->all());
        $app->sessionManager = null;
    }

    protected function tearDown(): void
    {
        Commands::reset();
    }

    private function handle(string $path): \Exhaust\Response\Response
    {
        $app = App::getInstance();
        $app->request = Request::create('GET', $path, ['X-Requested-With' => 'fetch']);
        $previous = ini_set('error_log', '/dev/null');
        try {
            return $app->handle();
        } finally {
            ini_set('error_log', (string) $previous);
        }
    }

    public function test_no_store_route_and_commands_header(): void
    {
        $response = $this->handle('/secret');

        $this->assertSame('no-store, private', $response->getHeader('Cache-Control'));
        $this->assertSame('no-cache', $response->getHeader('Pragma'));
        $this->assertSame('secret', $response->getHeader('X-Screen'));
        $this->assertSame(['html' => ['code' => 'abc123']], $response->getJson());
    }

    public function test_routes_without_no_store_keep_their_headers(): void
    {
        $response = $this->handle('/plain');

        $this->assertNull($response->getHeader('Cache-Control'));
        $this->assertSame('secret', $response->getHeader('X-Screen'));
    }

    public function test_group_no_store_covers_error_answers_and_can_be_undone(): void
    {
        $error = $this->handle('/group/fail');
        $this->assertSame(500, $error->getStatus());
        $this->assertSame('no-store, private', $error->getHeader('Cache-Control'));

        Commands::reset();
        $this->assertNull($this->handle('/group/cacheable')->getHeader('Cache-Control'));
    }

    public function test_to_response_carries_the_headers(): void
    {
        Commands::header('Cache-Control', 'no-store');
        Commands::html('a', 'b');

        $this->assertSame('no-store', Commands::toResponse(422)->getHeader('cache-control'));
    }

    public function test_header_injection_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Commands::header('X-A', "ok\r\nSet-Cookie: evil=1");
    }

    public function test_route_keys(): void
    {
        $routes = new Route();
        $routes->get('/a', ['C', 'a'])->noStore()->name('a');
        $routes->get('/b', ['C', 'b'])->name('b');

        $this->assertTrue($routes->all('GET')['a']['no_store']);
        $this->assertArrayNotHasKey('no_store', $routes->all('GET')['b'], 'routes keep the 1.2 shape');
    }
}
