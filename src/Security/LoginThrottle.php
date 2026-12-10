<?php

declare(strict_types=1);

namespace Exhaust\Security;

use Exhaust\Cache\Cache;
use Exhaust\Contracts\CacheBlueprint;
use Exhaust\Http\ClientIp;

/**
 * Limits failed logins per identifier + client IP, safe under concurrency.
 * Optional limits cap each IP alone and each identifier alone (an attack spread
 * over many addresses). The latter lets anyone block a user by failing on
 * purpose: set it well above $maxAttempts and offer clearIdentifier() to admins.
 *
 * The attempt is counted BEFORE checking the password: N simultaneous requests
 * with the same identifier let at most $maxAttempts verify a password (counting
 * after the check lets all of them through). A blocked identifier is not checked
 * at all, not even with the right password, and does not extend its own block.
 *
 *   $attempt = $throttle->attempt($username, ClientIp::of($request));
 *   if ($attempt === null) { ... "too many attempts, try again in {$throttle->retryAfter(...)} s" ... }
 *   if (!Password::verify($password, $user?->password_hash)) { return $failed; }   // the attempt stays counted
 *   $attempt->succeeded();                                                       // clears this identifier + IP
 *
 * Only hashes of the identifier and address are stored. The default store is the
 * cache (one host); with several hosts use a shared store (Cache\DatabaseCache, Redis).
 */
final class LoginThrottle
{
    /**
     * @param int $maxAttempts failed attempts allowed per window
     * @param int $decaySeconds window length (the block lasts until it ends)
     * @param int|null $maxPerIp failed attempts per IP alone, across identifiers; null disables it (NAT, Docker)
     * @param string $scope separates independent limits (login, password change...)
     * @param CacheBlueprint|null $store defaults to Cache::store()
     * @param int|null $maxPerIdentifier failed attempts per identifier alone, across IPs; null disables it
     */
    public function __construct(
        private readonly int $maxAttempts = 5,
        private readonly int $decaySeconds = 900,
        private readonly ?int $maxPerIp = null,
        private readonly string $scope = 'login',
        private readonly ?CacheBlueprint $store = null,
        private readonly ?int $maxPerIdentifier = null,
    ) {
    }

    /**
     * Counts an attempt and tells whether the password may be checked.
     *
     * @param string $identifier username or email, as typed (it is normalized)
     * @param string $ip client address (ClientIp::of())
     * @return LoginAttempt|null null when blocked: do not check the password
     */
    public function attempt(string $identifier, string $ip): ?LoginAttempt
    {
        $store = $this->store();
        $counted = [];
        foreach ($this->limits($identifier, $ip) as $key => $limit) {
            if ($store->increment($key, 1, $this->decaySeconds) > $limit) {
                // blocked: undo every count of this attempt so a block never extends itself
                $store->increment($key, -1);
                foreach ($counted as $done) {
                    $store->increment($done, -1);
                }
                return null;
            }
            $counted[] = $key;
        }
        $shared = $this->maxPerIdentifier === null ? null : $this->identifierKey($identifier);
        return new LoginAttempt($store, $counted[0], $shared, $this->decaySeconds);
    }

    /**
     * Seconds until an identifier + IP may try again.
     *
     * @param string $identifier
     * @param string $ip
     * @return int 0 when not blocked
     */
    public function retryAfter(string $identifier, string $ip): int
    {
        $store = $this->store();
        $wait = 0;
        foreach ($this->limits($identifier, $ip) as $key => $limit) {
            if ((int) $store->get($key, 0) >= $limit) {
                $wait = max($wait, (int) ($store->ttl($key) ?? $this->decaySeconds));
            }
        }
        return $wait;
    }

    /**
     * Clears the attempts of one identifier + IP.
     *
     * @param string $identifier
     * @param string $ip
     * @return void that pair starts from zero
     */
    public function clear(string $identifier, string $ip): void
    {
        $this->store()->delete($this->key($identifier, $ip));
    }

    /**
     * Unblocks an identifier from every IP, e.g. an admin unblocking a user whose addresses
     * are unknown. A block of an IP alone ($maxPerIp) stays.
     *
     * @param string $identifier
     * @return void the identifier starts from zero everywhere
     */
    public function clearIdentifier(string $identifier): void
    {
        $store = $this->store();
        // a cache can not list the identifier + IP keys: a new generation leaves them all behind
        $store->increment($this->generationKey($identifier), 1);
        $store->delete($this->identifierKey($identifier));
    }

    /**
     * The counters an attempt goes through, with their limits. The identifier + IP one is first.
     *
     * @param string $identifier
     * @param string $ip
     * @return array<string, int> cache key => limit
     */
    private function limits(string $identifier, string $ip): array
    {
        $limits = [$this->key($identifier, $ip) => $this->maxAttempts];
        if ($this->maxPerIp !== null) {
            $limits[$this->ipKey($ip)] = $this->maxPerIp;
        }
        if ($this->maxPerIdentifier !== null) {
            $limits[$this->identifierKey($identifier)] = $this->maxPerIdentifier;
        }
        return $limits;
    }

    /**
     * @return CacheBlueprint where the counters live
     */
    private function store(): CacheBlueprint
    {
        return $this->store ?? Cache::store();
    }

    /**
     * Cache key of an identifier + IP, hashed so neither is stored in clear.
     *
     * @param string $identifier
     * @param string $ip
     * @return string
     */
    private function key(string $identifier, string $ip): string
    {
        $generation = (int) $this->store()->get($this->generationKey($identifier), 0);
        return 'throttle:' . $this->scope . ':' . hash('sha256', self::normalize($identifier) . '|' . ClientIp::bucket($ip))
            . ($generation > 0 ? ':' . $generation : '');
    }

    /**
     * Cache key of an identifier alone.
     *
     * @param string $identifier
     * @return string
     */
    private function identifierKey(string $identifier): string
    {
        return 'throttle:' . $this->scope . ':id:' . hash('sha256', self::normalize($identifier));
    }

    /**
     * Cache key of how many times an identifier was cleared. It never expires.
     *
     * @param string $identifier
     * @return string
     */
    private function generationKey(string $identifier): string
    {
        return 'throttle:' . $this->scope . ':gen:' . hash('sha256', self::normalize($identifier));
    }

    /**
     * @param string $identifier as typed
     * @return string the same identifier whatever its case or surrounding spaces
     */
    private static function normalize(string $identifier): string
    {
        return mb_strtolower(trim($identifier));
    }

    /**
     * Cache key of an IP alone.
     *
     * @param string $ip
     * @return string
     */
    private function ipKey(string $ip): string
    {
        return 'throttle:' . $this->scope . ':ip:' . hash('sha256', ClientIp::bucket($ip));
    }
}
