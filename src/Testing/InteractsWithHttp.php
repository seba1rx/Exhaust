<?php

declare(strict_types=1);

namespace Exhaust\Testing;

use Exhaust\App;
use Exhaust\Exceptions\ErrorOptions;
use Exhaust\Exceptions\ErrorResponder;
use Exhaust\Health\Health;
use Exhaust\Http\ResponseFormat;
use Exhaust\Request\Request;
use Exhaust\Response\Response;
use Exhaust\Routing\Router;
use Exhaust\Support\Paths;
use Exhaust\Tenancy\Tenant;
use Exhaust\Tenancy\TenantScope;
use PHPUnit\Framework\Assert;

/**
 * PHPUnit helpers to call the app's routes without a web server.
 *
 *   final class UberWebhookTest extends TestCase
 *   {
 *       use InteractsWithHttp;
 *
 *       public function test_signed_webhook_is_queued(): void
 *       {
 *           Queue::fake();
 *           [$headers, $body] = $this->signed('secret', ['event_id' => 'e1'], 'X-Uber-Signature');
 *
 *           $this->http('POST', '/webhooks/uber', $headers, $body)->assertStatus(200);
 *           $this->assertCount(1, Queue::pushed(ProcessUberOrder::class));
 *       }
 *   }
 *
 * Requests need no X-Requested-With. The routes come from config/routes.php
 * unless the test overrides router().
 */
trait InteractsWithHttp
{
    /**
     * false (default): errors are JSON (text for raw routes), as in 1.1, whatever
     * the headers. true: the format is negotiated like in production (commands
     * for X-Requested-With, HTML curtain for Accept: text/html, ...).
     * @var bool
     */
    protected bool $negotiateErrorFormat = false;

    /**
     * Builds the router used by http(); override to use custom routes.
     *
     * @return Router
     */
    protected function router(): Router
    {
        $router = new Router(require Paths::config('routes.php'));
        Health::registerRoutes($router);
        return $router;
    }

    /**
     * Sends a request through the route middlewares and controller.
     *
     * Exceptions become the error response (with debug on), so tests can
     * assert on 401/422/500 statuses: JSON (text on raw routes) unless
     * $negotiateErrorFormat is true.
     *
     * @param string $method
     * @param string $uri path with optional query string
     * @param array<string, string> $headers
     * @param string|array<mixed> $body raw body, or an array sent as JSON
     * @param array<string, mixed> $server extra server params (e.g. REMOTE_ADDR)
     * @return TestResponse
     */
    protected function http(string $method, string $uri, array $headers = [], string|array $body = '', array $server = []): TestResponse
    {
        $request = Request::create($method, $uri, $headers, $body, $server);
        App::getInstance()->request = $request;

        try {
            $response = App::toResponse($this->router()->dispatch($request));
        } catch (\Throwable $e) {
            $response = $this->exhaustErrorResponse($e, $request);
        }
        return new TestResponse($response);
    }

    /**
     * Builds the error answer of an exception, with debug on.
     *
     * @param \Throwable $e
     * @param Request $request
     * @return Response
     */
    private function exhaustErrorResponse(\Throwable $e, Request $request): Response
    {
        $options = new ErrorOptions(debug: true);
        if ($this->negotiateErrorFormat) {
            return ErrorResponder::respond($e, $request, $options);
        }
        $format = $request->routeType() === 'raw' && !$request->wantsJson() ? ResponseFormat::Text : ResponseFormat::Json;
        return ErrorResponder::respondAs($e, $request, $format, $options);
    }

    /**
     * Shortcut for a JSON request.
     *
     * @param string $method
     * @param string $uri
     * @param array<mixed> $data
     * @param array<string, string> $headers
     * @return TestResponse
     */
    protected function json(string $method, string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->http($method, $uri, $headers + ['Accept' => 'application/json'], $data);
    }

    /**
     * Builds a body and the HMAC signature header a webhook sender would send.
     *
     * @param string $secret shared secret
     * @param string|array<mixed> $body raw body or data to JSON-encode
     * @param string $header signature header name
     * @param string $algorithm hash_hmac algorithm
     * @param string $encoding 'hex' or 'base64'
     * @param string $prefix prefix of the header value (e.g. 'sha256=')
     * @return array{0: array<string, string>, 1: string} [headers, raw body]
     */
    protected function signed(string $secret, string|array $body, string $header = 'X-Signature', string $algorithm = 'sha256', string $encoding = 'hex', string $prefix = ''): array
    {
        $raw = is_array($body) ? (string) json_encode($body) : $body;
        $mac = hash_hmac($algorithm, $raw, $secret, true);
        $signature = $prefix . ($encoding === 'base64' ? base64_encode($mac) : bin2hex($mac));
        return [[$header => $signature, 'Content-Type' => 'application/json'], $raw];
    }

    /**
     * Asserts a model's queries are filtered by the tenant column.
     *
     * @param class-string<\Illuminate\Database\Eloquent\Model> $modelClass
     * @param int|string $tenant tenant id used for the check
     * @return void fails the test when the query is not scoped
     */
    protected function assertTenantScoped(string $modelClass, int|string $tenant = 1): void
    {
        Tenant::run($tenant, function () use ($modelClass, $tenant): void {
            $model = new $modelClass();
            $query = $modelClass::query();
            $column = $model->qualifyColumn(TenantScope::columnFor($model));
            $sql = str_replace(['`', '"'], '', $query->toSql());

            Assert::assertStringContainsString($column . ' = ?', $sql, "{$modelClass} queries are not filtered by {$column}");
            Assert::assertContains($tenant, $query->getBindings(), "{$modelClass} queries do not bind the tenant id");
        });
    }
}
