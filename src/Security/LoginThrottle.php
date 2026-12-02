<?php

declare(strict_types=1);

namespace Exhaust\Security;

use Exhaust\Cache\Cache;
use Exhaust\Contracts\CacheBlueprint;
use Exhaust\Http\ClientIp;

/**
 * Limits failed logins per identifier + client IP, safe under concurrency.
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
 * cache (one host); with several hosts use a shared CacheBlueprint (database, Redis).
 */
final class LoginThrottle
{
    /**
     * @param int $maxAttempts failed attempts allowed per window
     * @param int $decaySeconds window length (the block lasts until it ends)
     * @param int|null $maxPerIp failed attempts per IP alone, across identifiers; null disables it (NAT, Docker)
     * @param string $scope separates independent limits (login, password change...)
     * @param CacheBlueprint|null $store defaults to Cache::store()
     */
    public function __construct(
        private readonly int $maxAttempts = 5,
        private readonly int $decaySeconds = 900,
        private readonly ?int $maxPerIp = null,
        private readonly string $scope = 'login',
        private readonly ?CacheBlueprint $store = null,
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
        $store = $this->store ?? Cache::store();
        $keys = [$this->key($identifier, $ip)];
        if ($this->maxPerIp !== null) {
            $keys[] = $this->ipKey($ip);
        }
        $limits = [$this->maxAttempts, $this->maxPerIp];

        $counted = [];
        foreach ($keys as $i => $key) {
            if ($store->increment($key, 1, $this->decaySeconds) > (int) $limits[$i]) {
                // blocked: undo every count of this attempt so a block never extends itself
                $store->increment($key, -1);
                foreach ($counted as $done) {
                    $store->increment($done, -1);
                }
                return null;
            }
            $counted[] = $key;
        }
        return new LoginAttempt($store, $keys[0]);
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
        $store = $this->store ?? Cache::store();
        $keys = [$this->key($identifier, $ip) => $this->maxAttempts];
        if ($this->maxPerIp !== null) {
            $keys[$this->ipKey($ip)] = $this->maxPerIp;
        }
        $wait = 0;
        foreach ($keys as $key => $limit) {
            if ((int) $store->get($key, 0) >= $limit) {
                $wait = max($wait, (int) ($store->ttl($key) ?? $this->decaySeconds));
            }
        }
        return $wait;
    }

    /**
     * Clears the attempts of an identifier + IP (e.g. an admin unblocking a user).
     *
     * @param string $identifier
     * @param string $ip
     * @return void that pair starts from zero
     */
    public function clear(string $identifier, string $ip): void
    {
        ($this->store ?? Cache::store())->delete($this->key($identifier, $ip));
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
        return 'throttle:' . $this->scope . ':' . hash('sha256', mb_strtolower(trim($identifier)) . '|' . ClientIp::bucket($ip));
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
