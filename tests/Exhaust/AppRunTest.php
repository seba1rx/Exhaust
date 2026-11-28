<?php

declare(strict_types=1);

namespace tests\Exhaust;

use Exhaust\App;
use Exhaust\Exceptions\HttpException;
use Exhaust\Http\Middleware\HmacSignature;
use Exhaust\Request\Request;
use Exhaust\Response\Response;
use Exhaust\Routing\Route;
use Exhaust\Routing\Router;
use PHPUnit\Framework\TestCase;

final class WebhookTestController
{
    public function receive(string $platform, array $payload): Response
    {
        return Response::json(['platform' => $platform, 'event' => $payload['event_id'] ?? null], 202);
    }

    public function fail(): never
    {
        throw new HttpException(422, 'Bad order', details: ['field' => 'items']);
    }

    public function crash(): never
    {
        throw new \RuntimeException('db password leaked');
    }

    public function plain(): array
    {
        return ['plain' => true];
    }
}

final class AppRunTest extends TestCase
{
    private App $app;

    protected function setUp(): void
    {
        $routes = new Route();
        $routes->group(['prefix' => 'webhooks', 'type' => 'api'], function (Route $r): void {
            $r->post('/{platform}', [WebhookTestController::class, 'receive'])
                ->middleware([new HmacSignature('s3cret')])
                ->name('webhook');
            $r->post('/x/fail', [WebhookTestController::class, 'fail'])->name('fail');
            $r->post('/x/crash', [WebhookTestController::class, 'crash'])->name('crash');
        });
        $routes->get('/spa', [WebhookTestController::class, 'plain'])->name('spa');

        $this->app = App::getInstance();
        $this->app->conf = (object) ['debug' => (object) ['backend' => false], 'exception' => (object) ['show_trace' => false]];
        $this->app->router = new Router($routes->all());
    }

    private function runApp(Request $request): string
    {
        $this->app->request = $request;
        ob_start();
        $prev = ini_set('error_log', '/dev/null');
        try {
            $this->app->run();
        } finally {
            ini_set('error_log', (string) $prev);
        }
        return (string) ob_get_clean();
    }

    public function test_api_route_is_dispatched_without_x_requested_with(): void
    {
        $body = '{"event_id":"evt-1"}';
        $request = Request::create('POST', '/webhooks/uber', ['X-Signature' => hash_hmac('sha256', $body, 's3cret')], $body);

        $output = $this->runApp($request);

        $this->assertSame(['platform' => 'uber', 'event' => 'evt-1'], json_decode($output, true));
    }

    public function test_bad_signature_gives_json_401(): void
    {
        $output = $this->runApp(Request::create('POST', '/webhooks/uber', ['X-Signature' => 'nope'], '{}'));

        $this->assertSame(401, json_decode($output, true)['code']);
    }

    public function test_http_exception_in_controller_gives_json_error(): void
    {
        $request = Request::create('POST', '/webhooks/x/fail', ['X-Request-Id' => 'rid']);
        $decoded = json_decode($this->runApp($request), true);

        $this->assertSame(['error' => 'Bad order', 'code' => 422, 'request_id' => 'rid', 'field' => 'items'], $decoded);
    }

    public function test_unexpected_error_is_hidden(): void
    {
        $decoded = json_decode($this->runApp(Request::create('POST', '/webhooks/x/crash')), true);

        $this->assertSame(500, $decoded['code']);
        $this->assertStringNotContainsString('password', json_encode($decoded));
    }

    public function test_unknown_path_post_from_server_client_gets_404_not_html(): void
    {
        $decoded = json_decode($this->runApp(Request::create('POST', '/nothing-here', ['Accept' => 'application/json'])), true);

        $this->assertSame(404, $decoded['code']);
    }

    public function test_headless_mode_dispatches_spa_routes_directly(): void
    {
        $this->app->conf->headless = true;
        try {
            $output = $this->runApp(Request::create('GET', '/spa'));
        } finally {
            unset($this->app->conf->headless);
        }

        $this->assertSame(['plain' => true], json_decode($output, true));
    }
}
