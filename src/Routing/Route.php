<?php

declare(strict_types=1);

namespace Exhaust\Routing;

/**
 * Collects the route definitions of the app (config/routes.php).
 *
 *   $routes = new Route();
 *   $routes->get('/', [Wellcome::class, 'showLandingPage'])->name('base');
 *
 *   $routes->group(['prefix' => 'webhooks', 'type' => 'api', 'middleware' => ['throttle:120,60']], function (Route $r) {
 *       $r->post('/uber', [UberWebhook::class, 'receive'])->middleware([VerifyUberSignature::class]);
 *   });
 *
 *   return $routes->all();
 *
 * Route types:
 *  - 'spa' (default): the classic Engeen flow. Navigation requests render the
 *    main template; XHR/fetch requests reach the controller, which returns Commands.
 *  - 'api': always dispatched to the controller, whatever the headers. The
 *    controller returns a Response (or an array, sent as JSON). Errors are JSON.
 *  - 'raw': like 'api', but errors are plain text (for clients that are not JSON).
 */
class Route
{
    /** Route types accepted by type() and groups */
    public const TYPES = ['spa', 'api', 'raw'];

    /** Session modes accepted by readOnlySession() and the 'session' group attribute */
    public const SESSION_MODES = ['write', 'readonly'];

    /**
     * Hydrated with the routes defined in config/routes.php
     * @var array<string, array<string, array<string, mixed>>>
     */
    private $routes = [
        "GET" => [],
        "POST" => [],
        "PUT" => [],
        "PATCH" => [],
        "DELETE" => [],
    ];

    /**
     * Method and name of the route the chained calls apply to
     * @var array{0: string, 1: string}|null
     */
    private ?array $current = null;

    /**
     * Attributes of the groups being defined, outermost first
     * @var array<int, array<string, mixed>>
     */
    private array $groupStack = [];

    /**
     * Creates a GET route
     *
     * @param string $path
     * @param array $action [Controller::class, 'method'] or [InvokableController::class]
     * @return Route
     */
    public function registerGetRoute(string $path, array $action): Route
    {
        return $this->registerRoute("GET", $path, $action);
    }

    /**
     * Creates a POST route
     *
     * @param string $path
     * @param array $action [Controller::class, 'method'] or [InvokableController::class]
     * @return Route
     */
    public function registerPostRoute(string $path, array $action): Route
    {
        return $this->registerRoute("POST", $path, $action);
    }

    /**
     * Creates a PUT route
     *
     * @param string $path
     * @param array $action [Controller::class, 'method'] or [InvokableController::class]
     * @return Route
     */
    public function registerPutRoute(string $path, array $action): Route
    {
        return $this->registerRoute("PUT", $path, $action);
    }

    /**
     * Creates a DELETE route
     *
     * @param string $path
     * @param array $action [Controller::class, 'method'] or [InvokableController::class]
     * @return Route
     */
    public function registerDeleteRoute(string $path, array $action): Route
    {
        return $this->registerRoute("DELETE", $path, $action);
    }

    /**
     * Short alias of registerGetRoute().
     *
     * @param string $path
     * @param array $action
     * @return Route
     */
    public function get(string $path, array $action): Route
    {
        return $this->registerRoute("GET", $path, $action);
    }

    /**
     * Short alias of registerPostRoute().
     *
     * @param string $path
     * @param array $action
     * @return Route
     */
    public function post(string $path, array $action): Route
    {
        return $this->registerRoute("POST", $path, $action);
    }

    /**
     * Short alias of registerPutRoute().
     *
     * @param string $path
     * @param array $action
     * @return Route
     */
    public function put(string $path, array $action): Route
    {
        return $this->registerRoute("PUT", $path, $action);
    }

    /**
     * Creates a PATCH route.
     *
     * @param string $path
     * @param array $action
     * @return Route
     */
    public function patch(string $path, array $action): Route
    {
        return $this->registerRoute("PATCH", $path, $action);
    }

    /**
     * Short alias of registerDeleteRoute().
     *
     * @param string $path
     * @param array $action
     * @return Route
     */
    public function delete(string $path, array $action): Route
    {
        return $this->registerRoute("DELETE", $path, $action);
    }

    /**
     * Defines routes that share attributes.
     *
     * Supported attributes:
     *  - 'prefix'     => 'webhooks'          (prepended to every path)
     *  - 'type'       => 'api' | 'raw' | 'spa'
     *  - 'middleware' => [...]               (route middlewares, run before the route's own)
     *  - 'as'         => 'webhooks.'         (prepended to route names)
     *  - 'session'    => 'readonly' | 'write' | null (see readOnlySession(); null inherits)
     *  - 'no_store'   => true (see noStore())
     *
     * Groups can be nested; prefixes, names and middlewares accumulate and the
     * innermost type and session mode win.
     *
     * @param array<string, mixed> $attributes
     * @param callable(Route): void $routes defines the routes of the group
     * @return Route
     * @throws \InvalidArgumentException on an unknown type or session mode
     */
    public function group(array $attributes, callable $routes): Route
    {
        if (isset($attributes['type'])) {
            $this->assertType((string) $attributes['type']);
        }
        // null means "inherit", like a group without the attribute
        if (isset($attributes['session'])) {
            $this->assertSessionMode($attributes['session']);
        }

        $this->groupStack[] = $attributes;
        try {
            $routes($this);
        } finally {
            array_pop($this->groupStack);
        }

        return $this;
    }

    /**
     * Name of a route declared without name(). It must be the same on every request (routes.php
     * runs each time): idempotency keys and rate limit budgets are scoped by it.
     *
     * @param string $method
     * @param string $path with the group prefixes
     *
     * @return string 'r' and 15 hexadecimal characters of the method and path, numbered when repeated
     */
    private function defaultName(string $method, string $path): string
    {
        $base = 'r' . substr(hash('sha256', $method . ' ' . $path), 0, 15);
        $name = $base;
        for ($i = 2; isset($this->routes[$method][$name]); $i++) {
            $name = "{$base}-{$i}";
        }
        return $name;
    }

    /**
     * Adds a new route
     *
     * @param string $method
     * @param string $path
     * @param array $action
     * @return Route
     */
    private function registerRoute(string $method, string $path, array $action): Route
    {
        $action_assoc = $this->bindActionProperties($action);

        $type = 'spa';
        $pipeline = [];
        $prefix = '';
        $session = null;
        $noStore = false;
        foreach ($this->groupStack as $group) {
            $noStore = $noStore || !empty($group['no_store']);
            $prefix .= '/' . trim((string) ($group['prefix'] ?? ''), '/');
            $type = $group['type'] ?? $type;
            $session = $group['session'] ?? $session;
            $pipeline = array_merge($pipeline, (array) ($group['middleware'] ?? []));
        }

        $fullPath = self::joinPath($prefix, $path);
        $name = $this->defaultName($method, $fullPath);

        $this->routes[$method][$name] = [
            "path" => $fullPath,
            "class" => $action_assoc['class'],
            "function" => $action_assoc['function'],
            "type" => $type,
            "pipeline" => $pipeline,
        ];
        // routes without a session group keep the 1.1 shape, so the key only appears when set
        if ($session !== null) {
            $this->routes[$method][$name]["session"] = $session;
        }
        if ($noStore) {
            $this->routes[$method][$name]["no_store"] = true;
        }
        $this->current = [$method, $name];

        return $this;
    }

    /**
     * Turns the action array list into an associative array
     *
     * @param array $action
     * @return array
     */
    private function bindActionProperties(array $action): array
    {
        return [
            "class" => $action[0],
            "function" => $action[1] ?? null, // null for single action controllers
        ];
    }

    /**
     * Assigns a name to the current route (prefixed by the groups' 'as').
     *
     * @param string $name  the string to be used to name the route
     * @return Route
     */
    public function name(string $name): Route
    {
        if ($this->current === null) {
            return $this;
        }

        $prefix = implode('', array_map(static fn (array $g): string => (string) ($g['as'] ?? ''), $this->groupStack));
        $name = $prefix . $name;

        [$method, $currentName] = $this->current;
        if ($currentName !== $name) {
            $details = $this->routes[$method][$currentName];
            unset($this->routes[$method][$currentName]);
            $this->routes[$method][$name] = $details;
            $this->current = [$method, $name];
        }

        return $this;
    }

    /**
     * Adds legacy middlewares to the current route.
     *
     * These are short class names under App\Middlewares that the app's base
     * Controller runs in its constructor. For middlewares run by the
     * framework itself (with short-circuit support) use middleware().
     *
     * @param array $middlewares
     * @return Route
     */
    public function middlewares(array $middlewares): Route
    {
        if ($this->current !== null) {
            [$method, $name] = $this->current;
            $this->routes[$method][$name]["middlewares"] = $middlewares;
        }

        return $this;
    }

    /**
     * Adds route middlewares (RouteMiddlewareBlueprint specs) to the current route.
     *
     * They run after the group middlewares and before the controller:
     *   ->middleware([VerifyHmac::class, 'throttle:60,60'])
     *
     * @param array<int, mixed>|string|\Closure $middleware one spec or a list of specs
     * @return Route
     */
    public function middleware(array|string|\Closure $middleware): Route
    {
        if ($this->current !== null) {
            [$method, $name] = $this->current;
            $list = is_array($middleware) ? $middleware : [$middleware];
            $this->routes[$method][$name]["pipeline"] = array_merge($this->routes[$method][$name]["pipeline"], $list);
        }

        return $this;
    }

    /**
     * Sets the type of the current route.
     *
     * @param string $type 'spa', 'api' or 'raw'
     * @return Route
     * @throws \InvalidArgumentException on an unknown type
     */
    public function type(string $type): Route
    {
        $this->assertType($type);
        if ($this->current !== null) {
            [$method, $name] = $this->current;
            $this->routes[$method][$name]["type"] = $type;
        }

        return $this;
    }

    /**
     * Marks the current route as an API route: always dispatched to the
     * controller (no X-Requested-With needed), JSON errors.
     *
     * @return Route
     */
    public function api(): Route
    {
        return $this->type('api');
    }

    /**
     * Marks the current route as a raw route: always dispatched to the
     * controller, plain-text errors.
     *
     * @return Route
     */
    public function raw(): Route
    {
        return $this->type('raw');
    }

    /**
     * Sets the session mode of the current route.
     *
     * A read-only route releases the PHP session lock (session_write_close())
     * after routing and before its route middlewares and controller run, so
     * parallel requests of the same user are not serialized. Both can still
     * read $_SESSION, but what they write is discarded unless it goes through
     * app()->sessionManager->write(fn () => ...): middlewares that write the
     * session (rotating CSRF tokens, switching company) need write() or a
     * route that is not read-only. Login (createUserSession()) and logout
     * (terminate()) reopen the session by themselves.
     *
     * @param bool $readOnly true for 'readonly', false for 'write' (overrides a readonly group)
     * @return Route
     */
    public function readOnlySession(bool $readOnly = true): Route
    {
        if ($this->current !== null) {
            [$method, $name] = $this->current;
            $this->routes[$method][$name]["session"] = $readOnly ? 'readonly' : 'write';
        }

        return $this;
    }

    /**
     * Marks the current route's answers as not cacheable (Cache-Control: no-store),
     * for screens that show secrets or personal data: browsers, proxies and the
     * back/forward history must not keep them. Also sent on its error answers.
     *
     * @param bool $noStore false undoes it (e.g. inside a no_store group)
     * @return Route
     */
    public function noStore(bool $noStore = true): Route
    {
        if ($this->current !== null) {
            [$method, $name] = $this->current;
            if ($noStore) {
                $this->routes[$method][$name]["no_store"] = true;
            } else {
                unset($this->routes[$method][$name]["no_store"]);
            }
        }

        return $this;
    }

    /**
     * Gets all the routes or the routes of an specific method type
     *
     * @param ?string|null $method
     * @return array
     */
    public function all(?string $method = null): array
    {
        if(!is_null($method)){
            return $this->routes[strtoupper($method)];
        }
        return $this->routes;
    }

    /**
     * Joins a group prefix and a route path into a normalized path.
     *
     * @param string $prefix e.g. '/webhooks'
     * @param string $path e.g. '/uber'
     * @return string e.g. '/webhooks/uber'
     */
    private static function joinPath(string $prefix, string $path): string
    {
        $segments = array_filter(
            array_merge(explode('/', $prefix), explode('/', $path)),
            static fn (string $s): bool => $s !== ''
        );
        return '/' . implode('/', $segments);
    }

    /**
     * Validates a route type.
     *
     * @param string $type
     * @return void returns normally when the type is valid
     * @throws \InvalidArgumentException on an unknown type
     */
    private function assertType(string $type): void
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException("Unknown route type '{$type}', expected one of: " . implode(', ', self::TYPES));
        }
    }

    /**
     * Validates a session mode.
     *
     * @param mixed $mode
     * @return void returns normally when the mode is valid
     * @throws \InvalidArgumentException on an unknown mode
     */
    private function assertSessionMode(mixed $mode): void
    {
        if (!in_array($mode, self::SESSION_MODES, true)) {
            $given = is_string($mode) ? $mode : get_debug_type($mode);
            throw new \InvalidArgumentException("Unknown session mode '{$given}', expected one of: " . implode(', ', self::SESSION_MODES));
        }
    }
}
