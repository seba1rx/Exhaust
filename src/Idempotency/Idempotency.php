<?php

declare(strict_types=1);

namespace Exhaust\Idempotency;

use Exhaust\Cache\Cache;
use Exhaust\Contracts\IdempotencyBlueprint;
use Exhaust\Request\Request;
use Exhaust\Tenancy\Tenant;

/**
 * Holds the default idempotency store and offers a run-once helper.
 *
 *   Idempotency::use(new DatabaseIdempotencyStore());   // at bootstrap, for multi-host setups
 *
 *   $ran = Idempotency::once('uber:' . $eventId, fn () => $this->importOrder($data));
 */
final class Idempotency
{
    /** Default time a key is remembered: 7 days */
    public const DEFAULT_TTL = 604800;

    /**
     * The default store, created on first use
     * @var IdempotencyBlueprint|null
     */
    private static ?IdempotencyBlueprint $store = null;

    /**
     * Returns the default store (a cache-backed one unless replaced).
     *
     * @return IdempotencyBlueprint
     */
    public static function store(): IdempotencyBlueprint
    {
        return self::$store ??= new CacheIdempotencyStore(Cache::store());
    }

    /**
     * Replaces the default store.
     *
     * @param IdempotencyBlueprint|null $store null to go back to the cache-backed default
     * @return void every idempotency check uses this store from now on
     */
    public static function use(?IdempotencyBlueprint $store): void
    {
        self::$store = $store;
    }

    /**
     * The store key of a client's key on a route: separate for each route and each tenant, and never
     * longer than the database column (long ones are hashed).
     *
     * @param Request $request with its matched route
     * @param string $key the key the client sent
     * @return string
     */
    public static function scope(Request $request, string $key): string
    {
        $scoped = ($request->route['name'] ?? $request->uri->path) . ':' . $key;
        if (Tenant::has()) {
            $scoped = 'tenant:' . Tenant::id() . ':' . $scoped;
        }

        return strlen($scoped) <= 191 ? $scoped : 'sha256:' . hash('sha256', $scoped);
    }

    /**
     * Runs a callback only if its key was never claimed. If the callback
     * throws, the key is released so a retry can run it again.
     *
     * @param string $key
     * @param callable(): mixed $callback
     * @param int $ttl seconds the key is remembered
     * @return bool true when the callback ran, false when it was a duplicate
     * @throws \Throwable whatever the callback throws
     */
    public static function once(string $key, callable $callback, int $ttl = self::DEFAULT_TTL): bool
    {
        $store = self::store();
        if (!$store->claim($key, $ttl)) {
            return false;
        }
        try {
            $callback();
        } catch (\Throwable $e) {
            $store->release($key);
            throw $e;
        }
        return true;
    }
}
