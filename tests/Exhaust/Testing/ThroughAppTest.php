<?php

declare(strict_types=1);

namespace tests\Exhaust\Testing;

use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\Subprocess;

/**
 * http() dispatches straight to the router: request.csrf, noStore(), Commands::header() and the
 * onResponse() hooks live in App and never ran, so a test could pass while production answered
 * something else. throughApp() sends the request through App::handle().
 *
 * Runs in a subprocess: App is a singleton and the csrf check needs the global app() helper.
 */
final class ThroughAppTest extends TestCase
{
    public function test_through_app_applies_what_app_handle_adds(): void
    {
        $out = Subprocess::run(<<<'PHP'
            function app(): Exhaust\App { return Exhaust\App::getInstance(); }
            ini_set('error_log', '/dev/null');
            final class SaveController
            {
                public function save(): array
                {
                    Exhaust\Response\Commands::header('X-From-Controller', 'yes');
                    Exhaust\Response\Commands::html('a', 'saved');
                    return Exhaust\Response\Commands::all();
                }
            }
            $app = app();
            $app->conf = (object) ['request' => (object) ['csrf' => true], 'debug' => (object) ['backend' => false], 'exception' => (object) ['show_trace' => false]];
            $app->sessionManager = null;
            $app->onResponse(fn (Exhaust\Response\Response $r) => $r->header('X-Hook', 'ran'));
            $_SESSION[Exhaust\Security\Csrf::SESSION_KEY] = str_repeat('b', 64);

            $case = new class ('through-app') extends PHPUnit\Framework\TestCase {
                use Exhaust\Testing\InteractsWithHttp;
                protected function router(): Exhaust\Routing\Router
                {
                    $routes = new Exhaust\Routing\Route();
                    $routes->post('/save', [SaveController::class, 'save'])->noStore()->name('save');
                    return new Exhaust\Routing\Router($routes->all());
                }
                public function call(string $how, array $headers): Exhaust\Testing\TestResponse
                {
                    return $this->{$how}('POST', '/save', ['X-Requested-With' => 'fetch'] + $headers);
                }
            };

            $original = new Exhaust\Routing\Router([]);
            $app->router = $original;
            $token = ['X-CSRF-Token' => str_repeat('b', 64)];
            $out = [];
            foreach (['http', 'throughApp'] as $how) {
                $without = $case->call($how, []);
                $with = $case->call($how, $token);
                $out[$how] = [
                    'without_token' => $without->response->getStatus(),
                    'with_token' => $with->response->getStatus(),
                    'cache' => $with->header('Cache-Control'),
                    'hook' => $with->header('X-Hook'),
                    'controller_header' => $with->header('X-From-Controller'),
                    'commands_left' => count(Exhaust\Response\Commands::all()),
                    'router_restored' => $app->router === $original,
                ];
                Exhaust\Response\Commands::reset();
            }
            echo "\n" . json_encode($out);
            PHP);

        $this->assertSame(200, $out['http']['without_token'], 'http() skips request.csrf');
        $this->assertNull($out['http']['cache'], 'http() skips noStore()');
        $this->assertNull($out['http']['hook'], 'http() skips onResponse()');
        $this->assertTrue($out['http']['router_restored'], 'http() never set it');

        $this->assertSame([
            'without_token' => 419,
            'with_token' => 200,
            'cache' => 'no-store, private',
            'hook' => 'ran',
            'controller_header' => 'yes',
            'commands_left' => 0,
            'router_restored' => true,
        ], $out['throughApp']);
    }

    public function test_through_app_needs_a_booted_app(): void
    {
        $out = Subprocess::run(<<<'PHP'
            $case = new class ('through-app') extends PHPUnit\Framework\TestCase {
                use Exhaust\Testing\InteractsWithHttp;
                protected function router(): Exhaust\Routing\Router { return new Exhaust\Routing\Router([]); }
                public function call(): void { $this->throughApp('GET', '/'); }
            };
            try {
                $case->call();
                $out = ['thrown' => null];
            } catch (Throwable $e) {
                $out = ['thrown' => $e::class, 'message' => $e->getMessage()];
            }
            echo "\n" . json_encode($out);
            PHP);

        $this->assertSame(\LogicException::class, $out['thrown']);
        $this->assertStringContainsString('bootstrap', $out['message']);
    }
}
