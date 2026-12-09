<?php

declare(strict_types=1);

namespace Exhaust\Tenancy;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Blueprint;

/**
 * Migration helpers for composite foreign keys that include the tenant column.
 *
 * A FK `(parent_id, empresa_id) → parent (id, empresa_id)` makes the database refuse a
 * child that points to another tenant's parent. The parent needs a unique index on
 * `(id, empresa_id)`.
 *
 *   TenantSchema::parentKey($table);                                      // on the parent
 *   $precheck = TenantSchema::crossTenantRows($db, 'orders', 'branch_id', 'branches');
 *   if ($precheck > 0) { throw ... }                                       // fix the data first
 *   TenantSchema::foreignKey($table, 'branch_id', 'branches');             // on the child
 *
 * Notes:
 * - ON DELETE SET NULL is impossible when the tenant column is NOT NULL (MySQL would
 *   have to null it): foreignKey() refuses it; RESTRICT is the default.
 * - MySQL may combine the two indexes of a composite FK with index_merge (intersect);
 *   under SELECT ... FOR UPDATE that locks every row of one branch. Check EXPLAIN and
 *   performance_schema.data_locks, or set optimizer_switch='index_merge_intersection=off'.
 */
final class TenantSchema
{
    /** @var array<string, bool> answers of hasColumn() */
    private static array $columns = [];

    /**
     * Schema::hasColumn() asked once per connection, table and column.
     *
     * @param ConnectionInterface $db
     * @param string $table
     * @param string $column
     * @return bool
     */
    public static function hasColumn(ConnectionInterface $db, string $table, string $column): bool
    {
        $key = implode('|', [$db->getName(), $db->getDatabaseName(), $db->getTablePrefix(), $table, $column]);
        return self::$columns[$key] ??= $db->getSchemaBuilder()->hasColumn($table, $column);
    }

    /**
     * @return void drops the cached answers of hasColumn()
     */
    public static function forgetColumns(): void
    {
        self::$columns = [];
    }

    /**
     * Adds the unique index a composite FK needs on the parent.
     *
     * @param Blueprint $table the parent table
     * @param string $key primary key column
     * @param string|null $tenantColumn defaults to TenantScope::$defaultColumn
     * @return void the unique (key, tenant) index is added
     */
    public static function parentKey(Blueprint $table, string $key = 'id', ?string $tenantColumn = null): void
    {
        $tenantColumn ??= TenantScope::$defaultColumn;
        $table->unique([$key, $tenantColumn], $table->getTable() . '_' . $key . '_' . $tenantColumn . '_tenant_unique');
    }

    /**
     * Adds a composite FK (fk, tenant) → parent (key, tenant).
     *
     * @param Blueprint $table the child table (it has the tenant column too)
     * @param string $column FK column
     * @param string $parentTable
     * @param string $parentKey referenced key column
     * @param string|null $tenantColumn defaults to TenantScope::$defaultColumn
     * @param string $onDelete restrict, cascade or no action
     * @return void the foreign key is added
     * @throws \InvalidArgumentException for "set null" (impossible with a NOT NULL tenant column) or an unknown action
     */
    public static function foreignKey(Blueprint $table, string $column, string $parentTable, string $parentKey = 'id', ?string $tenantColumn = null, string $onDelete = 'restrict'): void
    {
        $action = strtolower($onDelete);
        if ($action === 'set null') {
            throw new \InvalidArgumentException('ON DELETE SET NULL is impossible on a composite FK with a NOT NULL tenant column; use restrict');
        }
        if (!in_array($action, ['restrict', 'cascade', 'no action'], true)) {
            throw new \InvalidArgumentException("Unknown ON DELETE action '{$onDelete}'");
        }
        $tenantColumn ??= TenantScope::$defaultColumn;
        $table->foreign([$column, $tenantColumn], $table->getTable() . '_' . $column . '_' . $tenantColumn . '_tenant_fk')
            ->references([$parentKey, $tenantColumn])
            ->on($parentTable)
            ->onDelete($action)
            ->onUpdate('restrict');
    }

    /**
     * Counts child rows whose parent belongs to another tenant (or does not exist):
     * run it before adding a composite FK, which would fail on them.
     *
     * @param ConnectionInterface $db
     * @param string $childTable
     * @param string $column FK column
     * @param string $parentTable
     * @param string $parentKey
     * @param string|null $tenantColumn defaults to TenantScope::$defaultColumn
     * @return int 0 when the FK can be added
     */
    public static function crossTenantRows(ConnectionInterface $db, string $childTable, string $column, string $parentTable, string $parentKey = 'id', ?string $tenantColumn = null): int
    {
        $tenantColumn ??= TenantScope::$defaultColumn;
        return (int) $db->table($childTable . ' as c')
            ->leftJoin($parentTable . ' as p', function ($join) use ($column, $parentKey, $tenantColumn): void {
                $join->on('p.' . $parentKey, '=', 'c.' . $column)->on('p.' . $tenantColumn, '=', 'c.' . $tenantColumn);
            })
            ->whereNotNull('c.' . $column)
            ->whereNull('p.' . $parentKey)
            ->count();
    }
}
