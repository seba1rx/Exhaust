<?php

declare(strict_types=1);

namespace tests\Exhaust\Tenancy;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\MySqlBuilder;

/**
 * Connection without a database: records every statement. Any "exists" query answers yes,
 * other selects return no rows.
 */
final class RecordingConnection extends MySqlConnection
{
    /** @var list<array{0: string, 1: list<mixed>}> statements run, with their bindings */
    public array $log = [];

    /** @var list<string> tables that have the tenant column */
    public array $tenantTables = [];

    /** @var bool answer to every "exists" query */
    public bool $parentExists = true;

    public static function create(): self
    {
        return new self(new class extends \PDO {
            public function __construct()
            {
            }
        }, 'test', '', ['name' => 'test']);
    }

    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        $this->log[] = [$query, $bindings];
        return str_starts_with($query, 'select exists') ? [(object) ['exists' => (int) $this->parentExists]] : [];
    }

    public function insert($query, $bindings = [], $sequence = null)
    {
        return $this->statement($query, $bindings);
    }

    public function statement($query, $bindings = [])
    {
        $this->log[] = [$query, $bindings];
        return true;
    }

    public function affectingStatement($query, $bindings = [])
    {
        $this->log[] = [$query, $bindings];
        return 1;
    }

    public function getSchemaBuilder()
    {
        return new class ($this) extends MySqlBuilder {
            public function hasColumn($table, $column)
            {
                return in_array($table, $this->connection->tenantTables, true);
            }
        };
    }

    /**
     * @return list<array{0: string, 1: list<mixed>}> the statements that write
     */
    public function writes(): array
    {
        return array_values(array_filter($this->log, static fn (array $entry): bool => !str_starts_with($entry[0], 'select')));
    }
}
