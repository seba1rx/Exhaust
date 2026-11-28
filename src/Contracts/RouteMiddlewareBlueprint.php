<?php

declare(strict_types=1);

namespace Exhaust\Contracts;

use Exhaust\Request\Request;

/**
 * Contract for middlewares run by the router around a route's controller.
 *
 * Unlike MiddlewareBlueprint (PSR-15, needs a PSR-7 implementation), this
 * works directly on the framework Request. A middleware either calls
 * $next($request) to continue, or short-circuits by returning a Response
 * (or throwing an HttpException).
 *
 *   final class RequireJson implements RouteMiddlewareBlueprint
 *   {
 *       public function handle(Request $request, \Closure $next): mixed
 *       {
 *           if (!$request->wantsJson()) {
 *               return Response::error(415);
 *           }
 *           return $next($request);
 *       }
 *   }
 *
 * Registered per route or group: ->middleware([RequireJson::class]).
 */
interface RouteMiddlewareBlueprint
{
    /**
     * Handles the request.
     *
     * @param Request $request the current request
     * @param \Closure(Request): mixed $next the rest of the pipeline (ends in the controller)
     * @return mixed what $next returned, or a Response to short-circuit
     */
    public function handle(Request $request, \Closure $next): mixed;
}
