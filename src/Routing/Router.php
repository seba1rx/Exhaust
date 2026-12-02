<?php

// No strict_types on purpose: controllers are called with path params as
// strings, and coercive mode lets "5" reach an `int $id` parameter.

namespace Exhaust\Routing;

use Exhaust\Exceptions\ErrorResponder;
use Exhaust\Exceptions\MethodNotAllowedHttpException;
use Exhaust\Exceptions\NotFoundHttpException;
use Exhaust\Http\ContentNegotiator;
use Exhaust\Http\Pipeline;
use Exhaust\Http\ResponseFormat;
use Exhaust\Request\Request;
use Exhaust\Response\Commands;
use Exhaust\Response\Response;

/**
 * Matches requests against the app routes and dispatches them.
 *
 * Routes are indexed by method and segment count and sorted by literal count,
 * so match() only looks at the routes that could match and stops at the first
 * hit. The ambiguity check (AmbiguityDetector) runs on construction unless
 * $checkAmbiguity is false: App enables it only in debug (or with
 * routing.check_ambiguity) and `php bin/engeen route:check` runs it in CI.
 */
final class Router
{
    /** HTTP methods the router knows about */
    public const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /** Controller the app may provide for unmatched async SPA requests */
    public const DEFAULT_NOT_FOUND_CONTROLLER = 'App\\Controllers\\NotFound';

    /**
     * Holds the defined routes, by method then name
     * @var array<string, array<string, array<string, mixed>>>
     */
    protected $routes;

    /**
     * Routes by method and segment count, sorted by literal count (desc, stable)
     * @var array<string, array<int, array<int, array{name: string, literals: array<int, string>, params: array<int, string>, literalCount: int}>>>
     */
    private array $index = [];

    /**
     * Route names by method and normalized path, to detect duplicates in addRouteIfMissing()
     * @var array<string, array<string, string>>
     */
    private array $paths = [];

    /**
     * Invokable controller answering unmatched async SPA requests, null to disable it
     * @var string|null
     */
    private ?string $notFoundController = self::DEFAULT_NOT_FOUND_CONTROLLER;

    /**
     * @param array $routes output of Route::all() (or of the route cache)
     * @param bool $checkAmbiguity run the ambiguity check (skip it in production, run route:check in CI)
     * @throws AmbiguousRoutesException when two routes are ambiguous and $checkAmbiguity is true
     */
    public function __construct(array $routes, bool $checkAmbiguity = true)
    {
        foreach (self::METHODS as $method) {
            $this->routes[$method] = [];
            $this->index[$method] = [];
            $this->paths[$method] = [];
            foreach ($routes[$method] ?? [] as $name => $route) {
                $this->store($method, (string) $name, $route);
            }
            foreach ($this->index[$method] as $count => $bucket) {
                $this->index[$method][$count] = self::sortByLiterals($bucket);
            }
        }

        if ($checkAmbiguity) {
            $this->assertUnambiguous();
        }
    }

    /**
     * Lists the pairs of routes the router can not tell apart.
     *
     * @return array<int, array{method: string, a: string, b: string, pathA: string, pathB: string, actionA: string, actionB: string}>
     */
    public function ambiguities(): array
    {
        return AmbiguityDetector::find($this->routes);
    }

    /**
     * Fails when there are ambiguous routes.
     *
     * @return void returns normally when every route can be told apart
     * @throws AmbiguousRoutesException listing every ambiguous pair
     */
    public function assertUnambiguous(): void
    {
        $pairs = $this->ambiguities();
        if ($pairs !== []) {
            throw new AmbiguousRoutesException($pairs);
        }
    }

    /**
     * Sets the invokable controller that answers unmatched async SPA requests.
     *
     * @param string|null $class controller class, null to always answer with the default 404
     * @return static
     */
    public function setNotFoundController(?string $class): static
    {
        $this->notFoundController = $class;
        return $this;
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
     * unless the app already defines that method + path. A route with the
     * same name is replaced, as overwriting the route array did in 1.1.
     *
     * @param string $method HTTP method
     * @param string $name route name
     * @param array<string, mixed> $route route definition (path, class, function, type, pipeline, session)
     * @return bool true when added, false when the app already has the path
     */
    public function addRouteIfMissing(string $method, string $name, array $route): bool
    {
        $method = strtoupper($method);
        if (isset($this->paths[$method][self::normalize((string) $route['path'])])) {
            return false;
        }

        $this->remove($method, $name);
        $entry = $this->store($method, $name, $route);
        $count = count($entry['literals']) + count($entry['params']);
        $bucket = $this->index[$method][$count];
        array_pop($bucket);
        $this->index[$method][$count] = self::insertSorted($bucket, $entry);
        return true;
    }

    /**
     * Finds the route for a method and path.
     *
     * Literal segments must match exactly; {param} segments match any value.
     * When several routes match, the one with more literal segments wins
     * (/users/me beats /users/{id} whatever the declaration order). A tie is
     * only possible between ambiguous routes (see route:check); then the one
     * declared first wins. HEAD requests fall back to GET routes.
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

        $requestSegments = AmbiguityDetector::segments($path);

        foreach ($this->index[$method][count($requestSegments)] ?? [] as $entry) {
            $params = self::matchEntry($entry, $requestSegments);
            if ($params !== null) {
                return $this->routes[$method][$entry['name']] + ['params' => $params];
            }
        }

        if ($requestSegments === [] && $method === 'GET' && isset($this->routes['GET']['base'])) {
            return $this->routes['GET']['base'] + ['params' => []];
        }
        return null;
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
            // keep what the middleware queued (dialog, redirect script): an empty answer froze the client
            return Commands::all();
        }

        return $obj->{$route['function']}(...$args);
    }

    /**
     * Answers a request that matched no route.
     *
     * - The path exists with other methods → 405 with Allow.
     * - Async SPA request and the app has a not-found controller → its
     *   commands with status 404 (a Response it returns is sent as is, which
     *   is the way to keep answering 200).
     * - Anything else → the 404 of ErrorResponder in the negotiated format.
     *
     * @param Request $request
     * @return Response
     * @throws \Exception when the not-found controller returns invalid commands
     */
    private function notFound(Request $request): Response
    {
        $allowed = $this->allowedMethods((string) $request->uri->path);
        if ($allowed !== []) {
            return ErrorResponder::respond(new MethodNotAllowedHttpException($allowed), $request);
        }

        $headless = (bool) config('headless', false);
        $notFound = $this->notFoundController;
        if ($notFound !== null && ContentNegotiator::for($request, $headless) === ResponseFormat::Commands && class_exists($notFound)) {
            $result = (new $notFound())();
            if ($result instanceof Response) {
                return $result;
            }
            if (is_array($result)) {
                // root object ({} for no commands) and invalid UTF-8 replaced, as engeen.js always got in 1.1
                return Response::json((object) Commands::validateCommands($result), 404, [], JSON_INVALID_UTF8_SUBSTITUTE);
            }
        }

        return ErrorResponder::respond(new NotFoundHttpException(), $request);
    }

    /**
     * Normalizes and stores a route, adding it at the end of its index bucket.
     *
     * @param string $method
     * @param string $name
     * @param array<string, mixed> $route
     * @return array{name: string, literals: array<int, string>, params: array<int, string>, literalCount: int} the index entry
     */
    private function store(string $method, string $name, array $route): array
    {
        $route['name'] = $name;
        $route['type'] ??= 'spa';
        $route['pipeline'] ??= [];
        $route['function'] ??= null;
        $route['session'] ??= null;
        $this->routes[$method][$name] = $route;
        $this->paths[$method][self::normalize((string) $route['path'])] = $name;

        $entry = ['name' => $name, 'literals' => [], 'params' => [], 'literalCount' => 0];
        foreach (AmbiguityDetector::segments((string) $route['path']) as $position => $segment) {
            if (AmbiguityDetector::isParam($segment)) {
                $entry['params'][$position] = trim($segment, '{}');
            } else {
                $entry['literals'][$position] = $segment;
            }
        }
        $entry['literalCount'] = count($entry['literals']);
        $this->index[$method][count($entry['literals']) + count($entry['params'])][] = $entry;
        return $entry;
    }

    /**
     * Drops a route from the routes, the index and the path list.
     *
     * @param string $method
     * @param string $name
     * @return void nothing changes when the route does not exist
     */
    private function remove(string $method, string $name): void
    {
        $route = $this->routes[$method][$name] ?? null;
        if ($route === null) {
            return;
        }

        unset($this->routes[$method][$name], $this->paths[$method][self::normalize((string) $route['path'])]);
        $count = count(AmbiguityDetector::segments((string) $route['path']));
        $this->index[$method][$count] = array_values(array_filter(
            $this->index[$method][$count] ?? [],
            static fn (array $entry): bool => $entry['name'] !== $name
        ));
    }

    /**
     * Checks one index entry against the request segments.
     *
     * @param array{literals: array<int, string>, params: array<int, string>} $entry
     * @param array<int, string> $requestSegments
     * @return array<string, string>|null params (name => decoded value), null when it does not match
     */
    private static function matchEntry(array $entry, array $requestSegments): ?array
    {
        foreach ($entry['literals'] as $position => $literal) {
            if ($requestSegments[$position] !== $literal) {
                return null;
            }
        }

        $params = [];
        foreach ($entry['params'] as $position => $name) {
            $params[$name] = rawurldecode($requestSegments[$position]);
        }
        return $params;
    }

    /**
     * Sorts a bucket by literal count, keeping declaration order on ties.
     *
     * @param array<int, array{literalCount: int}> $bucket
     * @return array<int, array{literalCount: int}>
     */
    private static function sortByLiterals(array $bucket): array
    {
        // usort is stable since PHP 8.0, which is what keeps "first declared wins" on ties
        usort($bucket, static fn (array $a, array $b): int => $b['literalCount'] <=> $a['literalCount']);
        return $bucket;
    }

    /**
     * Inserts an entry after the entries with the same or more literals.
     *
     * @param array<int, array{literalCount: int}> $bucket sorted bucket
     * @param array{literalCount: int} $entry
     * @return array<int, array{literalCount: int}>
     */
    private static function insertSorted(array $bucket, array $entry): array
    {
        $position = count($bucket);
        foreach ($bucket as $i => $existing) {
            if ($existing['literalCount'] < $entry['literalCount']) {
                $position = $i;
                break;
            }
        }
        array_splice($bucket, $position, 0, [$entry]);
        return $bucket;
    }

    /**
     * Normalizes a path for duplicate detection.
     *
     * @param string $path
     * @return string e.g. 'users/{id}'
     */
    private static function normalize(string $path): string
    {
        return trim($path, '/');
    }
}
