<?php

declare(strict_types=1);

namespace tests\Exhaust\Health;

use Exhaust\Health\Health;
use Exhaust\Health\HealthController;
use Exhaust\Logging\Log;
use Exhaust\Request\Request;
use Exhaust\Routing\Route;
use Exhaust\Routing\Router;
use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\RecordingLogger;

final class HealthTest extends TestCase
{
    protected function setUp(): void
    {
        Health::reset();
    }

    protected function tearDown(): void
    {
        Log::configure([]);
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
        // /ready is public: an exception's text (hosts, SQL, paths) goes to the log, not to the answer
        $this->assertSame('check failed', $body['checks']['disk']['message']);
    }

    public function test_an_exception_in_a_check_is_logged_with_its_message(): void
    {
        $logger = new RecordingLogger();
        Log::extend('app', $logger);
        Health::check('db', fn () => throw new \RuntimeException('SQLSTATE[HY000] [2002] Connection refused (host db.internal)'));

        $body = (new HealthController())->ready()->getJson();

        $this->assertStringNotContainsString('db.internal', (string) json_encode($body));
        $this->assertSame('error', $logger->records[0][0]);
        $this->assertSame('Readiness check failed', $logger->records[0][1]);
        $this->assertSame('db', $logger->records[0][2]['check']);
        $this->assertStringContainsString('db.internal', $logger->records[0][2]['error']);
    }

    public function test_a_skipped_check_passes_and_says_so(): void
    {
        Health::check('db', fn () => Health::skipped('no database configured'));

        $response = (new HealthController())->ready();
        $check = $response->getJson()['checks']['db'];

        $this->assertSame(200, $response->getStatus());
        $this->assertTrue($check['ok']);
        $this->assertTrue($check['skipped']);
        $this->assertSame('no database configured', $check['message']);
    }

    public function test_the_default_database_check_is_skipped_without_eloquent(): void
    {
        if (!class_exists(\Illuminate\Database\Capsule\Manager::class)) {
            $this->markTestSkipped('illuminate/database is not installed');
        }
        // the defaults load on the next run(); Eloquent was never booted in this process
        (new \ReflectionProperty(Health::class, 'defaultsLoaded'))->setValue(null, false);

        $check = Health::run()['checks']['database'];

        $this->assertTrue($check['ok']);
        $this->assertTrue($check['skipped'] ?? false, 'database: ok without a database was misleading');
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
