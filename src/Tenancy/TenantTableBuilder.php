<?php

declare(strict_types=1);

namespace Exhaust\Tenancy;

/**
 * Builder behind Tenant::table(). An OR added by the caller would escape the tenant
 * condition, so before running, the conditions are grouped and the tenant one repeated.
 */
final class TenantTableBuilder extends TenantQueryBuilder
{
    /** @var array{0: string, 1: int|string}|null qualified column and tenant it is restricted to */
    private ?array $restriction = null;

    /**
     * @param int|string $tenant
     * @return void adds the tenant condition and remembers it
     */
    public function restrictTo(int|string $tenant): void
    {
        $parts = preg_split('/\s+as\s+/i', trim((string) $this->from));
        $this->restriction = [end($parts) . '.' . $this->tenantColumn, $tenant];
        $this->where($this->restriction[0], '=', $tenant);
    }

    /**
     * Nested wheres and subqueries must not add the condition again.
     *
     * @return TenantQueryBuilder
     */
    public function newQuery()
    {
        return new TenantQueryBuilder($this->connection, $this->grammar, $this->processor, $this->tenantColumn);
    }

    /**
     * Every read goes through here before its SQL is built.
     *
     * @return void
     */
    public function applyBeforeQueryCallbacks()
    {
        parent::applyBeforeQueryCallbacks();
        $this->groupOrConditions();
    }

    /**
     * Also called when this builder is embedded in another one (whereExists, union, a
     * subquery value), which compiles it without applyBeforeQueryCallbacks().
     *
     * {@inheritDoc}
     */
    public function getBindings()
    {
        $this->groupOrConditions();
        return parent::getBindings();
    }

    /**
     * {@inheritDoc}
     */
    public function update(array $values)
    {
        $this->applyBeforeQueryCallbacks();
        return parent::update($values);
    }

    /**
     * {@inheritDoc}
     */
    public function updateFrom(array $values)
    {
        $this->applyBeforeQueryCallbacks();
        return parent::updateFrom($values);
    }

    /**
     * {@inheritDoc}
     */
    public function delete($id = null)
    {
        // group first: the id must stay outside whatever OR the caller wrote
        $this->applyBeforeQueryCallbacks();
        if ($id !== null && $this->restriction !== null) {
            // the parent would qualify the id with "table as alias"
            $this->where(substr($this->restriction[0], 0, -strlen($this->tenantColumn)) . 'id', '=', $id);
            $id = null;
        }
        return parent::delete($id);
    }

    /**
     * @return void rewrites "a OR b" as "(a OR b) AND tenant"
     */
    private function groupOrConditions(): void
    {
        if ($this->restriction === null) {
            return;
        }
        if (!Tenant::isolationSuspended() && !Tenant::same($this->restriction[1], Tenant::require())) {
            throw new \RuntimeException('This Tenant::table() query was built for another tenant');
        }
        foreach ($this->wheres as $where) {
            if (str_starts_with(strtolower((string) ($where['boolean'] ?? 'and')), 'or')) {
                $earlier = $this->forNestedWhere();
                $earlier->wheres = $this->wheres;
                $earlier->bindings['where'] = $this->bindings['where'];
                $this->wheres = [];
                $this->bindings['where'] = [];
                $this->addNestedWhereQuery($earlier, 'and');
                $this->where($this->restriction[0], '=', $this->restriction[1]);
                return;
            }
        }
    }
}
