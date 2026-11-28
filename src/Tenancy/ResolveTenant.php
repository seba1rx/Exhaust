<?php

declare(strict_types=1);

namespace Exhaust\Tenancy;

use Exhaust\Contracts\RouteMiddlewareBlueprint;
use Exhaust\Exceptions\HttpException;
use Exhaust\Request\Request;

/**
 * Route middleware that sets the current tenant for the request.
 *
 *   new ResolveTenant(fn (Request $r) => ApiClient::find($r->attributes['api_client'])?->empresa_id)
 *   new ResolveTenant(fn (Request $r) => $r->header('X-Empresa-Id'))
 *   new ResolveTenant(fn (Request $r) => Empresa::bySubdomain(explode('.', $r->uri->host)[0])?->id)
 *
 * The tenant is cleared again when the request ends (long-running servers).
 */
class ResolveTenant implements RouteMiddlewareBlueprint
{
    /**
     * @param \Closure(Request): (int|string|null) $resolver
     * @param bool $required answer 403 when no tenant can be resolved
     */
    public function __construct(private readonly \Closure $resolver, private readonly bool $required = true)
    {
    }

    /**
     * {@inheritDoc}
     *
     * @throws HttpException 403 when required and not resolved
     */
    public function handle(Request $request, \Closure $next): mixed
    {
        $tenant = ($this->resolver)($request);
        if (($tenant === null || $tenant === '') && $this->required) {
            throw new HttpException(403, 'Tenant could not be resolved');
        }

        $request->attributes['tenant'] = $tenant;
        return Tenant::run($tenant === '' ? null : $tenant, fn () => $next($request));
    }
}
