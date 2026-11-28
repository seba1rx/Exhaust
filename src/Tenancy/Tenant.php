<?php

declare(strict_types=1);

namespace Exhaust\Tenancy;

/**
 * The tenant (company/empresa) the current request or job works for.
 *
 * Set once per request (e.g. by the ResolveTenant middleware) and read by the
 * BelongsToTenant global scope, queued jobs and the logger context.
 *
 *   Tenant::set(42);
 *   Tenant::id();                       // 42
 *   Tenant::run(7, fn () => Order::count()); // temporarily act as tenant 7
 */
final class Tenant
{
    /**
     * Current tenant id, null when none is set
     * @var int|string|null
     */
    private static int|string|null $id = null;

    /**
     * Sets the current tenant.
     *
     * @param int|string|null $id null to clear it
     * @return void every tenant-aware component uses this id from now on
     */
    public static function set(int|string|null $id): void
    {
        self::$id = $id;
    }

    /**
     * Returns the current tenant id.
     *
     * @return int|string|null
     */
    public static function id(): int|string|null
    {
        return self::$id;
    }

    /**
     * Tells whether a tenant is set.
     *
     * @return bool
     */
    public static function has(): bool
    {
        return self::$id !== null;
    }

    /**
     * Returns the current tenant id or fails.
     *
     * @return int|string
     * @throws TenantNotResolvedException when no tenant is set
     */
    public static function require(): int|string
    {
        if (self::$id === null) {
            throw new TenantNotResolvedException('No tenant is set for this request/job');
        }
        return self::$id;
    }

    /**
     * Clears the current tenant.
     *
     * @return void no tenant is set afterwards
     */
    public static function clear(): void
    {
        self::$id = null;
    }

    /**
     * Runs a callback as another tenant and restores the previous one afterwards.
     *
     * @template T
     * @param int|string|null $id tenant to act as (null = no tenant)
     * @param callable(): T $callback
     * @return T the callback result
     */
    public static function run(int|string|null $id, callable $callback): mixed
    {
        $previous = self::$id;
        self::$id = $id;
        try {
            return $callback();
        } finally {
            self::$id = $previous;
        }
    }
}
