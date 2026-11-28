<?php

declare(strict_types=1);

namespace Exhaust\DB\Migrations;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Builder;

/**
 * Base class for migrations (outside Laravel there is no Schema facade).
 *
 *   // database/migrations/2026_11_28_120000_create_orders_table.php
 *   return new class extends Migration {
 *       public function up(): void
 *       {
 *           $this->schema()->create('orders', function (Blueprint $t) {
 *               $t->id();
 *               $t->unsignedBigInteger('empresa_id')->index();
 *               $t->timestamps();
 *           });
 *       }
 *
 *       public function down(): void
 *       {
 *           $this->schema()->dropIfExists('orders');
 *       }
 *   };
 */
abstract class Migration extends \Illuminate\Database\Migrations\Migration
{
    /**
     * Connection set by MigrationRunner, so migrations work without a global Capsule
     * @var Connection|null
     */
    private static ?Connection $runnerConnection = null;

    /**
     * Sets the connection migrations use when they name none.
     *
     * @param Connection|null $connection null to fall back to the Capsule default
     * @return void schema() uses this connection from now on
     */
    public static function useConnection(?Connection $connection): void
    {
        self::$runnerConnection = $connection;
    }

    /**
     * Returns the schema builder of the migration's connection.
     *
     * @return Builder
     */
    protected function schema(): Builder
    {
        if ($this->getConnection() === null && self::$runnerConnection !== null) {
            return self::$runnerConnection->getSchemaBuilder();
        }
        return Capsule::schema($this->getConnection());
    }

    /**
     * Applies the migration.
     *
     * @return void the schema change is applied
     */
    abstract public function up(): void;

    /**
     * Reverts the migration.
     *
     * @return void the schema change is undone
     */
    public function down(): void
    {
    }
}
