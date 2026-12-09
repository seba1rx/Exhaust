<?php

declare(strict_types=1);

namespace Exhaust\Tenancy;

use Illuminate\Database\Eloquent\Relations\MorphToMany;

/**
 * Pivot writes of a tenant model's many-to-many relations: before attach, detach or
 * updateExistingPivot (and so sync, syncWithoutDetaching, toggle) the owning model must
 * resolve with its scope.
 *
 * Pivot tables usually have no tenant column, and attach/detach of a custom pivot class
 * (`->using()`) never build a pivot statement, so the check lives in the public methods.
 * The related ids are not checked: validate ids that come from the payload in the app.
 */
trait GuardsPivotWrites
{
    /**
     * {@inheritDoc}
     *
     * @throws TenantNotResolvedException|\RuntimeException when the parent is not saved or belongs to another tenant
     */
    public function attach($ids, array $attributes = [], $touch = true)
    {
        $this->assertOwnParent();
        $this->refuseOtherOwner($attributes);
        foreach (is_array($ids) ? $ids : [] as $perId) {
            if (is_array($perId)) {
                $this->refuseOtherOwner($perId);
            }
        }
        parent::attach($ids, $attributes, $touch);
    }

    /**
     * {@inheritDoc}
     *
     * @throws TenantNotResolvedException|\RuntimeException when the parent is not saved or belongs to another tenant
     */
    public function detach($ids = null, $touch = true)
    {
        $this->assertOwnParent();
        return parent::detach($ids, $touch);
    }

    /**
     * {@inheritDoc}
     *
     * @throws TenantNotResolvedException|\RuntimeException when the parent is not saved or belongs to another tenant
     */
    public function updateExistingPivot($id, array $attributes, $touch = true)
    {
        $this->assertOwnParent();
        $this->refuseOtherOwner($attributes);
        return parent::updateExistingPivot($id, $attributes, $touch);
    }

    /**
     * A statement on the pivot table itself, tied to the owning model (see PivotQueryBuilder).
     * Laravel derives it from the related model's builder, which would add the tenant column to
     * a pivot that does not have it, or refuse the table.
     *
     * @return \Illuminate\Database\Query\Builder
     * @throws \RuntimeException when the owning model is not the current tenant's
     */
    public function newPivotStatement()
    {
        $db = $this->query->getQuery()->getConnection();
        if (Tenant::isolationSuspended()) {
            return $db->query()->from($this->table);
        }
        $this->assertOwnParent();

        $owner = [$this->foreignPivotKey => $this->parent->getAttribute($this->parentKey)];
        if ($this instanceof MorphToMany) {
            $owner[$this->getMorphType()] = $this->getMorphClass();
        }
        $column = TenantScope::columnFor(method_exists($this->related, 'getTenantColumn') ? $this->related : $this->parent);
        if (TenantSchema::hasColumn($db, $this->table, $column)) {
            $owner[$column] = Tenant::require();
        }
        return new PivotQueryBuilder($db, $db->getQueryGrammar(), $db->getPostProcessor(), $this->table, $owner);
    }
    /**
     * The extra attributes of a pivot row may not point it at another owner. Needed because
     * a custom pivot model (using()) writes without newPivotStatement().
     *
     * @param array<string, mixed> $attributes
     * @return void
     * @throws \RuntimeException
     */
    private function refuseOtherOwner(array $attributes): void
    {
        if (Tenant::isolationSuspended()) {
            return;
        }
        $owner = [$this->foreignPivotKey => $this->parent->getAttribute($this->parentKey)];
        if ($this instanceof MorphToMany) {
            $owner[$this->getMorphType()] = $this->getMorphClass();
        }
        foreach ($owner as $column => $value) {
            if (array_key_exists($column, $attributes) && !Tenant::same($attributes[$column], $value)) {
                throw new \RuntimeException("Pivot write: a row does not belong to the owning model ({$column})");
            }
        }
    }

    /**
     * Requires the owning model to exist and resolve with its scope.
     *
     * @return void returns normally for an own parent (or inside withoutIsolation())
     * @throws TenantNotResolvedException|\RuntimeException
     */
    private function assertOwnParent(): void
    {
        if (Tenant::isolationSuspended()) {
            return;
        }
        Tenant::require();
        $key = $this->parent->getKey();
        if ($key === null || !$this->parent->newQuery()->whereKey($key)->exists()) {
            throw new \RuntimeException('Pivot write: the parent model is not saved or belongs to another tenant');
        }
    }
}
