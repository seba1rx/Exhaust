<?php

declare(strict_types=1);

namespace Exhaust\Http\Middleware;

use Exhaust\Contracts\RouteMiddlewareBlueprint;
use Exhaust\Exceptions\UnauthorizedHttpException;
use Exhaust\Request\Request;
use Exhaust\Security\CredentialVersion;

/**
 * Logs out a session whose user changed (or had reset) the password elsewhere.
 *
 *   new RequireCredentialVersion(fn (int|string $userId) => Usuario::find($userId)?->clave_version)
 *   new RequireCredentialVersion('App\Models\User::currentCredentialVersion')  // public static method
 *   new RequireCredentialVersion(App\Auth\CredentialVersionOf::class)           // invocable class
 *
 * The string forms also work in a route spec, through the 'credentials' alias:
 *
 *   ->middleware('credentials:App\Models\User::currentCredentialVersion')
 *
 * The resolver returns the user's current version, or null when the user no
 * longer exists (also logged out). Guests pass untouched.
 */
class RequireCredentialVersion implements RouteMiddlewareBlueprint
{
    /**
     * The resolver of the user's current version
     * @var \Closure(int|string): (int|null)
     */
    private readonly \Closure $currentVersion;

    /**
     * @param \Closure(int|string): (int|null)|string $currentVersion a closure, a 'Class::staticMethod'
     *        string or the name of an invocable class (built without constructor arguments)
     * @throws \InvalidArgumentException when the string names no public static method nor invocable class
     */
    public function __construct(\Closure|string $currentVersion)
    {
        $this->currentVersion = $currentVersion instanceof \Closure
            ? $currentVersion
            : self::resolverFromString($currentVersion);
    }

    /**
     * Turns 'Class::staticMethod' or an invocable class name into a closure.
     *
     * @param string $resolver
     * @return \Closure(int|string): (int|null)
     * @throws \InvalidArgumentException when the string is not usable
     */
    private static function resolverFromString(string $resolver): \Closure
    {
        if (str_contains($resolver, '::')) {
            [$class, $method] = explode('::', $resolver, 2);
            if (class_exists($class) && method_exists($class, $method)) {
                $reflection = new \ReflectionMethod($class, $method);
                if ($reflection->isStatic() && $reflection->isPublic()) {
                    return $reflection->getClosure();
                }
            }
            throw new \InvalidArgumentException("The credential version resolver '{$resolver}' is not a public static method");
        }

        if ($resolver !== '' && class_exists($resolver) && method_exists($resolver, '__invoke')) {
            $class = new \ReflectionClass($resolver);
            // built without arguments: abstract classes and required constructor parameters can not be
            if ($class->isInstantiable() && ($class->getConstructor()?->getNumberOfRequiredParameters() ?? 0) === 0) {
                return \Closure::fromCallable($class->newInstance());
            }
        }
        throw new \InvalidArgumentException("The credential version resolver '{$resolver}' is not an invocable class nor a 'Class::staticMethod' string");
    }

    /**
     * {@inheritDoc}
     *
     * @throws UnauthorizedHttpException 401 after ending the outdated session
     */
    public function handle(Request $request, \Closure $next): mixed
    {
        $userId = $_SESSION['sessionadmin']['id_user'] ?? null;
        if (empty($_SESSION['sessionadmin']['isUser']) || $userId === null) {
            return $next($request);
        }

        $current = ($this->currentVersion)($userId);
        if ($current !== null && CredentialVersion::matches((int) $current)) {
            return $next($request);
        }

        if (function_exists('app') && app()->sessionManager !== null) {
            app()->sessionManager->terminate();
        }
        throw new UnauthorizedHttpException(null, 'The session ended because the credentials changed. Log in again');
    }
}
