<?php

declare(strict_types=1);

namespace Exhaust\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;

/**
 * Eloquent trait for tenant-owned models.
 *
 *   class Order extends Model
 *   {
 *       use BelongsToTenant;
 *       const TENANT_COLUMN = 'empresa_id';   // optional, defaults to TenantScope::$defaultColumn
 *   }
 *
 * - Every query is filtered by the current tenant (TenantScope).
 * - New rows get the current tenant when the column is empty.
 * - Changing the tenant of an existing row is refused.
 */
trait BelongsToTenant
{
    /**
     * Registers the scope and the model events (called by Eloquent on boot).
     *
     * @return void the model is tenant-aware
     */
    public static function bootBelongsToTenant(): void
    {
        // without a dispatcher Eloquent silently ignores model events (the
        // Capsule setup in stubs/config/eloquent.php does not install one)
        if (Model::getEventDispatcher() === null) {
            Model::setEventDispatcher(new Dispatcher());
        }

        static::addGlobalScope(new TenantScope());

        static::creating(static function (Model $model): void {
            $column = TenantScope::columnFor($model);
            if ($model->getAttribute($column) === null) {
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
}
