<?php

declare(strict_types=1);

namespace Exhaust\Tenancy;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Database\Query\Processors\Processor;

/**
 * Base query builder of ScopedViaParent models: every write must belong to a parent
 * of the current tenant, resolved with the parent's own scope (which chains up).
 *
 * Rules (skipped inside Tenant::withoutIsolation(); without a tenant they throw):
 * - update/updateFrom/delete (and increment, decrement, forceDelete): `fk IN (SELECT key
 *   FROM parent <with scope>)` is added TO THE STATEMENT, atomically: another tenant's
 *   rows are 0 rows. A new FK value must resolve with scope.
 * - insert/insertOrIgnore/insertGetId: every row needs the FK, of the parent key's type,
 *   that resolves with scope: an integer key takes integers or digit strings; a text key
 *   is compared exactly as it will be stored ('007' is not '7').
 * - upsert, insertUsing, insertOrIgnoreUsing, truncate: always refused.
 * - Using the builder on another table (`->from('other')`) is refused.
 *
 * Check with EXPLAIN that the extra IN does not widen row locks of SELECT ... FOR UPDATE.
 */
class ChildQueryBuilder extends Builder
{
    /**
     * where-count when ownership was last added, so it is added once per statement
     * @var int|null
     */
    private ?int $scopedAt = null;

    /**
     * @param ConnectionInterface $connection
     * @param Grammar|null $grammar
     * @param Processor|null $processor
     * @param Model|null $child the child model (null in builders without one: no checks)
     */
    public function __construct(
        ConnectionInterface $connection,
        ?Grammar $grammar = null,
        ?Processor $processor = null,
        private readonly ?Model $child = null,
    ) {
        parent::__construct($connection, $grammar, $processor);
    }

    /**
     * Keeps the model in derived builders, so `toBase()->newQuery()` can not escape the checks.
     *
     * @return static
     */
    public function newQuery()
    {
        return new static($this->connection, $this->grammar, $this->processor, $this->child);
    }

    /**
     * {@inheritDoc}
     *
     * @throws TenantNotResolvedException|\RuntimeException
     */
    public function update(array $values)
    {
        if ($this->guarded()) {
            $this->checkFkChange($values, 'update');
            $this->scopeToTenant('update');
        }
        return parent::update($values);
    }

    /**
     * {@inheritDoc}
     *
     * @throws TenantNotResolvedException|\RuntimeException
     */
    public function updateFrom(array $values)
    {
        if ($this->guarded()) {
            $this->checkFkChange($values, 'updateFrom');
            $this->scopeToTenant('updateFrom');
        }
        return parent::updateFrom($values);
    }

    /**
     * {@inheritDoc}
     *
     * @throws TenantNotResolvedException|\RuntimeException
     */
    public function delete($id = null)
    {
        if ($this->guarded()) {
            if ($id !== null) {
                $this->where($this->from . '.' . $this->child->getKeyName(), '=', $id);
                $id = null;
            }
            $this->scopeToTenant('delete');
        }
        return parent::delete($id);
    }

    /**
     * {@inheritDoc}
     *
     * @throws \RuntimeException always while isolation applies
     */
    public function truncate()
    {
        if ($this->guarded()) {
            throw new \RuntimeException('truncate is not allowed on tenant child tables');
        }
        parent::truncate();
    }

    /**
     * {@inheritDoc}
     *
     * @throws TenantNotResolvedException|\RuntimeException when a row's parent is foreign or missing
     */
    public function insert(array $values)
    {
        if ($this->guarded() && $values !== []) {
            $this->checkRows($values, 'insert');
        }
        return parent::insert($values);
    }

    /**
     * {@inheritDoc}
     *
     * @throws TenantNotResolvedException|\RuntimeException when a row's parent is foreign or missing
     */
    public function insertOrIgnore(array $values)
    {
        if ($this->guarded() && $values !== []) {
            $this->checkRows($values, 'insertOrIgnore');
        }
        return parent::insertOrIgnore($values);
    }

    /**
     * {@inheritDoc}
     *
     * @throws TenantNotResolvedException|\RuntimeException when the parent is foreign or missing
     */
    public function insertGetId(array $values, $sequence = null)
    {
        if ($this->guarded()) {
            $this->checkRows($values, 'insertGetId');
        }
        return parent::insertGetId($values, $sequence);
    }

    /**
     * {@inheritDoc}
     *
     * @throws \RuntimeException always while isolation applies
     */
    public function insertUsing(array $columns, $query)
    {
        if ($this->guarded()) {
            throw new \RuntimeException('INSERT ... SELECT (insertUsing) is not allowed on tenant child tables');
        }
        return parent::insertUsing($columns, $query);
    }

    /**
     * {@inheritDoc}
     *
     * @throws \RuntimeException always while isolation applies
     */
    public function insertOrIgnoreUsing(array $columns, $query)
    {
        if ($this->guarded()) {
            throw new \RuntimeException('INSERT IGNORE ... SELECT is not allowed on tenant child tables');
        }
        return parent::insertOrIgnoreUsing($columns, $query);
    }

    /**
     * {@inheritDoc}
     *
     * @throws \RuntimeException always while isolation applies (use updateOrCreate())
     */
    public function upsert(array $values, array|string $uniqueBy, ?array $update = null)
    {
        if ($this->guarded()) {
            throw new \RuntimeException('upsert is not allowed on tenant child tables: ON DUPLICATE KEY could overwrite another tenant. Use updateOrCreate()');
        }
        return parent::upsert($values, $uniqueBy, $update);
    }

    /**
     * Tells whether the checks apply.
     *
     * @return bool
     */
    private function guarded(): bool
    {
        return $this->child !== null && !Tenant::isolationSuspended();
    }

    /**
     * Returns the relation to the parent.
     *
     * @return BelongsTo<Model, Model>
     * @throws \LogicException when the relation is not a belongsTo
     */
    private function relation(): BelongsTo
    {
        $relation = $this->child->{$this->child->tenantParentRelation()}();
        if (!$relation instanceof BelongsTo) {
            throw new \LogicException(get_class($this->child) . '::' . $this->child->tenantParentRelation() . '() must be a belongsTo relation');
        }
        return $relation;
    }

    /**
     * Refuses using the child's builder on another table.
     *
     * @param string $operation
     * @return void returns normally on the child's table
     * @throws \RuntimeException
     */
    private function requireOwnTable(string $operation): void
    {
        if ($this->from !== $this->child->getTable()) {
            throw new \RuntimeException("{$operation}: the builder of {$this->child->getTable()} was used on another table");
        }
    }

    /**
     * Query of the parents of the current tenant, selecting the referenced key.
     *
     * @return \Illuminate\Database\Eloquent\Builder<Model>
     * @throws TenantNotResolvedException
     */
    private function ownParents()
    {
        Tenant::require();
        $relation = $this->relation();
        $parent = $relation->getRelated();
        return $parent->newQuery()->select($parent->getTable() . '.' . $relation->getOwnerKeyName());
    }

    /**
     * Adds `fk IN (own parents)` to the statement, grouping earlier ORs so they can not widen it.
     *
     * @param string $operation
     * @return void the statement is restricted to own parents
     * @throws TenantNotResolvedException|\RuntimeException
     */
    private function scopeToTenant(string $operation): void
    {
        $this->requireOwnTable($operation);
        if ($this->scopedAt === count($this->wheres)) {
            return;
        }
        // always grouped: an "or", "or not" or an OR inside whereRaw() would escape the parent condition
        if ($this->wheres !== []) {
            $earlier = $this->forNestedWhere();
            $earlier->wheres = $this->wheres;
            $earlier->bindings['where'] = $this->bindings['where'];
            $this->wheres = [];
            $this->bindings['where'] = [];
            $this->addNestedWhereQuery($earlier, 'and');
        }
        $this->whereIn($this->from . '.' . $this->relation()->getForeignKeyName(), $this->ownParents());
        $this->scopedAt = count($this->wheres);
    }

    /**
     * Requires every given parent key to resolve with scope.
     *
     * @param array<int, int|string> $keys
     * @param string $operation
     * @return void returns normally when all of them are own parents
     * @throws TenantNotResolvedException|\RuntimeException
     */
    private function requireParents(array $keys, string $operation): void
    {
        $keys = array_values(array_unique($keys));
        if ($keys === []) {
            return;
        }
        $relation = $this->relation();
        $parent = $relation->getRelated();
        $found = $this->ownParents()->whereIn($parent->getTable() . '.' . $relation->getOwnerKeyName(), $keys)->count();
        if ($found !== count($keys)) {
            throw new \RuntimeException("{$operation}: the parent ({$this->child->tenantParentRelation()}) belongs to another tenant or does not exist");
        }
    }

    /**
     * Validates a parent key and returns it in the form to look the parent up with, which must
     * match what the database stores. An integer primary key takes integers and digit strings.
     * Any other key stays text: MySQL compares a text column with a number numerically, so
     * turning '007' into 7 would find the own parent '7' and store another tenant's '007'.
     *
     * @param mixed $value
     * @param string $operation
     * @return int|string
     * @throws \RuntimeException for null, an Expression, another type, or text for an integer key
     */
    private function parentKey(mixed $value, string $operation): int|string
    {
        $relation = $this->relation();
        $parent = $relation->getRelated();
        // the type of a referenced column that is not the primary key is unknown: compare it as text
        $integerKey = $relation->getOwnerKeyName() === $parent->getKeyName() && in_array($parent->getKeyType(), ['int', 'integer'], true);

        if ($integerKey) {
            if (is_int($value)) {
                return $value;
            }
            if (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1) {
                return (int) $value;
            }
            throw new \RuntimeException("{$operation}: the parent key must be an integer");
        }

        if (is_int($value)) {
            return (string) $value;
        }
        if (is_string($value) && preg_match('/^[A-Za-z0-9_-]+$/D', $value) === 1) {
            return $value;
        }
        throw new \RuntimeException("{$operation}: the parent key must be an integer or an identifier string");
    }

    /**
     * Tells whether a column is the FK to the parent.
     *
     * @param mixed $column
     * @return bool
     */
    private function isFk(mixed $column): bool
    {
        if (!is_string($column)) {
            return false;
        }
        $column = strtolower(str_replace(['`', '"'], '', $column));
        $fk = strtolower($this->relation()->getForeignKeyName());
        return $column === $fk || $column === strtolower($this->child->getTable()) . '.' . $fk;
    }

    /**
     * Checks the parent of every row to insert.
     *
     * @param array<int|string, mixed> $values one row or a list of rows
     * @param string $operation
     * @return void returns normally when every parent is own
     * @throws TenantNotResolvedException|\RuntimeException
     */
    private function checkRows(array $values, string $operation): void
    {
        $this->requireOwnTable($operation);
        $fk = $this->relation()->getForeignKeyName();
        $rows = (array_is_list($values) && isset($values[0]) && is_array($values[0])) ? $values : [$values];
        $keys = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !array_key_exists($fk, $row) || $row[$fk] === null || $row[$fk] === '') {
                throw new \RuntimeException("{$operation}: every row needs the parent key ({$fk})");
            }
            $keys[] = $this->parentKey($row[$fk], $operation);
        }
        $this->requireParents($keys, $operation);
    }

    /**
     * When an update changes the FK, the new parent must be own.
     *
     * @param array<string, mixed> $values
     * @param string $operation
     * @return void returns normally when the FK does not change or the new parent is own
     * @throws TenantNotResolvedException|\RuntimeException
     */
    private function checkFkChange(array $values, string $operation): void
    {
        foreach ($values as $column => $value) {
            if ($this->isFk($column)) {
                $this->requireParents([$this->parentKey($value, $operation)], $operation);
            }
        }
    }
}
