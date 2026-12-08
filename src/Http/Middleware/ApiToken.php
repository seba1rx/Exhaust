<?php

declare(strict_types=1);

namespace Exhaust\Http\Middleware;

use Exhaust\Contracts\RouteMiddlewareBlueprint;
use Exhaust\Exceptions\UnauthorizedHttpException;
use Exhaust\Request\Request;

/**
 * Service-to-service authentication with a static token.
 *
 * Reads "Authorization: Bearer <token>" (or a custom header) and checks it
 * against a list of tokens or a resolver. A resolver may return the
 * authenticated client (any truthy value), which is stored in
 * $request->attributes['api_client'].
 *
 *   new ApiToken(['token-a', 'token-b'])
 *   new ApiToken(fn (string $token, Request $r) => ApiClient::findByToken($token))
 *
 * Mark the parameter that receives the token in your resolver with #[\SensitiveParameter]:
 * PHP then hides it in stack traces.
 */
class ApiToken implements RouteMiddlewareBlueprint
{
    /**
     * @param string|array<int, string>|\Closure(string, Request): mixed $tokens valid token(s) or a resolver
     * @param string|null $header custom header to read instead of the bearer token
     */
    public function __construct(
        private readonly string|array|\Closure $tokens,
        private readonly ?string $header = null,
    ) {
    }

    /**
     * {@inheritDoc}
     *
     * @throws UnauthorizedHttpException 401 when the token is missing or not valid
     */
    public function handle(Request $request, \Closure $next): mixed
    {
        $token = $this->header === null ? $request->bearerToken() : $request->header($this->header);
        if ($token === null || $token === '') {
            throw new UnauthorizedHttpException('Bearer', 'Missing API token');
        }

        if ($this->tokens instanceof \Closure) {
            $client = ($this->tokens)($token, $request);
            if (!$client) {
                throw new UnauthorizedHttpException('Bearer', 'Invalid API token');
            }
            $request->attributes['api_client'] = $client;
            return $next($request);
        }

        foreach ((array) $this->tokens as $valid) {
            if (is_string($valid) && $valid !== '' && hash_equals($valid, $token)) {
                return $next($request);
            }
        }

        throw new UnauthorizedHttpException('Bearer', 'Invalid API token');
    }
}
