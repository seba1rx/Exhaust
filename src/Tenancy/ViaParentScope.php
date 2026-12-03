<?php

declare(strict_types=1);

namespace Exhaust\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Global scope of child tables: `whereHas(parent)`. The parent's own scope applies
 * inside the EXISTS, so isolation chains up to the tenant column. Fail-closed.
 */
final class ViaParentScope implements Scope
{
    /**
     * Restricts the query to rows whose parent is visible with its scope.
     *
     * @param Builder<Model> $builder
     * @param Model $model a model using ScopedViaParent
     * @return void adds the EXISTS condition
     * @throws TenantNotResolvedException without a tenant
     */
    public function apply(Builder $builder, Model $model): void
    {
        if (Tenant::isolationSuspended()) {
            return;
        }
        Tenant::require();
        $builder->whereHas($model->tenantParentRelation());
    }
}
