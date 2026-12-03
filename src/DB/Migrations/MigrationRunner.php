<?php

declare(strict_types=1);

namespace Exhaust\DB\Migrations;

use Exhaust\Exceptions\LogicException;
use Exhaust\Support\Paths;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Filesystem\Filesystem;

/**
 * Runs versioned migrations (migrations table with batches) using
 * Illuminate's Migrator on the app's Capsule connection.
 *
 * Migration files live in database/migrations (or config "migrations" => ["path" => ...])
 * and are named YYYY_MM_DD_HHMMSS_description.php.
 */
class MigrationRunner
{
    /**
     * The Illuminate migrator
     * @var Migrator
     */
    private Migrator $migrator;

    /**
     * Migrations bookkeeping table
     * @var DatabaseMigrationRepository
     */
    private DatabaseMigrationRepository $repository;

    /**
     * @param string $path directory with migration files
     * @param Connection|null $connection defaults to the Capsule default connection
     * @param string $table migrations bookkeeping table
     * @throws LogicException when no connection is given and Eloquent is not configured
     */
    public function __construct(
        private readonly string $path,
        ?Connection $connection = null,
        string $table = 'migrations',
    ) {
        if ($connection === null) {
            // Capsule never made global (no setAsGlobal()): the app has no database configured
            if ((new \ReflectionProperty(Capsule::class, 'instance'))->getValue() === null) {
                throw new LogicException('No database connection: configure the database (DB_* in .env) and boot Eloquent (config/eloquent.php) before running migrations');
            }
            $connection = Capsule::connection();
        }
        Migration::useConnection($connection);
        $resolver = new ConnectionResolver(['default' => $connection]);
        $resolver->setDefaultConnection('default');

        $this->repository = new DatabaseMigrationRepository($resolver, $table);
        $this->migrator = new Migrator($this->repository, $resolver, new Filesystem());
    }

    /**
     * Returns the default migrations directory of the app.
     *
     * @param object|null $conf the "migrations" config section (path)
     * @return string
     */
    public static function defaultPath(?object $conf = null): string
    {
        if (!empty($conf->path)) {
            return Paths::base((string) $conf->path);
        }
        // the Engeen skeleton ships a capitalized Database/ directory
        if (!is_dir(Paths::base('database')) && is_dir(Paths::base('Database'))) {
            return Paths::base('Database/migrations');
        }
        return Paths::base('database/migrations');
    }

    /**
     * Runs every pending migration in one new batch.
     *
     * @param bool $pretend only collect the SQL, do not run it
     * @return array<int, string> names of the migrations that ran
     */
    public function migrate(bool $pretend = false): array
    {
        $this->ensureRepository();
        $files = $this->migrator->run([$this->path], ['pretend' => $pretend]);
        return array_map(fn (string $file): string => $this->migrator->getMigrationName($file), $files);
    }

    /**
     * Reverts the last batch, or the last N migrations.
     *
     * @param int $steps 0 = the whole last batch
     * @return array<int, string> names of the migrations reverted
     */
    public function rollback(int $steps = 0): array
    {
        $this->ensureRepository();
        $files = $this->migrator->rollback([$this->path], $steps > 0 ? ['step' => $steps] : []);
        return array_map(fn (string $file): string => $this->migrator->getMigrationName($file), $files);
    }

    /**
     * Reverts every migration that ran.
     *
     * @return array<int, string> names of the migrations reverted
     */
    public function reset(): array
    {
        $this->ensureRepository();
        $files = $this->migrator->reset([$this->path]);
        return array_map(fn (string $file): string => $this->migrator->getMigrationName($file), $files);
    }

    /**
     * Lists every migration file with whether it ran and in which batch.
     *
     * @return array<int, array{name: string, ran: bool, batch: int|null}>
     */
    public function status(): array
    {
        $this->ensureRepository();
        $batches = $this->repository->getMigrationBatches();
        $rows = [];
        foreach (array_keys($this->migrator->getMigrationFiles([$this->path])) as $name) {
            $rows[] = ['name' => $name, 'ran' => isset($batches[$name]), 'batch' => $batches[$name] ?? null];
        }
        return $rows;
    }

    /**
     * Creates the migrations table when missing.
     *
     * @return void the bookkeeping table exists afterwards
     */
    private function ensureRepository(): void
    {
        if (!$this->repository->repositoryExists()) {
            $this->repository->createRepository();
        }
    }
}
