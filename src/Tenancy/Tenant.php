<?php

declare(strict_types=1);

namespace Exhaust\Tenancy;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Query\Builder;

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
     * Callbacks told when the current tenant changes
     * @var list<\Closure>
     */
    private static array $listeners = [];

    /**
     * A listener failed, so what the listeners hold may not match $id: tell them again on the
     * next call, even if the tenant does not change
     * @var bool
     */
    private static bool $outOfStep = false;

    /**
     * Nesting depth of withoutIsolation() calls
     * @var int
     */
    private static int $suspended = 0;

    /** @var (\Closure(): (int|string|null))|null source of the tenant while none is set */
    private static ?\Closure $resolver = null;

    /** @var bool true while set() or run() decide the tenant, even if they decided "none" */
    private static bool $explicit = false;

    /** @var bool true while the resolver runs, so a query inside it does not call it again */
    private static bool $resolving = false;

    /**
     * Sets the current tenant.
     *
     * @param int|string|null $id null to clear it
     * @return void every tenant-aware component uses this id from now on
     */
    public static function set(int|string|null $id): void
    {
        self::switchTo($id, $id !== null, revertOnFailure: true);
    }

    /**
     * Returns the current tenant id.
     *
     * @return int|string|null
     */
    public static function id(): int|string|null
    {
        if (self::$explicit || self::$resolver === null || self::$resolving) {
            return self::$id;
        }
        self::$resolving = true;
        try {
            $id = (self::$resolver)();
        } finally {
            self::$resolving = false;
        }
        return $id === '' ? null : $id;
    }

    /**
     * Tells whether a tenant is set.
     *
     * @return bool
     */
    public static function has(): bool
    {
        return self::id() !== null;
    }

    /**
     * Returns the current tenant id or fails.
     *
     * @return int|string
     * @throws TenantNotResolvedException when no tenant is set
     */
    public static function require(): int|string
    {
        $id = self::id();
        if ($id === null) {
            throw new TenantNotResolvedException('No tenant is set for this request/job');
        }
        return $id;
    }

    /**
     * Clears the current tenant.
     *
     * @return void no tenant is set afterwards
     */
    public static function clear(): void
    {
        self::$suspended = 0;
        self::switchTo(null, false, revertOnFailure: false);
    }

    /**
     * Registers a callback for every change of the current tenant: set(), clear() and
     * entering and leaving run(). Use it to keep the database session in step (PostgreSQL
     * row level security: set_config('app.tenant_id', ...)).
     * resync() calls with $new === $previous: apply the value anyway.
     *
     * Every listener is called even when one throws. A throw while a tenant is being entered
     * stops the change (the work does not run); while leaving, the previous tenant stays
     * restored. The error propagates and the next set(), clear() or run() tells the listeners
     * again, even if the tenant is the same.
     *
     * @param callable(int|string|null, int|string|null): void $listener receives (new, previous)
     * @return void the listener stays until forgetListeners()
     */
    public static function onChange(callable $listener): void
    {
        self::$listeners[] = \Closure::fromCallable($listener);
    }

    /**
     * Tells every onChange() listener the current tenant again. For code that lost what a listener
     * had set outside PHP: PostgreSQL reverts set_config() on rollback, and a new database session
     * starts without it. The queue worker does it after cleaning up a job.
     *
     * @return void the listeners were told
     * @throws \Throwable what a listener threw; the next set(), clear() or run() tells them again
     */
    public static function resync(): void
    {
        $failure = self::tell(self::$id, self::$id);
        self::$outOfStep = $failure !== null;
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Removes the callbacks of onChange() (tests).
     *
     * @return void no listener remains
     */
    public static function forgetListeners(): void
    {
        self::$listeners = [];
        self::$outOfStep = false;
    }

    /**
     * Registers where the tenant comes from when set() and run() did not decide one, typically
     * the logged-in user: it is asked on every use, so it follows a login or logout in the
     * same request. Keep it cheap, but key any cache by the logged-in user: a plain static cache
     * keeps the previous company in a long-running process. Queries it needs on tenant models go
     * inside withoutIsolation(). run(null) still means "no tenant"; set(null) and clear()
     * give the decision back to the resolver. onChange() listeners are not told about
     * tenants that come from the resolver.
     *
     * @param (callable(): (int|string|null))|null $resolver null removes it
     * @return void replaces the resolver
     */
    public static function resolveUsing(?callable $resolver): void
    {
        self::$resolver = $resolver === null ? null : \Closure::fromCallable($resolver);
    }

    /**
     * Query builder of a table with the tenant column, already filtered by the current tenant,
     * for code that does not go through a model. Writes are guarded like a tenant model's.
     * Not covered: other tables joined or used in subqueries, unions, and an OR written inside
     * whereRaw().
     *
     * @param string $table table name, "name as alias" allowed
     * @param string|null $connection Capsule connection name; null is the default one
     * @param string|null $column tenant column; null is TenantScope::$defaultColumn
     * @return \Illuminate\Database\Query\Builder
     * @throws TenantNotResolvedException without a tenant, unless isolation is suspended
     */
    public static function table(string $table, ?string $connection = null, ?string $column = null): Builder
    {
        $db = Capsule::connection($connection);
        $query = new TenantTableBuilder($db, $db->getQueryGrammar(), $db->getPostProcessor(), $column ?? TenantScope::$defaultColumn);
        $query->from($table);
        if (!self::isolationSuspended()) {
            $query->restrictTo(self::require());
        }
        return $query;
    }
    /**
     * Changes the current tenant and tells the listeners.
     *
     * @param int|string|null $id
     * @param bool $revertOnFailure go back to the previous tenant when a listener throws
     * @return void $id is current (or the previous one, after a failure with revert)
     * @throws \Throwable what a listener threw
     */
    private static function switchTo(int|string|null $id, bool $explicit, bool $revertOnFailure): void
    {
        $previous = self::$id;
        $wasExplicit = self::$explicit;
        // before the early return and before telling: listeners read id()
        self::$explicit = $explicit;
        if ($id === $previous && !self::$outOfStep) {
            return;
        }
        self::$id = $id;
        // cleared before telling: a listener that sets the same tenant again must not recurse
        self::$outOfStep = false;
        $failure = self::tell($id, $previous);
        if ($failure === null) {
            return;
        }
        self::$outOfStep = true;
        if ($revertOnFailure) {
            self::$id = $previous;
            self::$explicit = $wasExplicit;
            // bring back those that did follow the change
            self::tell($previous, $id);
        }
        throw $failure;
    }

    /**
     * Calls every listener.
     *
     * @param int|string|null $new
     * @param int|string|null $previous
     * @return \Throwable|null the first thing a listener threw
     */
    private static function tell(int|string|null $new, int|string|null $previous): ?\Throwable
    {
        $failure = null;
        foreach (self::$listeners as $listener) {
            try {
                $listener($new, $previous);
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }
        return $failure;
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
        $wasExplicit = self::$explicit;
        $suspended = self::$suspended;
        self::switchTo($id, true, revertOnFailure: true);
        self::$suspended = 0;
        try {
            return $callback();
        } finally {
            self::$suspended = $suspended;
            self::switchTo($previous, $wasExplicit, revertOnFailure: false);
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
