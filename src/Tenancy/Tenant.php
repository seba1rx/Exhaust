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
     * Nesting depth of withoutIsolation() calls
     * @var int
     */
    private static int $suspended = 0;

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
        self::$suspended = 0;
    }

    /**
     * Runs a callback as another tenant and restores the previous one afterwards.
     *
     * The callback runs isolated even inside withoutIsolation(): acting as a tenant (a
     * job, a per-tenant loop) never inherits a bypass.
     *
     * @template T
     * @param int|string|null $id tenant to act as (null = no tenant)
     * @param callable(): T $callback
     * @return T the callback result
     */
    public static function run(int|string|null $id, callable $callback): mixed
    {
        $previous = self::$id;
        $suspended = self::$suspended;
        self::$id = $id;
        self::$suspended = 0;
        try {
            return $callback();
        } finally {
            self::$id = $previous;
            self::$suspended = $suspended;
        }
    }

    /**
     * Runs a callback with tenant isolation suspended: scopes and write guards do not apply.
     *
     * For deliberate cross-tenant work (provisioning, maintenance commands, reports). The
     * reason is mandatory so every bypass can be found and audited.
     *
     *   Tenant::withoutIsolation(fn () => Company::query()->count(), 'admin dashboard totals');
     *
     * @template T
     * @param callable(): T $callback
     * @param string $reason why isolation is suspended
     * @return T the callback result
     * @throws \InvalidArgumentException when the reason is empty
     */
    public static function withoutIsolation(callable $callback, string $reason): mixed
    {
        if (trim($reason) === '') {
            throw new \InvalidArgumentException('Tenant::withoutIsolation() needs a reason');
        }
        self::$suspended++;
        try {
            return $callback();
        } finally {
            self::$suspended--;
        }
    }

    /**
     * Tells whether isolation is suspended (inside withoutIsolation()).
     *
     * @return bool
     */
    public static function isolationSuspended(): bool
    {
        return self::$suspended > 0;
    }

    /**
     * Tells whether a stored tenant value is the given tenant, strictly.
     *
     * Integers match integers and digit-only strings ("7"); string tenants match the same
     * string. Floats, "7.9", Expressions and other types never match: MySQL would round or
     * cast them and could write another tenant.
     *
     * @param mixed $value value of the tenant column
     * @param int|string $tenant
     * @return bool
     */
    public static function same(mixed $value, int|string $tenant): bool
    {
        if (is_int($tenant)) {
            return is_int($value)
                ? $value === $tenant
                : is_string($value) && preg_match('/^[0-9]+$/', $value) === 1 && (int) $value === $tenant;
        }
        return is_string($value) ? $value === $tenant : is_int($value) && (string) $value === $tenant;
    }
}
