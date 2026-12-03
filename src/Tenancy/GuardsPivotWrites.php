<?php

declare(strict_types=1);

namespace Exhaust\Tenancy;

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
        return parent::updateExistingPivot($id, $attributes, $touch);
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
