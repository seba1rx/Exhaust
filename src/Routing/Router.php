<?php

// No strict_types on purpose: controllers are called with path params as
// strings, and coercive mode lets "5" reach an `int $id` parameter.

namespace Exhaust\Routing;

use Exhaust\Http\Pipeline;
use Exhaust\Request\Request;
use Exhaust\Response\Response;
use Exhaust\Tools\StringTool;

final class Router
{
    /** HTTP methods the router knows about */
    public const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /** Controller the app must provide for unmatched SPA requests */
    private const NOT_FOUND_CONTROLLER = 'App\\Controllers\\NotFound';

    /**
     * Holds the defined routes, by method then name
     * @var array<string, array<string, array<string, mixed>>>
     */
    protected $routes;

    /**
     * @param array $routes output of Route::all()
     * @throws \Exception when two routes are ambiguous
     */
    public function __construct(array $routes)
    {
        foreach (self::METHODS as $method) {
            $this->routes[$method] = [];
            foreach ($routes[$method] ?? [] as $name => $route) {
                $route['name'] = $name;
                $route['type'] ??= 'spa';
                $route['pipeline'] ??= [];
                $route['function'] ??= null;
                $this->routes[$method][$name] = $route;
            }
        }

        $this->checkForAmbiguousRoutes();
    }

    /**
     * Returns the loaded routes.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function getRoutes(): array
    {
        return $this->routes;
    }

    /**
     * Adds a route after construction (used for built-in routes like /health),
     * unless the app already defines that method + path.
     *
     * @param string $method HTTP method
     * @param string $name route name
     * @param array<string, mixed> $route route definition (path, class, function, type, pipeline)
     * @return bool true when added, false when the app already has the path
     */
    public function addRouteIfMissing(string $method, string $name, array $route): bool
    {
        $method = strtoupper($method);
        foreach ($this->routes[$method] as $existing) {
            if (rtrim($existing['path'], '/') === rtrim($route['path'], '/')) {
                return false;
            }
        }
        $route += ['type' => 'spa', 'pipeline' => [], 'function' => null];
        $route['name'] = $name;
        $this->routes[$method][$name] = $route;
        return true;
    }

    /**
     * Finds the route for a method and path.
     *
     * Literal segments must match exactly; {param} segments match any value.
     * When several routes match, the one with more literal segments wins.
     * HEAD requests fall back to GET routes.
     *
     * @param string $method HTTP method
     * @param string $path request path, e.g. /users/5
     * @return array<string, mixed>|null the route plus 'params' (name => value), null when nothing matches
     */
    public function match(string $method, string $path): ?array
    {
        $method = strtoupper($method);
        if ($method === 'HEAD') {
            $method = 'GET';
        }

        $requestSegments = $this->getRouteSegments(trim($path, '/'));

        if ($requestSegments === []) {
            foreach ($this->routes[$method] ?? [] as $route) {
                if (trim($route['path'], '/') === '') {
                    return $route + ['params' => []];
                }
            }
            if ($method === 'GET' && isset($this->routes['GET']['base'])) {
                return $this->routes['GET']['base'] + ['params' => []];
            }
            return null;
        }

        $best = null;
        $bestScore = -1;
        foreach ($this->routes[$method] ?? [] as $route) {
            $routeSegments = $this->getRouteSegments(trim($route['path'], '/'));
            if (count($routeSegments) !== count($requestSegments)) {
                continue;
            }

            $params = [];
            $score = 0;
            foreach ($routeSegments as $index => $segment) {
                if (StringTool::isWrappedBetween(haystack: $segment, firstChar: '{', finalChar: '}')) {
                    $params[trim($segment, '{}')] = rawurldecode($requestSegments[$index]);
                    continue;
                }
                if ($segment !== $requestSegments[$index]) {
                    continue 2;
                }
                $score++;
            }

            if ($score > $bestScore) {
                $best = $route + ['params' => $params];
                $bestScore = $score;
            }
        }

        return $best;
    }

    /**
     * Lists the methods that have a route for a path (for 405 answers).
     *
     * @param string $path request path
     * @return array<int, string>
     */
    public function allowedMethods(string $path): array
    {
        $allowed = [];
        foreach (self::METHODS as $method) {
            if ($this->match($method, $path) !== null) {
                $allowed[] = $method;
            }
        }
        return $allowed;
    }

    /**
     * Identifies the route of the current request (app()->request), runs its
     * middlewares and controller and returns the controller result.
     *
     * @return array|Response|string|null Commands array (spa), Response, or what the controller returned
     * @throws \Exception
     */
    public function direct(): mixed
    {
        return $this->dispatch(app()->request);
    }

    /**
     * Routes a request: matches it, stores the route on the request, runs the
     * route middlewares and finally the controller.
     *
     * Controllers receive the path params (in declaration order) followed by
     * the payload array: show(string $id, array $payload).
     *
     * @param Request $request
     * @return mixed what the controller (or a short-circuiting middleware) returned
     * @throws \Exception when the route has no callable action
     */
    public function dispatch(Request $request): mixed
    {
        $route = $request->route ?? $this->match($request->getRequestMethod(), (string) $request->uri->path);

        if ($route === null) {
            return $this->notFound($request);
        }

        $request->route = $route;
        $request->routeParams = $route['params'] ?? [];

        return Pipeline::run(
            $request,
            $route['pipeline'] ?? [],
            fn (Request $req): mixed => $this->callController($route, $req)
        );
    }

    /**
     * Instantiates the controller of a route and calls its action.
     *
     * @param array<string, mixed> $route
     * @param Request $request
     * @return mixed the controller result
     * @throws \Exception when the action is not callable
     */
    private function callController(array $route, Request $request): mixed
    {
        $className = $route['class'];
        $args = [...array_values($route['params'] ?? []), $request->payloadAsArray()];

        if ($route['function'] === null) {
            ## single action controllers, invokes action
            $obj = new $className();
            return $obj(...$args);
        }

        ## legacy middlewares are run by the app's base Controller constructor
        $obj = new $className($route['middlewares'] ?? []);

        if (!is_callable([$obj, $route['function']])) {
            throw new \Exception("There is no action associated to the route");
        }

        ## the base Controller may decide not to continue (e.g. expired session)
        if (function_exists('app') && app()->terminate_session) {
            return [];
        }

        return $obj->{$route['function']}(...$args);
    }

    /**
     * Answers a request that matched no route.
     *
     * Async SPA requests go to the app's App\Controllers\NotFound (Commands);
     * anything else (or an app without that class) gets a 404/405 Response.
     *
     * @param Request $request
     * @return mixed
     */
    private function notFound(Request $request): mixed
    {
        $allowed = $this->allowedMethods((string) $request->uri->path);
        if ($allowed !== []) {
            return $this->errorResponse($request, 405)->header('Allow', implode(', ', $allowed));
        }

        $notFound = self::NOT_FOUND_CONTROLLER;
        if ($request->isAsync() && class_exists($notFound)) {
            $obj = new $notFound();
            return $obj();
        }

        return $this->errorResponse($request, 404);
    }

    /**
     * Builds a JSON or text error Response depending on what the client accepts.
     *
     * @param Request $request
     * @param int $status
     * @return Response
     */
    private function errorResponse(Request $request, int $status): Response
    {
        if ($request->wantsJson() || $request->isAsync()) {
            return Response::error($status, requestId: $request->id());
        }
        return Response::text(\Exhaust\Exceptions\HttpException::reason($status), $status);
    }

    /**
     * Checks that no two configured routes with the same method and segment count are
     * ambiguous, i.e. indistinguishable from each other by their literal (non-param)
     * segments. Without this, matching would silently resolve the ambiguity by
     * returning whichever route comes first in PHP's array iteration order.
     *
     * @throws \Exception
     * @return void returns normally when there is no ambiguity
     */
    private function checkForAmbiguousRoutes(): void
    {
        foreach($this->routes as $method => $routesForMethod){
            $routeNames = array_keys($routesForMethod);

            foreach($routeNames as $i => $routeNameA){
                $segmentsA = $this->getRouteSegments(trim($routesForMethod[$routeNameA]['path'], '/'));

                for($j = $i + 1; $j < count($routeNames); $j++){
                    $routeNameB = $routeNames[$j];
                    $segmentsB = $this->getRouteSegments(trim($routesForMethod[$routeNameB]['path'], '/'));

                    if(count($segmentsA) !== count($segmentsB)) continue;

                    ## routes are distinguishable if there is at least one position where both
                    ## have a literal (non-param) segment and those literals differ
                    $distinguishable = false;
                    foreach($segmentsA as $index => $segmentA){
                        $segmentB = $segmentsB[$index];
                        $isParamA = StringTool::isWrappedBetween(haystack: $segmentA, firstChar: '{', finalChar: '}');
                        $isParamB = StringTool::isWrappedBetween(haystack: $segmentB, firstChar: '{', finalChar: '}');

                        if(!$isParamA && !$isParamB && $segmentA !== $segmentB){
                            $distinguishable = true;
                            break;
                        }
                    }

                    if(!$distinguishable){
                        throw new \Exception("Las rutas '{$routeNameA}' y '{$routeNameB}' (metodo {$method}) son ambiguas: tienen la misma cantidad de segmentos y no se pueden distinguir por ningun segmento literal");
                    }
                }
            }
        }
    }

    /**
     * Returns the segments of a path without leading/trailing slashes
     *
     * @param string $uri_route
     * @return array<int, string>
     */
    private function getRouteSegments(string $uri_route): array
    {
        if($uri_route == "" || $uri_route == "/"){
            return [];
        }

        return explode("/", $uri_route);
    }
}
