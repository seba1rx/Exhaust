<?php

// No strict_types on purpose: "Class:arg1,arg2" middleware specs pass string
// arguments to constructors, and coercive mode lets "60" reach an int parameter.

namespace Exhaust\Http;

use Exhaust\Contracts\RouteMiddlewareBlueprint;
use Exhaust\Http\Middleware\ApiToken;
use Exhaust\Http\Middleware\HmacSignature;
use Exhaust\Http\Middleware\Idempotent;
use Exhaust\Http\Middleware\IdempotentReplay;
use Exhaust\Http\Middleware\IpAllowlist;
use Exhaust\Http\Middleware\RateLimit;
use Exhaust\Http\Middleware\RequireCredentialVersion;
use Exhaust\Http\Middleware\VerifyCsrfToken;
use Exhaust\Request\Request;

/**
 * Runs a list of route middlewares around a final handler (the controller).
 *
 * Each middleware spec can be:
 *  - a class name implementing RouteMiddlewareBlueprint: VerifyHmac::class
 *  - a class name or alias with constructor arguments: 'throttle:60,1'
 *  - an instance: new HmacSignature(secret: fn (Request $r) => ...)
 *  - a closure: fn (Request $request, \Closure $next) => $next($request)
 */
final class Pipeline
{
    /** Built-in aliases, restored by resetAliases() */
    private const DEFAULT_ALIASES = [
        'token' => ApiToken::class,
        'hmac' => HmacSignature::class,
        'throttle' => RateLimit::class,
        'ip' => IpAllowlist::class,
        'idempotent' => Idempotent::class,
        'idempotent-replay' => IdempotentReplay::class,
        'csrf' => VerifyCsrfToken::class,
        'credentials' => RequireCredentialVersion::class,
    ];

    /**
     * Short names usable in middleware specs
     * @var array<string, class-string>
     */
    private static array $aliases = self::DEFAULT_ALIASES;

    /**
     * Removes the aliases registered by the app, keeping the built-in ones (tests).
     *
     * @return void only the built-in aliases remain
     */
    public static function resetAliases(): void
    {
        self::$aliases = self::DEFAULT_ALIASES;
    }

    /**
     * Registers a short name for a middleware class.
     *
     * @param string $alias e.g. 'tenant'
     * @param class-string $class a RouteMiddlewareBlueprint implementation
     * @return void the alias becomes usable in every route spec
     */
    public static function alias(string $alias, string $class): void
    {
        self::$aliases[$alias] = $class;
    }

    /**
     * Returns the registered aliases (read-only copy).
     *
     * @return array<string, class-string> alias => class
     */
    public static function aliases(): array
    {
        return self::$aliases;
    }

    /**
     * Sends the request through the middlewares and then to the handler.
     *
     * @param Request $request
     * @param array<int, mixed> $middlewares middleware specs, outermost first
     * @param \Closure(Request): mixed $handler the final step (controller call)
     * @return mixed whatever the handler or a short-circuiting middleware returned
     * @throws \InvalidArgumentException when a spec can not be resolved
     */
    public static function run(Request $request, array $middlewares, \Closure $handler): mixed
    {
        $next = $handler;
        foreach (array_reverse($middlewares) as $spec) {
            $middleware = self::resolve($spec);
            $inner = $next;
            $next = static fn (Request $req): mixed => $middleware instanceof \Closure
                ? $middleware($req, $inner)
                : $middleware->handle($req, $inner);
        }
        return $next($request);
    }

    /**
     * Turns a spec into a middleware instance or closure.
     *
     * @param mixed $spec
     * @return RouteMiddlewareBlueprint|\Closure
     * @throws \InvalidArgumentException when the spec is not a valid middleware
     */
    public static function resolve(mixed $spec): RouteMiddlewareBlueprint|\Closure
    {
        if ($spec instanceof RouteMiddlewareBlueprint || $spec instanceof \Closure) {
            return $spec;
        }

        if (!is_string($spec) || $spec === '') {
            throw new \InvalidArgumentException('Invalid route middleware: ' . get_debug_type($spec));
        }

        [$name, $argString] = array_pad(explode(':', $spec, 2), 2, null);
        $class = self::$aliases[$name] ?? $name;

        if (!class_exists($class)) {
            throw new \InvalidArgumentException("Route middleware '{$name}' does not exist");
        }

        $args = $argString === null || $argString === '' ? [] : explode(',', $argString);
        $instance = new $class(...$args);

        if (!$instance instanceof RouteMiddlewareBlueprint) {
            throw new \InvalidArgumentException("Route middleware '{$class}' must implement " . RouteMiddlewareBlueprint::class);
        }

        return $instance;
    }
}
