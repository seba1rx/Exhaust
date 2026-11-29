<?php

declare(strict_types=1);

namespace Exhaust\Http\Middleware;

use Exhaust\Contracts\RouteMiddlewareBlueprint;
use Exhaust\Exceptions\ForbiddenHttpException;
use Exhaust\Request\Request;

/**
 * Only lets through requests from the listed IPs or CIDR ranges (IPv4 and IPv6).
 *
 *   new IpAllowlist(['10.0.0.0/8', '203.0.113.7', '2001:db8::/32'])
 *   'ip:10.0.0.0/8,203.0.113.7'
 *
 * Uses REMOTE_ADDR. Behind a reverse proxy make sure the proxy sets it to the
 * real client address (e.g. nginx real_ip module); forwarded headers are not
 * trusted here because any client can forge them.
 */
class IpAllowlist implements RouteMiddlewareBlueprint
{
    /**
     * Allowed IPs / ranges
     * @var array<int, string>
     */
    private array $allowed;

    /**
     * @param string|array<int, string> ...$allowed IPs or CIDR ranges (variadic so 'ip:a,b' works)
     */
    public function __construct(string|array ...$allowed)
    {
        $flat = [];
        array_walk_recursive($allowed, function ($value) use (&$flat): void {
            $flat[] = trim((string) $value);
        });
        $this->allowed = array_values(array_filter($flat));
    }

    /**
     * {@inheritDoc}
     *
     * @throws ForbiddenHttpException 403 when the client IP is not allowed
     */
    public function handle(Request $request, \Closure $next): mixed
    {
        $ip = $request->getRemoteAddress();
        foreach ($this->allowed as $rule) {
            if (self::matches($ip, $rule)) {
                return $next($request);
            }
        }
        throw new ForbiddenHttpException();
    }

    /**
     * Tells whether an IP matches an exact address or a CIDR range.
     *
     * @param string $ip client address
     * @param string $rule address or CIDR (e.g. 192.168.0.0/16)
     * @return bool
     */
    public static function matches(string $ip, string $rule): bool
    {
        $ipBin = @inet_pton($ip);
        if ($ipBin === false) {
            return false;
        }

        if (!str_contains($rule, '/')) {
            $ruleBin = @inet_pton($rule);
            return $ruleBin !== false && $ruleBin === $ipBin;
        }

        [$subnet, $bits] = explode('/', $rule, 2);
        $subnetBin = @inet_pton($subnet);
        if ($subnetBin === false || strlen($subnetBin) !== strlen($ipBin) || !ctype_digit($bits)) {
            return false;
        }

        $bits = (int) $bits;
        if ($bits > strlen($ipBin) * 8) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);
        if (substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }

        $remaining = $bits % 8;
        if ($remaining === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remaining)) & 0xFF;
        return (ord($ipBin[$fullBytes]) & $mask) === (ord($subnetBin[$fullBytes]) & $mask);
    }
}
