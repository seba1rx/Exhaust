<?php

declare(strict_types=1);

namespace Exhaust\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;

/**
 * Eloquent trait for tenant-owned models (tables with a tenant column).
 *
 *   class Order extends Model
 *   {
 *       use BelongsToTenant;
 *       const TENANT_COLUMN = 'empresa_id';   // optional, defaults to TenantScope::$defaultColumn
 *   }
 *
 * - Every query is filtered by the current tenant (TenantScope); without one it throws.
 * - Writes are guarded in the base query builder (TenantQueryBuilder), the single point
 *   every write goes through, so they hold also without model events and for paths that
 *   skip the scope: Model::insert(), toBase(), getQuery(), withoutGlobalScopes(),
 *   forceDelete(), relations. upsert, INSERT ... SELECT and truncate are refused.
 * - Instance writes: new rows get the current tenant (another one throws), the tenant can
 *   not change, and update/delete/increment of a forged instance (exists = true with
 *   another tenant's id) affects 0 rows or throws.
 * - belongsToMany pivots require the owning model to resolve with its scope.
 * - Tenant::withoutIsolation() suspends all of it, explicitly and with a reason.
 *
 * Not covered: reads through toBase()/getQuery()/newQueryWithoutScopes(), raw SQL and
 * DB::table(). For child tables without the tenant column use ScopedViaParent.
 */
trait BelongsToTenant
{
    use ScopesPivotRelations;

    /**
     * Registers the scope and the model events (called by Eloquent on boot).
     *
     * @return void the model is tenant-aware
     */
    public static function bootBelongsToTenant(): void
    {
        // the guards do not need events (see perform*()); the listeners stay for 1.1 apps
        if (Model::getEventDispatcher() === null) {
            Model::setEventDispatcher(new Dispatcher());
        }

        static::addGlobalScope(new TenantScope());

        static::creating(static function (Model $model): void {
            $column = TenantScope::columnFor($model);
            if ($model->getAttribute($column) === null && !Tenant::isolationSuspended()) {
                $model->setAttribute($column, Tenant::require());
            }
        });

        static::updating(static function (Model $model): void {
            $column = TenantScope::columnFor($model);
            if ($model->isDirty($column) && $model->getOriginal($column) !== null) {
                throw new \LogicException(sprintf('The tenant of %s #%s can not be changed', $model::class, (string) $model->getKey()));
            }
        });
    }

    /**
     * Starts a query across every tenant (admin tasks, reports, workers that loop tenants).
     *
     * Reads only: writes through it are refused unless they run inside
     * Tenant::withoutIsolation().
     *
     * @return Builder<static>
     */
    public static function allTenants(): Builder
    {
        return static::query()->withoutGlobalScope(TenantScope::class);
    }

    /**
     * Returns the tenant column of this model.
     *
     * @return string
     */
    public function getTenantColumn(): string
    {
        return TenantScope::columnFor($this);
    }

    /**
     * Returns the guarded base query builder.
     *
     * @return TenantQueryBuilder
     */
    protected function newBaseQueryBuilder()
    {
        $connection = $this->getConnection();
        return new TenantQueryBuilder($connection, $connection->getQueryGrammar(), $connection->getPostProcessor(), TenantScope::columnFor($this));
    }

    /**
     * Adds `tenant_column = current tenant` to the WHERE of instance UPDATE/DELETE, so a
     * forged instance affects 0 rows.
     *
     * @param Builder<static> $query
     * @return Builder<static>
     * @throws TenantNotResolvedException without a tenant
     */
    protected function setKeysForSaveQuery($query)
    {
        $query = parent::setKeysForSaveQuery($query);
        if (!Tenant::isolationSuspended()) {
            $query->where($this->qualifyColumn(TenantScope::columnFor($this)), '=', Tenant::require());
        }
        return $query;
    }

    /**
     * Fills the tenant of a new row and refuses another tenant's.
     *
     * @param Builder<static> $query
     * @return bool
     * @throws TenantNotResolvedException|\RuntimeException
     */
    protected function performInsert(Builder $query)
    {
        if (!Tenant::isolationSuspended()) {
            $column = TenantScope::columnFor($this);
            $tenant = Tenant::require();
            $current = $this->getAttribute($column);
            if ($current === null || $current === '') {
                $this->setAttribute($column, $tenant);
            } elseif (!Tenant::same($current, $tenant)) {
                throw new \RuntimeException(sprintf('%s: the row belongs to another tenant', static::class));
            }
        }
        return parent::performInsert($query);
    }

    /**
     * Refuses to change the tenant and to update another tenant's instance.
     *
     * @param Builder<static> $query
     * @return bool
     * @throws TenantNotResolvedException|\RuntimeException
     */
    protected function performUpdate(Builder $query)
    {
        if ($this->isDirty(TenantScope::columnFor($this))) {
            throw new \RuntimeException(sprintf('The tenant of %s #%s can not be changed', static::class, (string) $this->getKey()));
        }
        $this->assertOwnInstance('update');
        return parent::performUpdate($query);
    }

    /**
     * Refuses to delete another tenant's instance (also forceDelete() of SoftDeletes).
     *
     * delete() and not performDeleteOnModel(), which SoftDeletes defines too: both traits
     * on one model would collide.
     *
     * @return bool|null
     * @throws TenantNotResolvedException|\RuntimeException
     */
    public function delete()
    {
        if ($this->exists) {
            $this->assertOwnInstance('delete');
        }
        return parent::delete();
    }

    /**
     * Refuses to increment/decrement another tenant's instance.
     *
     * @param string $column
     * @param float|int $amount
     * @param array<string, mixed> $extra
     * @param string $method increment or decrement
     * @return int|bool
     * @throws TenantNotResolvedException|\RuntimeException
     */
    protected function incrementOrDecrement($column, $amount, $extra, $method)
    {
        if ($this->exists) {
            $this->assertOwnInstance($method);
        }
        return parent::incrementOrDecrement($column, $amount, $extra, $method);
    }

    /**
     * Throws when the loaded tenant of this instance is not the current one.
     *
     * @param string $operation
     * @return void returns normally for own instances (or inside withoutIsolation())
     * @throws TenantNotResolvedException|\RuntimeException
     */
    private function assertOwnInstance(string $operation): void
    {
        if (Tenant::isolationSuspended()) {
            return;
        }
        $tenant = Tenant::require();
        $current = $this->getAttribute(TenantScope::columnFor($this));
        if ($current !== null && $current !== '' && !Tenant::same($current, $tenant)) {
            throw new \RuntimeException(sprintf('%s: %s #%s belongs to another tenant', $operation, static::class, (string) $this->getKey()));
        }
    }
}
