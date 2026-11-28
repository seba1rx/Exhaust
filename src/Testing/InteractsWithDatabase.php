<?php

declare(strict_types=1);

namespace Exhaust\Testing;

use Exhaust\DB\Migrations\MigrationRunner;
use Illuminate\Database\Connection;

/**
 * PHPUnit helper for tests against a real test database.
 *
 *   protected function setUp(): void
 *   {
 *       $this->migrateFresh(Capsule::connection('testing'), APP_ROOT . '/database/migrations');
 *   }
 *
 * Point it to a dedicated test database: every table created by the
 * migrations is dropped and rebuilt.
 */
trait InteractsWithDatabase
{
    /**
     * Reverts every migration and runs them again.
     *
     * @param Connection $connection the test database
     * @param string $path migrations directory
     * @return void the schema matches the migrations
     */
    protected function migrateFresh(Connection $connection, string $path): void
    {
        $runner = new MigrationRunner($path, $connection);
        $runner->reset();
        $runner->migrate();
    }

    /**
     * Asserts a table has a row matching the given column values.
     *
     * @param Connection $connection
     * @param string $table
     * @param array<string, mixed> $where column => value
     * @return void fails the test when there is no such row
     */
    protected function assertDatabaseHas(Connection $connection, string $table, array $where): void
    {
        \PHPUnit\Framework\Assert::assertTrue(
            $connection->table($table)->where($where)->exists(),
            "No row in {$table} matches " . json_encode($where)
        );
    }

    /**
     * Asserts a table has no row matching the given column values.
     *
     * @param Connection $connection
     * @param string $table
     * @param array<string, mixed> $where column => value
     * @return void fails the test when such a row exists
     */
    protected function assertDatabaseMissing(Connection $connection, string $table, array $where): void
    {
        \PHPUnit\Framework\Assert::assertFalse(
            $connection->table($table)->where($where)->exists(),
            "A row in {$table} matches " . json_encode($where)
        );
    }
}
