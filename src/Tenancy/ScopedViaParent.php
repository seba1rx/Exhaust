<?php

declare(strict_types=1);

namespace Exhaust\Tenancy;


/**
 * Isolates a CHILD table (no tenant column) through its parent.
 *
 *   class Table extends Model                     // belongs to an Area, which belongs to a Branch
 *   {
 *       use ScopedViaParent;
 *       const TENANT_PARENT = 'area';             // name of the belongsTo relation to the parent
 *       public function area(): BelongsTo { return $this->belongsTo(Area::class); }
 *   }
 *
 * The parent uses BelongsToTenant or ScopedViaParent itself, so isolation chains
 * (Table → Area → Branch → tenant column).
 *
 * - Reads: a global scope `whereHas(parent)`: another tenant's child "does not exist".
 * - Writes: ChildQueryBuilder adds `fk IN (parents with scope)` to every update/delete
 *   (another tenant's rows: 0 rows), checks the parent of every insert and of every FK
 *   change, and refuses upsert, INSERT ... SELECT and truncate. It covers the paths that
 *   skip the scope (Model::insert(), toBase(), getQuery(), withoutGlobalScopes(),
 *   forceDelete(), HasMany from a forged parent, forged instances).
 * - belongsToMany pivots require the owning model to resolve with its scope.
 * - Tenant::withoutIsolation() suspends all of it.
 *
 * Never read or write a child by its id alone: resolve the parent with its scope first.
 */
trait ScopedViaParent
{
    use ScopesPivotRelations;

    /**
     * Registers the scope that hides children of other tenants.
     *
     * @return void the model is isolated through its parent
     */
    public static function bootScopedViaParent(): void
    {
        static::addGlobalScope(new ViaParentScope());
    }

    /**
     * Returns the name of the belongsTo relation to the parent (const TENANT_PARENT).
     *
     * @return string
     * @throws \LogicException when the model does not declare TENANT_PARENT
     */
    public function tenantParentRelation(): string
    {
        $const = static::class . '::TENANT_PARENT';
        if (!defined($const)) {
            throw new \LogicException(static::class . ' uses ScopedViaParent but does not declare const TENANT_PARENT');
        }
        return (string) constant($const);
    }

    /**
     * Returns the base query builder that checks parent ownership on every write.
     *
     * @return ChildQueryBuilder
     */
    protected function newBaseQueryBuilder()
    {
        $connection = $this->getConnection();
        return new ChildQueryBuilder($connection, $connection->getQueryGrammar(), $connection->getPostProcessor(), $this);
    }
}
