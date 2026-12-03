<?php

declare(strict_types=1);

namespace tests\Exhaust;

use Exhaust\App;
use Exhaust\Contracts\ReleasableSessionBlueprint;
use Exhaust\Contracts\TemplateBlueprint;
use Exhaust\Exceptions\HttpException;
use Exhaust\Http\Middleware\HmacSignature;
use Exhaust\Request\Request;
use Exhaust\Response\Response;
use Exhaust\Routing\Route;
use Exhaust\Logging\Log;
use Exhaust\Routing\Router;
use Exhaust\Support\Paths;
use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\RecordingLogger;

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

    public function spaFail(): never
    {
        throw new HttpException(422, 'Check the form');
    }

    public function ping(): string
    {
        return 'pong';
    }

    public function nothing(): array
    {
        return [];
    }

    public function latin1(): array
    {
        return ['html' => ['main' => "caf\xe9"]];
    }

    public function latin1Error(): never
    {
        throw new HttpException(409, "Ya existe el caf\xe9");
    }

    public function commands(): array
    {
        AppRunTest::$sessionReleasedInController = App::getInstance()->sessionManager?->isReleased();
        $_SESSION['touched'] = true;
        return ['html' => ['main' => '<p>ok</p>']];
    }
}

final class FakeSession implements ReleasableSessionBlueprint
{
    public bool $released = false;
    public bool $modified = false;

    public function release(): void
    {
        $this->released = true;
    }

    public function reopen(): void
    {
        $this->released = false;
    }

    public function write(callable $callback): mixed
    {
        return $callback();
    }

    public function isReleased(): bool
    {
        return $this->released;
    }

    public function modifiedWhileReleased(): bool
    {
        return $this->released && $this->modified;
    }
}

final class FakeTemplate implements TemplateBlueprint
{
    public function render(string $name, array $context = []): string
    {
        return '<p>rendered ' . basename($name) . '</p>';
    }

    public function escapeContent(bool $flag)
    {
        return null;
    }

    public function addGlobal(string $name, mixed $value)
    {
        return null;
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
        $routes->post('/spa/fail', [WebhookTestController::class, 'spaFail'])->name('spa.fail');
        $routes->get('/ping', [WebhookTestController::class, 'ping'])->api()->name('ping');
        $routes->get('/screen', [WebhookTestController::class, 'commands'])->name('screen');
        $routes->get('/screen/nothing', [WebhookTestController::class, 'nothing'])->name('screen.nothing');
        $routes->get('/screen/latin1', [WebhookTestController::class, 'latin1'])->name('screen.latin1');
        $routes->post('/screen/latin1', [WebhookTestController::class, 'latin1Error'])->name('screen.latin1.error');
        $routes->get('/screen/ro', [WebhookTestController::class, 'commands'])->readOnlySession()->name('screen.ro');
        $routes->group(['session' => 'readonly'], function (Route $r): void {
            $r->get('/screen/rw', [WebhookTestController::class, 'commands'])->readOnlySession(false)->name('screen.rw');
        });

        $this->app = App::getInstance();
        $this->app->conf = (object) ['debug' => (object) ['backend' => false], 'exception' => (object) ['show_trace' => false]];
        $this->app->router = new Router($routes->all());
        $this->app->sessionManager = null;
        $this->app->templateExhaust = null;
        self::$sessionReleasedInController = null;
    }

    protected function tearDown(): void
    {
        $this->app->sessionManager = null;
        $this->app->templateExhaust = null;
        unset($_SESSION['touched']);
        Paths::setBase(null);
        Log::configure([]);
    }

    /** Whether the session was released when the controller ran (null: no session manager) */
    public static ?bool $sessionReleasedInController = null;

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

    // --- status codes (1.2) ---

    private function handle(Request $request): Response
    {
        $this->app->request = $request;
        return $this->app->handle();
    }

    public function test_ignored_path_answers_404(): void
    {
        $request = Request::create('GET', '/assets/app.js');
        $request->shouldBeIgnored = true;

        $this->assertSame(404, $this->handle($request)->getStatus());
    }

    public function test_remote_address_not_allowed_answers_403_and_logs_the_address(): void
    {
        $logger = new RecordingLogger();
        Log::extend('app', $logger);
        $this->app->conf->access = (object) ['validate_remote_request_address' => true, 'allowed_remote_request_addresses' => ['10.0.0.1']];
        $response = $this->handle(Request::create('GET', '/ping', ['X-Request-Id' => 'rid'], '', ['REMOTE_ADDR' => '9.9.9.9']));

        $this->assertSame(403, $response->getStatus());
        $this->assertSame(['error' => 'Forbidden', 'code' => 403, 'request_id' => 'rid'], $response->getJson());
        $this->assertSame(['warning', 'Remote address not allowed', ['ip' => '9.9.9.9', 'request_id' => 'rid']], $logger->records[0]);

        $this->app->conf->debug->backend = true;
        $debug = $this->handle(Request::create('GET', '/ping', [], '', ['REMOTE_ADDR' => '9.9.9.9']));
        $this->assertSame('9.9.9.9', $debug->getJson()['remote_address']);
    }

    public function test_http_exception_on_spa_route_from_fetch_answers_status_and_commands(): void
    {
        $response = $this->handle(Request::create('POST', '/spa/fail', ['X-Requested-With' => 'fetch']));
        $body = $response->getJson();

        $this->assertSame(422, $response->getStatus());
        $this->assertSame(['text' => '422 Check the form'], $body['log']['error']);
        $this->assertSame('Check the form', $body['dialog']['error']['text']);
    }

    public function test_error_on_navigation_renders_500_curtain(): void
    {
        $root = sys_get_temp_dir() . '/exhaust-apprun-' . bin2hex(random_bytes(4));
        mkdir($root . '/resources/html_curtains', 0775, true);
        file_put_contents($root . '/resources/html_curtains/500.html', 'curtain <?= $status ?>');
        Paths::setBase($root);
        $this->app->conf->template_engine = (object) ['default' => (object) ['main' => 'main.twig']];

        try {
            $this->expectErrorLog();
            $response = $this->handle(Request::create('GET', '/spa', ['Accept' => 'text/html']));
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }

        $this->assertSame(500, $response->getStatus());
        $this->assertSame('curtain 500', $response->getBody());
    }

    public function test_head_request_gets_no_body(): void
    {
        $this->assertSame('pong', $this->runApp(Request::create('GET', '/ping')));
        $this->assertSame('', $this->runApp(Request::create('HEAD', '/ping')));
    }

    public function test_status_set_earlier_does_not_leak(): void
    {
        http_response_code(418);
        $this->runApp(Request::create('GET', '/ping'));

        $this->assertSame(200, http_response_code());
    }

    public function test_navigation_renders_main_template_as_html(): void
    {
        $this->app->templateExhaust = new FakeTemplate();
        $this->app->conf->template_engine = (object) ['default' => (object) ['main' => 'main.twig'], 'configuration' => (object) ['shouldMinifyOutput' => false]];

        $response = $this->handle(Request::create('GET', '/unknown/deep/link', ['Accept' => 'text/html']));

        $this->assertSame(200, $response->getStatus());
        $this->assertSame('<p>rendered main.twig</p>', $response->getBody());
        $this->assertSame('text/html; charset=UTF-8', $response->getHeader('Content-Type'));
    }

    public function test_maintenance_answers_503_with_retry_after_in_json_and_commands(): void
    {
        $this->app->request = Request::create('GET', '/x', ['Accept' => 'application/json']);
        $json = $this->app->maintenanceResponse(120);
        $this->assertSame([503, '120', 'Under maintenance'], [$json->getStatus(), $json->getHeader('Retry-After'), $json->getJson()['error']]);

        $this->app->conf->maintenance = (object) ['retry_after' => 30];
        $this->app->request = Request::create('GET', '/x', ['X-Requested-With' => 'fetch']);
        $commands = $this->app->constructionResponse();
        $this->assertSame([503, '30'], [$commands->getStatus(), $commands->getHeader('Retry-After')]);
        $this->assertSame('Under construction', $commands->getJson()['dialog']['error']['text']);
    }

    public function test_maintenance_runs_the_php_curtain_for_browsers_without_the_template_engine(): void
    {
        $root = sys_get_temp_dir() . '/exhaust-unavailable-' . bin2hex(random_bytes(4));
        mkdir($root . '/resources/html_curtains', 0775, true);
        file_put_contents($root . '/resources/html_curtains/maintainance.html', 'maintenance <?= $status ?> <?= $retryAfter ?> <?= $message ?>');
        file_put_contents($root . '/resources/html_curtains/construction.html', 'construction <?= $status ?>');
        Paths::setBase($root);
        // the template engine never sees the curtain: Twig refused its absolute path (500)
        $this->app->templateExhaust = null;
        $this->app->request = Request::create('GET', '/x', ['Accept' => 'text/html']);

        try {
            $response = $this->app->maintenanceResponse(60);
            $this->assertSame([503, '60', 'maintenance 503 60 Under maintenance'], [$response->getStatus(), $response->getHeader('Retry-After'), $response->getBody()]);
            $this->assertSame('text/html; charset=utf-8', $response->getHeader('Content-Type'));

            ob_start();
            $this->app->enConstruccion();
            $this->assertSame('construction 503', ob_get_clean());
            $this->assertSame(503, http_response_code());
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function test_maintenance_without_a_curtain_answers_a_minimal_page(): void
    {
        $root = sys_get_temp_dir() . '/exhaust-unavailable-' . bin2hex(random_bytes(4));
        mkdir($root, 0775, true);
        Paths::setBase($root);
        $this->app->templateExhaust = null;
        $this->app->request = Request::create('GET', '/x', ['Accept' => 'text/html']);

        try {
            $response = $this->app->maintenanceResponse();
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }

        $this->assertSame([503, '<h1>503 Service Unavailable</h1>'], [$response->getStatus(), $response->getBody()]);
    }

    public function test_empty_commands_are_an_empty_object_like_1_1(): void
    {
        $response = $this->handle(Request::create('GET', '/screen/nothing', ['X-Requested-With' => 'fetch']));

        $this->assertSame([200, '{}'], [$response->getStatus(), $response->getBody()]);
    }

    public function test_invalid_utf8_in_commands_and_errors_is_replaced_not_a_500(): void
    {
        $commands = $this->handle(Request::create('GET', '/screen/latin1', ['X-Requested-With' => 'fetch']));
        $this->assertSame(200, $commands->getStatus());
        $this->assertSame("caf\u{FFFD}", $commands->getJson()['html']['main']);

        $error = $this->handle(Request::create('POST', '/screen/latin1', ['X-Requested-With' => 'fetch']));
        $this->assertSame(409, $error->getStatus());
        $this->assertSame("Ya existe el caf\u{FFFD}", $error->getJson()['dialog']['error']['text']);
    }

    // --- session modes (1.2) ---

    public function test_readonly_route_releases_session_before_controller(): void
    {
        $this->app->sessionManager = new FakeSession();
        $this->handle(Request::create('GET', '/screen/ro', ['X-Requested-With' => 'fetch']));

        $this->assertTrue(self::$sessionReleasedInController);
    }

    public function test_write_route_keeps_session_open(): void
    {
        $this->app->sessionManager = new FakeSession();
        $this->handle(Request::create('GET', '/screen', ['X-Requested-With' => 'fetch']));

        $this->assertFalse(self::$sessionReleasedInController);
    }

    public function test_default_mode_readonly_and_route_override(): void
    {
        $this->app->conf->session = (object) ['default_mode' => 'readonly'];
        $this->app->sessionManager = new FakeSession();
        $this->handle(Request::create('GET', '/screen', ['X-Requested-With' => 'fetch']));
        $this->assertTrue(self::$sessionReleasedInController);

        $this->app->sessionManager = new FakeSession();
        $this->handle(Request::create('GET', '/screen/rw', ['X-Requested-With' => 'fetch']));
        $this->assertFalse(self::$sessionReleasedInController, 'readOnlySession(false) wins over the readonly group');
    }

    public function test_without_session_manager_nothing_happens(): void
    {
        $response = $this->handle(Request::create('GET', '/screen/ro', ['X-Requested-With' => 'fetch']));

        $this->assertSame(200, $response->getStatus());
        $this->assertNull(self::$sessionReleasedInController);
    }

    public function test_debug_warns_when_a_readonly_route_writes_the_session(): void
    {
        $logger = new RecordingLogger();
        Log::extend('app', $logger);
        $this->app->conf->debug->backend = true;
        $session = new FakeSession();
        $session->modified = true;
        $this->app->sessionManager = $session;

        $this->runApp(Request::create('GET', '/screen/ro', ['X-Requested-With' => 'fetch']));

        $this->assertSame('warning', $logger->records[0][0]);
        $this->assertStringContainsString('Session written after release', $logger->records[0][1]);
        $this->assertSame('/screen/ro', $logger->records[0][2]['route']);
    }
}
