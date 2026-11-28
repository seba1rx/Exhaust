<?php

declare(strict_types=1);

namespace Exhaust\Contracts;

/**
 * Minimal key/value cache used by the framework (rate limiting, OAuth tokens,
 * scheduler locks, idempotency in memory).
 *
 * TTLs are in seconds; 0 or null means "no expiry".
 */
interface CacheBlueprint
{
    /**
     * Returns a stored value.
     *
     * @param string $key
     * @param mixed $default value returned when the key is missing or expired
     * @return mixed
     */
    public function get(string $key, mixed $default = null): mixed;

    /**
     * Stores a value, replacing any previous one.
     *
     * @param string $key
     * @param mixed $value any serializable value
     * @param int|null $ttl seconds until expiry, null for none
     * @return bool true on success
     */
    public function set(string $key, mixed $value, ?int $ttl = null): bool;

    /**
     * Stores a value only if the key does not exist yet (atomic).
     *
     * @param string $key
     * @param mixed $value
     * @param int|null $ttl seconds until expiry, null for none
     * @return bool true when stored, false when the key already existed
     */
    public function add(string $key, mixed $value, ?int $ttl = null): bool;

    /**
     * Tells whether a key exists and has not expired.
     *
     * @param string $key
     * @return bool
     */
    public function has(string $key): bool;

    /**
     * Removes a key.
     *
     * @param string $key
     * @return bool true when something was removed
     */
    public function delete(string $key): bool;

    /**
     * Atomically increments an integer counter, creating it when missing.
     *
     * @param string $key
     * @param int $by amount to add
     * @param int|null $ttl expiry applied only when the counter is created
     * @return int the new value
     */
    public function increment(string $key, int $by = 1, ?int $ttl = null): int;

    /**
     * Returns the remaining seconds before a key expires.
     *
     * @param string $key
     * @return int|null null when the key is missing or has no expiry
     */
    public function ttl(string $key): ?int;
}
