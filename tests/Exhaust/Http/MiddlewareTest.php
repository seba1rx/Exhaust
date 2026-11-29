<?php

declare(strict_types=1);

namespace tests\Exhaust\Http;

use Exhaust\Cache\ArrayCache;
use Exhaust\Contracts\RouteMiddlewareBlueprint;
use Exhaust\Exceptions\HttpException;
use Exhaust\Http\Middleware\ApiToken;
use Exhaust\Http\Middleware\HmacSignature;
use Exhaust\Http\Middleware\IpAllowlist;
use Exhaust\Http\Middleware\RateLimit;
use Exhaust\Http\Pipeline;
use Exhaust\Request\Request;
use Exhaust\Response\Response;
use PHPUnit\Framework\TestCase;

final class TagMiddleware implements RouteMiddlewareBlueprint
{
    public function __construct(private string $tag = 'default', private int $n = 0)
    {
    }

    public function handle(Request $request, \Closure $next): mixed
    {
        $request->attributes['tags'][] = $this->tag . ':' . $this->n;
        return $next($request);
    }
}

final class MiddlewareTest extends TestCase
{
    protected function tearDown(): void
    {
        Pipeline::resetAliases();
    }

    private function ok(): \Closure
    {
        return static fn (Request $r): Response => Response::text('ok');
    }

    private function assertHttpStatus(int $status, callable $fn): HttpException
    {
        try {
            $fn();
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatus());
            return $e;
        }
        $this->fail("Expected HttpException {$status}");
    }

    // --- Pipeline ---

    public function test_pipeline_resolves_class_with_string_args(): void
    {
        $request = Request::create('GET', '/');
        Pipeline::run($request, [TagMiddleware::class . ':a,3', new TagMiddleware('b')], $this->ok());

        $this->assertSame(['a:3', 'b:0'], $request->attributes['tags']);
    }

    public function test_pipeline_alias(): void
    {
        Pipeline::alias('tag', TagMiddleware::class);
        $request = Request::create('GET', '/');
        Pipeline::run($request, ['tag:x'], $this->ok());

        $this->assertSame(['x:0'], $request->attributes['tags']);
    }

    public function test_pipeline_aliases_lists_built_in_and_registered_aliases(): void
    {
        Pipeline::alias('tag', TagMiddleware::class);
        $aliases = Pipeline::aliases();

        $this->assertSame(RateLimit::class, $aliases['throttle']);
        $this->assertSame(TagMiddleware::class, $aliases['tag']);
    }

    public function test_pipeline_rejects_unknown_middleware(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Pipeline::run(Request::create('GET', '/'), ['Nope\\Missing'], $this->ok());
    }

    public function test_pipeline_rejects_class_without_contract(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Pipeline::run(Request::create('GET', '/'), [\stdClass::class], $this->ok());
    }

    // --- HmacSignature ---

    public function test_hmac_accepts_valid_signature_of_raw_body(): void
    {
        $body = '{"event_id":"e1",  "total": 10}';
        $sig = hash_hmac('sha256', $body, 'secret');
        $request = Request::create('POST', '/hook', ['X-Signature' => $sig], $body);

        $response = (new HmacSignature('secret'))->handle($request, $this->ok());
        $this->assertSame('ok', $response->getBody());
    }

    public function test_hmac_rejects_wrong_or_missing_signature(): void
    {
        $mw = new HmacSignature('secret');
        $this->assertHttpStatus(401, fn () => $mw->handle(Request::create('POST', '/', ['X-Signature' => 'bad'], '{}'), $this->ok()));
        $this->assertHttpStatus(401, fn () => $mw->handle(Request::create('POST', '/', [], '{}'), $this->ok()));
    }

    public function test_hmac_dynamic_secret_base64_and_prefix(): void
    {
        $body = '{"store":"s2"}';
        $secrets = ['s1' => 'one', 's2' => 'two'];
        $sig = 'sha256=' . base64_encode(hash_hmac('sha256', $body, 'two', true));
        $mw = new HmacSignature(
            secret: fn (Request $r) => $secrets[$r->json()['store']] ?? null,
            header: 'X-Hub-Signature',
            encoding: 'base64',
            prefix: 'sha256=',
        );

        $this->assertSame('ok', $mw->handle(Request::create('POST', '/', ['X-Hub-Signature' => $sig], $body), $this->ok())->getBody());

        // unknown store → no secret → 401
        $this->assertHttpStatus(401, fn () => $mw->handle(Request::create('POST', '/', ['X-Hub-Signature' => $sig], '{"store":"zz"}'), $this->ok()));
    }

    public function test_hmac_with_timestamp_rejects_old_requests(): void
    {
        $body = '{}';
        $mw = new HmacSignature('k', timestampHeader: 'X-Timestamp', tolerance: 60);

        $now = (string) time();
        $valid = hash_hmac('sha256', $now . '.' . $body, 'k');
        $this->assertSame('ok', $mw->handle(Request::create('POST', '/', ['X-Signature' => $valid, 'X-Timestamp' => $now], $body), $this->ok())->getBody());

        $old = (string) (time() - 3600);
        $oldSig = hash_hmac('sha256', $old . '.' . $body, 'k');
        $this->assertHttpStatus(401, fn () => $mw->handle(Request::create('POST', '/', ['X-Signature' => $oldSig, 'X-Timestamp' => $old], $body), $this->ok()));
    }

    // --- ApiToken ---

    public function test_api_token_list(): void
    {
        $mw = new ApiToken(['t1', 't2']);
        $this->assertSame('ok', $mw->handle(Request::create('GET', '/', ['Authorization' => 'Bearer t2']), $this->ok())->getBody());

        $e = $this->assertHttpStatus(401, fn () => $mw->handle(Request::create('GET', '/', ['Authorization' => 'Bearer x']), $this->ok()));
        $this->assertSame('Bearer', $e->getHeaders()['WWW-Authenticate']);
        $this->assertHttpStatus(401, fn () => $mw->handle(Request::create('GET', '/'), $this->ok()));
    }

    public function test_api_token_resolver_and_custom_header(): void
    {
        $mw = new ApiToken(fn (string $token) => $token === 'abc' ? ['client' => 'vesubio'] : null, 'X-Api-Key');
        $request = Request::create('GET', '/', ['X-Api-Key' => 'abc']);

        $mw->handle($request, $this->ok());
        $this->assertSame(['client' => 'vesubio'], $request->attributes['api_client']);
        $this->assertHttpStatus(401, fn () => $mw->handle(Request::create('GET', '/', ['X-Api-Key' => 'nope']), $this->ok()));
    }

    // --- RateLimit ---

    public function test_rate_limit_blocks_after_max_attempts(): void
    {
        $mw = new RateLimit(2, 60, store: new ArrayCache());
        $request = fn () => Request::create('GET', '/', [], '', ['REMOTE_ADDR' => '1.1.1.1']);

        $first = $mw->handle($request(), $this->ok());
        $this->assertSame('1', $first->getHeader('X-RateLimit-Remaining'));
        $mw->handle($request(), $this->ok());

        $e = $this->assertHttpStatus(429, fn () => $mw->handle($request(), $this->ok()));
        $this->assertSame('60', $e->getHeaders()['Retry-After']);

        // another IP has its own bucket
        $this->assertSame('ok', $mw->handle(Request::create('GET', '/', [], '', ['REMOTE_ADDR' => '2.2.2.2']), $this->ok())->getBody());
    }

    public function test_rate_limit_custom_key(): void
    {
        $mw = new RateLimit(1, 60, fn (Request $r) => $r->header('X-Store'), new ArrayCache());
        $mw->handle(Request::create('GET', '/', ['X-Store' => 'a']), $this->ok());
        $this->assertSame('ok', $mw->handle(Request::create('GET', '/', ['X-Store' => 'b']), $this->ok())->getBody());
        $this->assertHttpStatus(429, fn () => $mw->handle(Request::create('GET', '/', ['X-Store' => 'a']), $this->ok()));
    }

    // --- IpAllowlist ---

    public function test_ip_matching(): void
    {
        $this->assertTrue(IpAllowlist::matches('10.20.30.40', '10.0.0.0/8'));
        $this->assertTrue(IpAllowlist::matches('192.168.1.130', '192.168.1.128/25'));
        $this->assertFalse(IpAllowlist::matches('192.168.1.127', '192.168.1.128/25'));
        $this->assertTrue(IpAllowlist::matches('203.0.113.7', '203.0.113.7'));
        $this->assertTrue(IpAllowlist::matches('2001:db8::1', '2001:db8::/32'));
        $this->assertFalse(IpAllowlist::matches('2001:db9::1', '2001:db8::/32'));
        $this->assertFalse(IpAllowlist::matches('10.0.0.1', '2001:db8::/32'));
        $this->assertFalse(IpAllowlist::matches('not-an-ip', '0.0.0.0/0'));
        $this->assertTrue(IpAllowlist::matches('8.8.8.8', '0.0.0.0/0'));
    }

    public function test_ip_allowlist_middleware_and_string_spec(): void
    {
        $request = fn (string $ip) => Request::create('GET', '/', [], '', ['REMOTE_ADDR' => $ip]);

        $this->assertSame('ok', Pipeline::run($request('10.0.0.5'), ['ip:10.0.0.0/8,1.2.3.4'], $this->ok())->getBody());
        $this->assertHttpStatus(403, fn () => Pipeline::run($request('9.9.9.9'), ['ip:10.0.0.0/8,1.2.3.4'], $this->ok()));
    }
}
