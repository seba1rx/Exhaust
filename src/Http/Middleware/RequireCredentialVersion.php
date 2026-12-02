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
 *
 * The resolver returns the user's current version, or null when the user no
 * longer exists (also logged out). Guests pass untouched.
 */
class RequireCredentialVersion implements RouteMiddlewareBlueprint
{
    /**
     * @param \Closure(int|string): (int|null) $currentVersion
     */
    public function __construct(private readonly \Closure $currentVersion)
    {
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
