<?php

declare(strict_types=1);

namespace tests\Exhaust\Http;

use Exhaust\Cache\ArrayCache;
use Exhaust\Http\Client\ConnectionException;
use Exhaust\Http\Client\Http;
use Exhaust\Http\Client\HttpClient;
use Exhaust\Http\Client\HttpResponse;
use Exhaust\Http\Client\OAuth\ClientCredentials;
use Exhaust\Http\Client\OAuth\OAuthException;
use Exhaust\Http\Client\RequestException;
use Exhaust\Support\DriverManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class MemoryLogger extends AbstractLogger
{
    /** @var array<int, array{0: mixed, 1: string, 2: array}> */
    public array $records = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = [$level, (string) $message, $context];
    }
}

final class HttpClientTest extends TestCase
{
    /** @var array<int, int> */
    private array $sleeps = [];

    protected function tearDown(): void
    {
        Http::useTransport(null);
    }

    private function client(): HttpClient
    {
        return Http::client()->withSleeper(function (int $ms): void { $this->sleeps[] = $ms; });
    }

    public function test_json_get_with_base_url_and_query(): void
    {
        $fake = Http::fake(['https://api.test/v1/orders*' => new HttpResponse(200, ['Content-Type' => 'application/json'], '{"orders":[{"id":"A"}]}')]);

        $response = $this->client()->baseUrl('https://api.test/v1/')->get('/orders', ['limit' => 5]);

        $this->assertSame('A', $response->json('orders.0.id'));
        $this->assertSame('fallback', $response->json('orders.9.id', 'fallback'));
        $this->assertSame('application/json', $response->header('content-type'));
        $this->assertSame('https://api.test/v1/orders?limit=5', $fake->recorded()[0]['url']);
    }

    public function test_post_bodies(): void
    {
        $fake = Http::fake();
        $this->client()->post('https://x.test/a', ['n' => 'Ñ']);
        $this->client()->asForm()->post('https://x.test/b', ['a' => 1, 'b' => 'c d']);
        $this->client()->post('https://x.test/c', 'raw');

        [$json, $form, $raw] = $fake->recorded();
        $this->assertSame('{"n":"Ñ"}', $json['body']);
        $this->assertSame('application/json', $json['headers']['Content-Type']);
        $this->assertSame('a=1&b=c+d', $form['body']);
        $this->assertSame('application/x-www-form-urlencoded', $form['headers']['Content-Type']);
        $this->assertSame('raw', $raw['body']);
    }

    public function test_retries_on_5xx_with_exponential_backoff(): void
    {
        $fake = Http::fake(['*' => [new HttpResponse(503), new HttpResponse(502), new HttpResponse(200, [], 'ok')]]);

        $response = $this->client()->retry(3, 100)->get('https://x.test');

        $this->assertSame('ok', $response->body());
        $this->assertCount(3, $fake->recorded());
        $this->assertSame([100, 200], $this->sleeps);
    }

    public function test_honors_retry_after_and_gives_up_after_retries(): void
    {
        Http::fake(['*' => new HttpResponse(429, ['Retry-After' => '2'])]);

        $response = $this->client()->retry(2, 100)->get('https://x.test');

        $this->assertSame(429, $response->status());
        $this->assertSame([2000, 2000], $this->sleeps);
    }

    public function test_does_not_retry_4xx(): void
    {
        $fake = Http::fake(['*' => new HttpResponse(422, [], '{"error":"bad"}')]);

        $response = $this->client()->retry(3)->post('https://x.test', ['a' => 1]);

        $this->assertCount(1, $fake->recorded());
        $this->expectException(RequestException::class);
        $response->throw();
    }

    public function test_retries_connection_errors_then_throws(): void
    {
        $fake = Http::fake(['*' => [new ConnectionException('refused'), new HttpResponse(200, [], 'up')]]);
        $this->assertSame('up', $this->client()->retry(1)->get('https://x.test')->body());

        Http::fake(['*' => new ConnectionException('down')]);
        $this->expectException(ConnectionException::class);
        $this->client()->retry(1)->get('https://x.test');
    }

    public function test_oauth_token_is_cached_and_renewed_on_401(): void
    {
        $tokens = 0;
        $fake = Http::fake([
            'https://auth.test/token' => function (array $request) use (&$tokens) {
                $tokens++;
                return new HttpResponse(200, [], json_encode(['access_token' => "tok{$tokens}", 'expires_in' => 3600]));
            },
            'https://api.test/*' => [new HttpResponse(200), new HttpResponse(401), new HttpResponse(200, [], 'after-renew')],
        ]);
        $oauth = new ClientCredentials('https://auth.test/token', 'id', 'secret', 'eats.order', 'store-1', cache: new ArrayCache());
        $api = $this->client()->withOAuth($oauth);

        $api->get('https://api.test/a');
        $this->assertSame('after-renew', $api->get('https://api.test/b')->body());

        $this->assertSame(2, $tokens);
        $calls = array_values(array_filter($fake->recorded(), fn ($r) => str_starts_with($r['url'], 'https://api.test')));
        $this->assertSame('Bearer tok1', $calls[0]['headers']['Authorization']);
        $this->assertSame('Bearer tok1', $calls[1]['headers']['Authorization']);
        $this->assertSame('Bearer tok2', $calls[2]['headers']['Authorization']);

        $tokenRequest = $fake->recorded()[0];
        parse_str($tokenRequest['body'], $form);
        $this->assertSame(['grant_type' => 'client_credentials', 'scope' => 'eats.order', 'client_id' => 'id', 'client_secret' => 'secret'], $form);
    }

    public function test_oauth_basic_auth_and_failure(): void
    {
        $fake = Http::fake(['*' => new HttpResponse(400, [], '{"error":"invalid_client"}')]);
        $oauth = new ClientCredentials('https://auth.test/token', 'id', 'se:cret', basicAuth: true, cache: new ArrayCache());

        try {
            $oauth->token();
            $this->fail('expected OAuthException');
        } catch (OAuthException $e) {
            $this->assertStringContainsString('invalid_client', $e->getMessage());
        }
        $this->assertSame('Basic ' . base64_encode('id:se%3Acret'), $fake->recorded()[0]['headers']['Authorization']);
        $this->assertStringNotContainsString('client_secret', $fake->recorded()[0]['body']);
    }

    public function test_logging_redacts_secrets(): void
    {
        Http::fake(['*' => new HttpResponse(200, [], '{"access_token":"leak"}')]);
        $logger = new MemoryLogger();

        $this->client()->withLogger($logger)->withToken('bearer-secret')->post('https://x.test/t?api_key=k1&x=1', ['client_secret' => 's']);

        $logged = json_encode($logger->records);
        $this->assertStringNotContainsString('bearer-secret', $logged);
        $this->assertStringNotContainsString('leak', $logged);
        $this->assertStringNotContainsString('k1', $logged);
        $this->assertStringNotContainsString('"s"', $logged);
        $this->assertSame(200, $logger->records[0][2]['status']);
    }

    public function test_clients_are_immutable(): void
    {
        $fake = Http::fake();
        $base = $this->client();
        $base->withHeaders(['X-A' => '1']);
        $base->get('https://x.test');

        $this->assertArrayNotHasKey('X-A', $fake->recorded()[0]['headers']);
    }

    public function test_driver_manager(): void
    {
        $built = 0;
        $manager = new DriverManager(\Countable::class);
        $manager->extend('one', function () use (&$built) { $built++; return new \ArrayObject([1]); });
        $manager->extend('bad', fn () => new \stdClass());

        $this->assertSame($manager->driver('one'), $manager->driver('one'));
        $this->assertSame(1, $built);
        $this->assertSame(['one', 'bad'], $manager->names());
        $this->assertSame($manager->driver('one'), $manager->setDefault('one')->driver());

        $manager->forget('one');
        $manager->driver('one');
        $this->assertSame(2, $built);

        $this->expectException(\InvalidArgumentException::class);
        $manager->driver('bad');
    }
}
