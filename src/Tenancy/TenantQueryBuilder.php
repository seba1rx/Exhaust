<?php

declare(strict_types=1);

namespace Exhaust\Tenancy;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Database\Query\Processors\Processor;

/**
 * Base query builder of BelongsToTenant models: the single point every write goes
 * through, also those that skip the global scope (Model::insert(), toBase(),
 * getQuery(), newQueryWithoutScopes(), withoutGlobalScopes(), forceDelete(), relations).
 *
 * Rules (skipped inside Tenant::withoutIsolation(); without a tenant they throw):
 * - update/updateFrom (and increment/decrement, which use update): refuse to write the
 *   tenant column, even the own tenant, and require `tenant_column = current tenant` as a
 *   top-level AND condition of the statement (the scope or setKeysForSaveQuery() adds it).
 * - delete: same scoping requirement.
 * - insert/insertOrIgnore/insertGetId: fill the tenant in rows without it, throw on another.
 * - upsert: always throws. MySQL ignores uniqueBy and ON DUPLICATE KEY acts on the real
 *   primary/unique key, so it could overwrite another tenant's row. Use updateOrCreate().
 * - insertUsing/insertOrIgnoreUsing (INSERT ... SELECT) and truncate: always throw.
 */
class TenantQueryBuilder extends Builder
{
    /**
     * @param ConnectionInterface $connection
     * @param Grammar|null $grammar
     * @param Processor|null $processor
     * @param string $tenantColumn tenant column of the model's table
     */
    public function __construct(
        ConnectionInterface $connection,
        ?Grammar $grammar = null,
        ?Processor $processor = null,
        protected readonly string $tenantColumn = 'empresa_id',
    ) {
        parent::__construct($connection, $grammar, $processor);
    }

    /**
     * Keeps the tenant column in derived builders (toBase()->newQuery()).
     *
     * @return static
     */
    public function newQuery()
    {
        return new static($this->connection, $this->grammar, $this->processor, $this->tenantColumn);
    }

    /**
     * {@inheritDoc}
     *
     * @throws TenantNotResolvedException|\RuntimeException when it writes the tenant column or is not scoped
     */
    public function update(array $values)
    {
        if ($this->guarded()) {
            $this->refuseTenantColumn($values, 'update');
            $this->requireScope('update');
        }
        return parent::update($values);
    }

    /**
     * {@inheritDoc}
     *
     * @throws TenantNotResolvedException|\RuntimeException when it writes the tenant column or is not scoped
     */
    public function updateFrom(array $values)
    {
        if ($this->guarded()) {
            $this->refuseTenantColumn($values, 'updateFrom');
            $this->requireScope('updateFrom');
        }
        return parent::updateFrom($values);
    }

    /**
     * {@inheritDoc}
     *
     * @throws TenantNotResolvedException|\RuntimeException when the statement is not scoped to the tenant
     */
    public function delete($id = null)
    {
        if ($this->guarded()) {
            if ($id !== null) {
                $this->where($this->from . '.id', '=', $id);
                $id = null;
            }
            $this->requireScope('delete');
        }
        return parent::delete($id);
    }

    /**
     * {@inheritDoc}
     *
     * @throws \RuntimeException always while isolation applies: it would empty every tenant
     */
    public function truncate()
    {
        if ($this->guarded()) {
            throw new \RuntimeException('truncate is not allowed on tenant tables');
        }
        parent::truncate();
    }

    /**
     * {@inheritDoc}
     *
     * @throws TenantNotResolvedException|\RuntimeException when a row belongs to another tenant
     */
    public function insert(array $values)
    {
        if ($this->guarded() && $values !== []) {
            $values = $this->withTenant($values, 'insert');
        }
        return parent::insert($values);
    }

    /**
     * {@inheritDoc}
     *
     * @throws TenantNotResolvedException|\RuntimeException when a row belongs to another tenant
     */
    public function insertOrIgnore(array $values)
    {
        if ($this->guarded() && $values !== []) {
            $values = $this->withTenant($values, 'insertOrIgnore');
        }
        return parent::insertOrIgnore($values);
    }

    /**
     * {@inheritDoc}
     *
     * @throws TenantNotResolvedException|\RuntimeException when the row belongs to another tenant
     */
    public function insertGetId(array $values, $sequence = null)
    {
        if ($this->guarded()) {
            $values = $this->withTenant($values, 'insertGetId');
        }
        return parent::insertGetId($values, $sequence);
    }

    /**
     * {@inheritDoc}
     *
     * @throws \RuntimeException always while isolation applies: the SELECT can not be inspected
     */
    public function insertUsing(array $columns, $query)
    {
        if ($this->guarded()) {
            throw new \RuntimeException('INSERT ... SELECT (insertUsing) is not allowed on tenant tables');
        }
        return parent::insertUsing($columns, $query);
    }

    /**
     * {@inheritDoc}
     *
     * @throws \RuntimeException always while isolation applies: the SELECT can not be inspected
     */
    public function insertOrIgnoreUsing(array $columns, $query)
    {
        if ($this->guarded()) {
            throw new \RuntimeException('INSERT IGNORE ... SELECT is not allowed on tenant tables');
        }
        return parent::insertOrIgnoreUsing($columns, $query);
    }

    /**
     * {@inheritDoc}
     *
     * @throws \RuntimeException always while isolation applies (use updateOrCreate()/firstOrCreate())
     */
    public function upsert(array $values, array|string $uniqueBy, ?array $update = null)
    {
        if ($this->guarded()) {
            throw new \RuntimeException('upsert is not allowed on tenant tables: ON DUPLICATE KEY could overwrite another tenant. Use updateOrCreate()');
        }
        return parent::upsert($values, $uniqueBy, $update);
    }

    /**
     * Tells whether the guards apply.
     *
     * @return bool
     */
    private function guarded(): bool
    {
        return !Tenant::isolationSuspended();
    }

    /**
     * Tells whether a column name is the tenant column (with or without table and backticks).
     *
     * @param mixed $column
     * @return bool
     */
    private function isTenantColumn(mixed $column): bool
    {
        if (!is_string($column)) {
            return false;
        }
        $column = strtolower(str_replace(['`', '"'], '', $column));
        $tenant = strtolower($this->tenantColumn);
        return $column === $tenant || str_ends_with($column, '.' . $tenant);
    }

    /**
     * Tells whether a where column is the tenant column of the written table: unqualified,
     * or qualified with that table or its alias (never another table of a join).
     *
     * @param mixed $column
     * @return bool
     */
    private function isOwnTenantColumn(mixed $column): bool
    {
        if (!is_string($column) || !is_string($this->from)) {
            return false;
        }
        $column = strtolower(str_replace(['`', '"'], '', $column));
        $tenant = strtolower($this->tenantColumn);
        if ($column === $tenant) {
            return true;
        }
        $parts = preg_split('/\s+as\s+/i', strtolower(trim(str_replace(['`', '"'], '', $this->from))));
        foreach ($parts as $name) {
            if ($column === trim($name) . '.' . $tenant) {
                return true;
            }
        }
        return false;
    }

    /**
     * Requires `tenant_column = current tenant` as a top-level AND condition, with no top-level OR.
     *
     * @param string $operation for the message
     * @return void returns normally when the statement is scoped
     * @throws TenantNotResolvedException|\RuntimeException
     */
    private function requireScope(string $operation): void
    {
        $tenant = Tenant::require();
        $scoped = false;
        foreach ($this->wheres as $where) {
            // any top-level OR widens the statement, before or after the tenant condition;
            // the model's scope groups the user's ORs, so scoped queries never have one
            if (strtolower((string) ($where['boolean'] ?? 'and')) !== 'and') {
                $scoped = false;
                break;
            }
            if (($where['type'] ?? null) === 'Basic' && ($where['operator'] ?? null) === '='
                && $this->isOwnTenantColumn($where['column'] ?? null) && Tenant::same($where['value'] ?? null, $tenant)) {
                $scoped = true;
            }
        }
        if ($scoped) {
            return;
        }
        throw new \RuntimeException("{$operation}: the statement is not scoped to the current tenant ({$this->tenantColumn}). Use the model's scope or Tenant::withoutIsolation()");
    }

    /**
     * Refuses to write the tenant column through a bulk operation.
     *
     * @param array<string, mixed> $values
     * @param string $operation
     * @return void returns normally when the column is absent
     * @throws \RuntimeException
     */
    private function refuseTenantColumn(array $values, string $operation): void
    {
        foreach (array_keys($values) as $column) {
            if ($this->isTenantColumn($column)) {
                throw new \RuntimeException("{$operation}: the tenant column ({$this->tenantColumn}) can not be written by a bulk operation");
            }
        }
    }

    /**
     * Fills the tenant in rows without it and checks the others.
     *
     * @param array<int|string, mixed> $values one row or a list of rows
     * @param string $operation
     * @return array<int|string, mixed>
     * @throws TenantNotResolvedException|\RuntimeException when a row belongs to another tenant
     */
    private function withTenant(array $values, string $operation): array
    {
        $tenant = Tenant::require();
        $isList = array_is_list($values) && isset($values[0]) && is_array($values[0]);
        $rows = $isList ? $values : [$values];
        foreach ($rows as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            $current = $row[$this->tenantColumn] ?? null;
            if ($current === null || $current === '') {
                $row[$this->tenantColumn] = $tenant;
            } elseif (!Tenant::same($current, $tenant)) {
                throw new \RuntimeException("{$operation}: a row belongs to another tenant ({$this->tenantColumn})");
            }
            $rows[$i] = $row;
        }
        return $isList ? $rows : $rows[0];
    }
}
