<?php

declare(strict_types=1);

namespace Exhaust\Http\Middleware;

use Exhaust\Contracts\IdempotencyBlueprint;
use Exhaust\Contracts\RouteMiddlewareBlueprint;
use Exhaust\Idempotency\Idempotency;
use Exhaust\Request\Request;
use Exhaust\Response\Response;

/**
 * Answers 200 to repeated deliveries of the same event without running the controller again.
 *
 *   new Idempotent(fn (Request $r) => 'uber:' . ($r->json()['event_id'] ?? ''))
 *   new Idempotent('Idempotency-Key')        // key taken from a header
 *
 * Keys are separate for each tenant when it is set before this middleware (list it after
 * ResolveTenant). IdempotentReplay also answers a retry with the first response.
 *
 * When the controller throws or answers 5xx the key is released, so the
 * sender's retry is processed. A null/empty key skips the check.
 */
class Idempotent implements RouteMiddlewareBlueprint
{
    /**
     * @param string|\Closure(Request): (string|null) $key header name, or a resolver of the key
     * @param IdempotencyBlueprint|null $store defaults to Idempotency::store()
     * @param int $ttl seconds a key is remembered
     */
    public function __construct(
        private readonly string|\Closure $key,
        private readonly ?IdempotencyBlueprint $store = null,
        private readonly int $ttl = Idempotency::DEFAULT_TTL,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function handle(Request $request, \Closure $next): mixed
    {
        $key = $this->key instanceof \Closure ? ($this->key)($request) : $request->header($this->key);
        if ($key === null || $key === '') {
            return $next($request);
        }

        $store = $this->store ?? Idempotency::store();
        $scoped = Idempotency::scope($request, (string) $key);

        if (!$store->claim($scoped, $this->ttl)) {
            return Response::json(['status' => 'duplicate', 'key' => $key])->header('X-Idempotent-Replay', 'true');
        }

        try {
            $result = $next($request);
        } catch (\Throwable $e) {
            $store->release($scoped);
            throw $e;
        }

        if ($result instanceof Response && $result->getStatus() >= 500) {
            $store->release($scoped);
        }

        return $result;
    }
}
