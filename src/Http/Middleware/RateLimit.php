<?php

declare(strict_types=1);

namespace Exhaust\Http\Middleware;

use Exhaust\Cache\Cache;
use Exhaust\Contracts\CacheBlueprint;
use Exhaust\Contracts\RouteMiddlewareBlueprint;
use Exhaust\Exceptions\TooManyRequestsHttpException;
use Exhaust\Http\ClientIp;
use Exhaust\Request\Request;
use Exhaust\Response\Response;

/**
 * Fixed-window rate limiting.
 *
 * Counts requests per key (client IP by default) in windows of $decaySeconds.
 * Over the limit it answers 429 with Retry-After. Adds X-RateLimit-* headers
 * when the controller returns a Response.
 *
 *   'throttle:60,60'                                // 60 requests per minute per IP
 *   new RateLimit(100, 60, fn (Request $r) => $r->header('X-Store-Id'))
 */
class RateLimit implements RouteMiddlewareBlueprint
{
    /**
     * @param int $maxAttempts requests allowed per window
     * @param int $decaySeconds window length in seconds
     * @param \Closure(Request): (string|null)|null $key resolves the bucket key; defaults to the client IP
     * @param CacheBlueprint|null $store counter store; defaults to Cache::store()
     */
    public function __construct(
        private readonly int $maxAttempts = 60,
        private readonly int $decaySeconds = 60,
        private readonly \Closure|string|null $key = null,
        private readonly ?CacheBlueprint $store = null,
    ) {
    }

    /**
     * {@inheritDoc}
     *
     * @throws TooManyRequestsHttpException 429 when the limit is exceeded
     */
    public function handle(Request $request, \Closure $next): mixed
    {
        $store = $this->store ?? Cache::store();
        // a string third argument names the budget: 'throttle:60,60,burst'
        $bucket = $this->key instanceof \Closure ? ($this->key)($request) : null;
        $name = is_string($this->key) && $this->key !== '' ? $this->key . ':' : '';
        $bucket = $bucket ?? ClientIp::bucket(ClientIp::of($request));
        $cacheKey = 'ratelimit:' . $name . ($request->route['name'] ?? $request->uri->path) . ':' . $bucket;

        $hits = $store->increment($cacheKey, 1, $this->decaySeconds);
        $remaining = max(0, $this->maxAttempts - $hits);

        if ($hits > $this->maxAttempts) {
            throw new TooManyRequestsHttpException($store->ttl($cacheKey) ?? $this->decaySeconds, 'Too Many Requests', [
                'X-RateLimit-Limit' => (string) $this->maxAttempts,
                'X-RateLimit-Remaining' => '0',
            ]);
        }

        $result = $next($request);

        if ($result instanceof Response) {
            $result->header('X-RateLimit-Limit', (string) $this->maxAttempts)
                ->header('X-RateLimit-Remaining', (string) $remaining);
        }

        return $result;
    }
}
