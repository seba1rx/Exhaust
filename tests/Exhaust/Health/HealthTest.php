<?php

declare(strict_types=1);

namespace tests\Exhaust\Health;

use Exhaust\Health\Health;
use Exhaust\Health\HealthController;
use Exhaust\Request\Request;
use Exhaust\Routing\Route;
use Exhaust\Routing\Router;
use PHPUnit\Framework\TestCase;

final class HealthTest extends TestCase
{
    protected function setUp(): void
    {
        Health::reset();
    }

    public function test_live_is_ok(): void
    {
        $response = (new HealthController())->live();
        $this->assertSame(200, $response->getStatus());
        $this->assertSame('ok', $response->getJson()['status']);
    }

    public function test_ready_reports_each_check(): void
    {
        Health::check('db', fn () => true);
        Health::check('queue', fn () => 'backlog too large');
        Health::check('disk', fn () => throw new \RuntimeException('disk full'));

        $response = (new HealthController())->ready();
        $body = $response->getJson();

        $this->assertSame(503, $response->getStatus());
        $this->assertSame('fail', $body['status']);
        $this->assertTrue($body['checks']['db']['ok']);
        $this->assertSame('backlog too large', $body['checks']['queue']['message']);
        $this->assertSame('disk full', $body['checks']['disk']['message']);
    }

    public function test_ready_ok_when_all_pass(): void
    {
        Health::check('db', fn () => null);
        $this->assertSame(200, (new HealthController())->ready()->getStatus());
    }

    public function test_routes_are_added_as_api_routes_and_dispatchable(): void
    {
        $router = new Router((new Route())->all());
        Health::registerRoutes($router);

        $response = $router->dispatch(Request::create('GET', '/health'));
        $this->assertSame(200, $response->getStatus());
        $this->assertSame('api', $router->match('GET', '/ready')['type']);
    }

    public function test_routes_can_be_disabled_or_moved(): void
    {
        $router = new Router((new Route())->all());
        Health::registerRoutes($router, (object) ['enabled' => false]);
        $this->assertNull($router->match('GET', '/health'));

        Health::registerRoutes($router, (object) ['live_path' => '/_live', 'ready_path' => '/_ready']);
        $this->assertNotNull($router->match('GET', '/_live'));
    }
}
