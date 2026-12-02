<?php

declare(strict_types=1);

namespace Exhaust\Http;

use Exhaust\Http\Middleware\IpAllowlist;
use Exhaust\Request\Request;

/**
 * The address of the client, safe to use for rate limits and audits.
 *
 * X-Forwarded-For is set by the client and can say anything: it is only read when
 * REMOTE_ADDR is one of YOUR proxies (request.trusted_proxies, IPs or CIDR). Then the
 * right-most address that is not a trusted proxy is the client.
 *
 *   'request' => ['trusted_proxies' => ['10.0.0.0/8', '172.16.0.0/12']]   // the load balancer
 *   ClientIp::of($request);                                               // "203.0.113.7"
 *
 * Behind NAT or Docker every client may share one address: a limit by IP alone
 * should be optional there.
 */
final class ClientIp
{
    /**
     * Returns the client address.
     *
     * @param Request $request
     * @param array<int, string>|null $trustedProxies IPs or CIDR ranges; null reads request.trusted_proxies
     * @return string normalized address (IPv4-mapped IPv6 becomes IPv4), '' when unknown
     */
    public static function of(Request $request, ?array $trustedProxies = null): string
    {
        $trustedProxies ??= self::configuredProxies();
        $ip = self::normalize($request->getRemoteAddress());
        if ($ip === '' || !self::isTrusted($ip, $trustedProxies)) {
            return $ip;
        }

        $forwarded = array_reverse(array_map('trim', explode(',', (string) $request->header('x-forwarded-for', ''))));
        foreach ($forwarded as $hop) {
            $hop = self::normalize($hop);
            if ($hop === '') {
                // a malformed entry: stop, everything left of it is client-controlled
                return $ip;
            }
            if (!self::isTrusted($hop, $trustedProxies)) {
                return $hop;
            }
            $ip = $hop;
        }
        return $ip;
    }

    /**
     * Returns a rate-limit bucket for an address: IPv6 is grouped by /64 (one
     * subscriber usually owns a whole /64), IPv4 is kept as is.
     *
     * @param string $ip
     * @return string
     */
    public static function bucket(string $ip): string
    {
        $ip = self::normalize($ip);
        if (!str_contains($ip, ':')) {
            return $ip;
        }
        $binary = (string) inet_pton($ip);
        return (string) inet_ntop(substr($binary, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    /**
     * Validates and normalizes an address.
     *
     * @param string $ip
     * @return string '' when it is not an IP
     */
    public static function normalize(string $ip): string
    {
        $ip = trim($ip, " \t[]");
        $binary = @inet_pton($ip);
        if ($binary === false) {
            return '';
        }
        // ::ffff:203.0.113.7 is the same client as 203.0.113.7
        if (strlen($binary) === 16 && str_starts_with($binary, str_repeat("\0", 10) . "\xff\xff")) {
            return (string) inet_ntop(substr($binary, 12));
        }
        return (string) inet_ntop($binary);
    }

    /**
     * Tells whether an address belongs to a trusted proxy.
     *
     * @param string $ip
     * @param array<int, string> $proxies
     * @return bool
     */
    private static function isTrusted(string $ip, array $proxies): bool
    {
        foreach ($proxies as $proxy) {
            if (IpAllowlist::matches($ip, (string) $proxy)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Reads request.trusted_proxies from the configuration.
     *
     * @return array<int, string>
     */
    private static function configuredProxies(): array
    {
        $proxies = config('request.trusted_proxies', []);
        return is_array($proxies) ? array_values(array_filter($proxies, 'is_string')) : [];
    }
}
