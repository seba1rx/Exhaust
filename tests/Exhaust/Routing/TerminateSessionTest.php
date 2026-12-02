<?php

declare(strict_types=1);

namespace tests\Exhaust\Routing;

use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\Subprocess;

/**
 * A legacy middleware that sets terminate_session must not lose the commands it queued.
 */
final class TerminateSessionTest extends TestCase
{
    public function test_commands_queued_before_terminate_session_are_returned(): void
    {
        $result = Subprocess::run(<<<'PHP'
            function app(): Exhaust\App { return Exhaust\App::getInstance(); }
            final class GateController
            {
                public function __construct(array $middlewares)
                {
                    Exhaust\Response\Commands::script("location.href = '/login'");
                    app()->terminate_session = true;
                }
                public function show(): array
                {
                    Exhaust\Response\Commands::html('secret', 'must not run');
                    return Exhaust\Response\Commands::all();
                }
            }
            $routes = (new Exhaust\Routing\Route())->get('/x', [GateController::class, 'show'])->name('x');
            $router = new Exhaust\Routing\Router($routes->all());
            echo json_encode($router->dispatch(Exhaust\Request\Request::create('GET', '/x', ['X-Requested-With' => 'fetch'])));
            PHP);

        $this->assertSame(['script' => "location.href = '/login'"], $result);
    }
}
