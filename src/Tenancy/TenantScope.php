<?php

declare(strict_types=1);

namespace Exhaust\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Global scope that filters every query of a BelongsToTenant model by the
 * current tenant: WHERE <table>.empresa_id = Tenant::id().
 *
 * With no tenant set the query fails (TenantNotResolvedException) instead of
 * returning every company's rows. For deliberate cross-tenant queries use
 * Model::allTenants() or Model::withoutGlobalScope(TenantScope::class).
 */
class TenantScope implements Scope
{
    /**
     * Column used by models that do not declare TENANT_COLUMN
     * @var string
     */
    public static string $defaultColumn = 'empresa_id';

    /**
     * Applies the tenant filter.
     *
     * @param Builder<Model> $builder
     * @param Model $model
     * @return void adds the WHERE clause to the query
     * @throws TenantNotResolvedException when no tenant is set
     */
    public function apply(Builder $builder, Model $model): void
    {
        if (Tenant::isolationSuspended()) {
            return;
        }
        $tenant = Tenant::id();
        if ($tenant === null) {
            throw new TenantNotResolvedException(sprintf(
                'Query on %s without a tenant. Set one with Tenant::set() or use %s::allTenants() on purpose.',
                $model::class,
                $model::class
            ));
        }
        $builder->where($model->qualifyColumn(self::columnFor($model)), $tenant);
    }

    /**
     * Returns the tenant column of a model.
     *
     * @param Model $model
     * @return string
     */
    public static function columnFor(Model $model): string
    {
        $const = $model::class . '::TENANT_COLUMN';
        return defined($const) ? (string) constant($const) : self::$defaultColumn;
    }
}
