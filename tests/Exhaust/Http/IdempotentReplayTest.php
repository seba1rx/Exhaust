<?php

declare(strict_types=1);

namespace tests\Exhaust\Http;

use Exhaust\Cache\ArrayCache;
use Exhaust\Exceptions\HttpException;
use Exhaust\Http\Middleware\Idempotent;
use Exhaust\Http\Middleware\IdempotentReplay;
use Exhaust\Http\Pipeline;
use Exhaust\Idempotency\CacheIdempotencyStore;
use Exhaust\Idempotency\DatabaseIdempotencyStore;
use Exhaust\Idempotency\Idempotency;
use Exhaust\Request\Request;
use Exhaust\Response\Response;
use Exhaust\Tenancy\Tenant;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;

/** Idempotent-replay answers a retry with the response of the first attempt */
final class IdempotentReplayTest extends TestCase
{
    private CacheIdempotencyStore $store;
    private int $runs = 0;

    protected function setUp(): void
    {
        $this->store = new CacheIdempotencyStore(new ArrayCache());
        Idempotency::use($this->store);
        $this->runs = 0;
    }

    protected function tearDown(): void
    {
        Idempotency::use(null);
        Tenant::clear();
    }

    private static function request(string $body = '{"a":1}', string $path = '/emit'): Request
    {
        return Request::create('POST', $path, ['Idempotency-Key' => 'k1'], $body);
    }

    private function send(Request $request, ?\Closure $handler = null, mixed $middleware = 'idempotent-replay:Idempotency-Key'): mixed
    {
        return Pipeline::run($request, [$middleware], $handler ?? function (): Response {
            return Response::json(['folio' => ++$this->runs], 201)->header('Location', '/doc/' . $this->runs)->header('Set-Cookie', 'x=1');
        });
    }

    private function refusal(Request $request): HttpException
    {
        try {
            $this->send($request);
        } catch (HttpException $e) {
            return $e;
        }
        $this->fail('The request was not refused');
    }

    public function test_a_retry_gets_the_first_response(): void
    {
        $first = $this->send(self::request());
        $again = $this->send(self::request());

        $this->assertSame(1, $this->runs);
        $this->assertSame($first->getBody(), $again->getBody());
        $this->assertSame(201, $again->getStatus());
        $this->assertSame('/doc/1', $again->getHeader('Location'));
        $this->assertSame('true', $again->getHeader('Idempotent-Replayed'));
        $this->assertNull($first->getHeader('Idempotent-Replayed'));
        $this->assertNull($again->getHeader('Set-Cookie'));
    }

    public function test_the_same_key_with_another_body_or_path_is_refused(): void
    {
        // both paths are the same route (/orders/{id}/pay)
        $onRoute = static function (Request $r): Request {
            $r->route = ['name' => 'pay'];
            return $r;
        };
        $this->send($onRoute(self::request()), fn (): Response => Response::json([]), new IdempotentReplay('Idempotency-Key'));

        foreach ([$onRoute(self::request('{"a":2}')), $onRoute(self::request(path: '/other'))] as $request) {
            $e = $this->refusal($request);
            $this->assertSame(422, $e->getStatus());
            $this->assertSame('idempotency_key_reused', $e->getErrorCode());
        }
    }

    public function test_a_retry_while_the_first_attempt_runs_is_a_409(): void
    {
        $refused = null;
        $this->send(self::request(), function () use (&$refused): Response {
            $refused = $this->refusal(self::request());
            return Response::noContent();
        });

        $this->assertSame(409, $refused->getStatus());
        $this->assertSame('idempotency_in_progress', $refused->getErrorCode());
        $this->assertSame(0, $this->runs);
    }

    public function test_a_failed_attempt_can_be_retried(): void
    {
        try {
            $this->send(self::request(), fn () => throw new \RuntimeException('down'));
        } catch (\RuntimeException) {
        }
        $this->send(self::request(), fn (): Response => Response::json([], 503));

        $this->assertSame(201, $this->send(self::request())->getStatus());
    }

    private static function fetch(): Request
    {
        return Request::create('POST', '/emit', ['Idempotency-Key' => 'k1', 'X-Requested-With' => 'fetch'], '{}');
    }

    public function test_an_answer_that_can_not_be_built_does_not_free_the_key(): void
    {
        $handler = function (): array {
            $this->runs++;
            return ['html' => 'not a map of elements'];
        };
        foreach ([1, 2] as $attempt) {
            try {
                $this->send(self::fetch(), $handler);
            } catch (\Throwable) {
            }
        }

        $this->assertSame(1, $this->runs, 'the operation already happened');
    }

    public function test_a_headless_app_gets_its_data_as_it_returns_it(): void
    {
        $app = \Exhaust\App::getInstance();
        $conf = $app->conf ?? null;
        $app->conf = (object) ['headless' => true];
        try {
            $response = $this->send(self::fetch(), fn (): array => [['log' => 'x']]);
        } finally {
            $app->conf = $conf ?? (object) [];
        }

        $this->assertSame('[{"log":"x"}]', $response->getBody());
    }

    public function test_each_tenant_has_its_own_keys(): void
    {
        foreach (['idempotent-replay:Idempotency-Key', 'idempotent:Idempotency-Key'] as $middleware) {
            $this->runs = 0;
            Tenant::set(1);
            $this->send(self::request(), null, $middleware);
            Tenant::set(2);
            $this->send(self::request(), null, $middleware);

            $this->assertSame(2, $this->runs, $middleware);
            Idempotency::use(new CacheIdempotencyStore(new ArrayCache()));
        }
    }

    public function test_a_resolver_key_does_not_compare_bodies(): void
    {
        $middleware = new IdempotentReplay(fn (Request $r): string => 'event-7');
        $this->send(self::request('{"sent_at":1}'), null, $middleware);

        $this->assertSame(201, $this->send(self::request('{"sent_at":2}'), null, $middleware)->getStatus());
        $this->assertSame(1, $this->runs);
    }

    public function test_the_database_store_keeps_responses_also_on_an_old_table(): void
    {
        $host = getenv('EXHAUST_TEST_DB_HOST');
        if ($host === false || $host === '') {
            $this->markTestSkipped('Set EXHAUST_TEST_DB_HOST (and friends) to run the database driver tests');
        }
        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'mysql',
            'host' => $host,
            'port' => getenv('EXHAUST_TEST_DB_PORT') ?: '3306',
            'database' => getenv('EXHAUST_TEST_DB_DATABASE') ?: 'exhaust_test',
            'username' => getenv('EXHAUST_TEST_DB_USERNAME') ?: 'root',
            'password' => getenv('EXHAUST_TEST_DB_PASSWORD') ?: '',
            'charset' => 'utf8mb4',
            'prefix' => 'exh_' . bin2hex(random_bytes(3)) . '_',
        ]);
        $schema = $capsule->getConnection()->getSchemaBuilder();
        // the table as 1.4 created it
        $schema->create('idempotency_keys', function ($t): void {
            $t->string('key', 191)->primary();
            $t->unsignedInteger('created_at');
            $t->unsignedInteger('expires_at')->index();
        });
        DatabaseIdempotencyStore::createTable($schema);
        Idempotency::use(new DatabaseIdempotencyStore($capsule->getConnection()));

        $handler = fn (): Response => new Response("\x00\xff binary" . ++$this->runs, 200, ['Content-Type' => 'application/pdf']);
        $first = $this->send(self::request(), $handler);
        $again = $this->send(self::request(), $handler);

        $this->assertSame($first->getBody(), $again->getBody());
        $this->assertSame('application/pdf', $again->getHeader('Content-Type'));
        $this->assertSame(1, $this->runs);
        $schema->dropIfExists('idempotency_keys');
    }

    public function test_a_long_key_fits_the_table(): void
    {
        $this->assertLessThanOrEqual(191, strlen(Idempotency::scope(self::request(), str_repeat('k', 500))));
        $this->assertNotSame(Idempotency::scope(self::request(), str_repeat('k', 500)), Idempotency::scope(self::request(), str_repeat('k', 501)));
    }
}
