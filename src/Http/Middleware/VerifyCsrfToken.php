<?php

declare(strict_types=1);

namespace Exhaust\Http\Middleware;

use Exhaust\Contracts\RouteMiddlewareBlueprint;
use Exhaust\Exceptions\HttpException;
use Exhaust\Request\Request;
use Exhaust\Security\Csrf;

/**
 * Rejects state-changing requests without the session's CSRF token.
 *
 * GET, HEAD and OPTIONS pass. Other methods must send the token in the
 * X-CSRF-Token header (engeen.js does it from the csrf-token meta tag) or in a
 * `_token` field. Do not put it on webhooks or server-to-server routes: they
 * authenticate with a signature or a token instead.
 *
 *   $routes->group(['middleware' => ['csrf']], fn (Route $r) => ...);
 *   // or for every SPA route: 'request' => ['csrf' => true]
 */
class VerifyCsrfToken implements RouteMiddlewareBlueprint
{
    /** Methods that must not change state, so they need no token */
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * {@inheritDoc}
     *
     * @throws HttpException 419 when the token is missing or does not match
     */
    public function handle(Request $request, \Closure $next): mixed
    {
        if (!self::passes($request)) {
            throw new HttpException(419, 'The page expired, reload it and try again');
        }
        return $next($request);
    }

    /**
     * Tells whether a request carries a valid token (or needs none).
     *
     * @param Request $request
     * @return bool
     */
    public static function passes(Request $request): bool
    {
        if (in_array($request->getRequestMethod(), self::SAFE_METHODS, true)) {
            return true;
        }
        return Csrf::verify($request->header(Csrf::HEADER) ?? $request->rawString('_token'));
    }
}
