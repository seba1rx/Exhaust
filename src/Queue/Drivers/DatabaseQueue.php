<?php

declare(strict_types=1);

namespace Exhaust\Queue\Drivers;

use Exhaust\Contracts\QueueBlueprint;
use Exhaust\Queue\QueuedJob;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Queue stored in two SQL tables (jobs, failed_jobs) through Illuminate's
 * query builder. Needs no new infrastructure: the app's MySQL is enough.
 *
 * Several workers can run at once: rows are reserved inside a transaction
 * with SELECT ... FOR UPDATE SKIP LOCKED (MySQL 8+, MariaDB 10.6+, PostgreSQL).
 *
 * Create the tables with DatabaseQueue::createTables() from a migration.
 */
class DatabaseQueue implements QueueBlueprint
{
    /**
     * @param ConnectionInterface|null $connection defaults to the Capsule default connection
     * @param string $table pending/reserved jobs table
     * @param string $failedTable failed jobs (DLQ) table
     */
    public function __construct(
        private readonly ?ConnectionInterface $connection = null,
        private readonly string $table = 'jobs',
        private readonly string $failedTable = 'failed_jobs',
    ) {
    }

    /**
     * Creates the jobs and failed_jobs tables when missing.
     *
     * @param SchemaBuilder $schema e.g. Capsule::schema()
     * @param string $table
     * @param string $failedTable
     * @return void the tables exist afterwards
     */
    public static function createTables(SchemaBuilder $schema, string $table = 'jobs', string $failedTable = 'failed_jobs'): void
    {
        if (!$schema->hasTable($table)) {
            $schema->create($table, function (Blueprint $t): void {
                $t->bigIncrements('id');
                $t->string('queue', 100)->index();
                $t->longText('payload');
                $t->unsignedSmallInteger('attempts')->default(0);
                $t->unsignedInteger('reserved_at')->nullable();
                $t->unsignedInteger('available_at');
                $t->unsignedInteger('created_at');
                $t->string('unique_key', 191)->nullable()->unique();
                $t->index(['queue', 'reserved_at', 'available_at']);
            });
        }

        if (!$schema->hasTable($failedTable)) {
            $schema->create($failedTable, function (Blueprint $t): void {
                $t->bigIncrements('id');
                $t->string('queue', 100);
                $t->longText('payload');
                $t->longText('exception');
                $t->unsignedInteger('failed_at')->index();
            });
        }
    }

    /**
     * {@inheritDoc}
     */
    public function push(string $queue, string $payload, int $delay = 0, ?string $uniqueKey = null): ?string
    {
        $now = time();
        try {
            $id = $this->db()->table($this->table)->insertGetId([
                'queue' => $queue,
                'payload' => $payload,
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => $now + max(0, $delay),
                'created_at' => $now,
                'unique_key' => $uniqueKey,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
        return (string) $id;
    }

    /**
     * {@inheritDoc}
     */
    public function pop(string $queue, int $reserveFor = 90): ?QueuedJob
    {
        $db = $this->db();

        return $db->transaction(function () use ($db, $queue, $reserveFor): ?QueuedJob {
            $now = time();
            $row = $db->table($this->table)
                ->where('queue', $queue)
                ->where(function ($q) use ($now, $reserveFor): void {
                    $q->where(function ($q) use ($now): void {
                        $q->whereNull('reserved_at')->where('available_at', '<=', $now);
                    })->orWhere('reserved_at', '<=', $now - $reserveFor);
                })
                ->orderBy('id')
                ->lock($this->lockClause($db))
                ->first();

            if ($row === null) {
                return null;
            }

            $attempts = (int) $row->attempts + 1;
            $db->table($this->table)->where('id', $row->id)->update([
                'reserved_at' => $now,
                'attempts' => $attempts,
            ]);

            return new QueuedJob((string) $row->id, $queue, (string) $row->payload, $attempts);
        });
    }

    /**
     * {@inheritDoc}
     */
    public function delete(QueuedJob $job): void
    {
        $this->db()->table($this->table)->where('id', $job->id)->delete();
    }

    /**
     * {@inheritDoc}
     */
    public function release(QueuedJob $job, int $delay = 0): void
    {
        $this->db()->table($this->table)->where('id', $job->id)->update([
            'reserved_at' => null,
            'available_at' => time() + max(0, $delay),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function fail(QueuedJob $job, \Throwable $e): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db, $job, $e): void {
            $db->table($this->failedTable)->insert([
                'queue' => $job->queue,
                'payload' => $job->payload,
                // no bound values nor frame arguments: this row is kept and read by people
                'exception' => $e::class . ': ' . \Exhaust\Exceptions\SafeMessage::message($e) . "\n" . \Exhaust\Exceptions\Trace::of($e),
                'failed_at' => time(),
            ]);
            $db->table($this->table)->where('id', $job->id)->delete();
        });
    }

    /**
     * {@inheritDoc}
     */
    public function size(string $queue): int
    {
        return (int) $this->db()->table($this->table)->where('queue', $queue)->count();
    }

    /**
     * {@inheritDoc}
     */
    public function failed(): array
    {
        return $this->db()->table($this->failedTable)->orderByDesc('id')->get()
            ->map(static fn ($row): array => [
                'id' => (string) $row->id,
                'queue' => (string) $row->queue,
                'payload' => (string) $row->payload,
                'exception' => (string) $row->exception,
                'failed_at' => (int) $row->failed_at,
            ])->all();
    }

    /**
     * {@inheritDoc}
     */
    public function retry(string $failedId): bool
    {
        $db = $this->db();
        return $db->transaction(function () use ($db, $failedId): bool {
            $row = $db->table($this->failedTable)->where('id', $failedId)->first();
            if ($row === null) {
                return false;
            }
            $this->push((string) $row->queue, (string) $row->payload);
            $db->table($this->failedTable)->where('id', $failedId)->delete();
            return true;
        });
    }

    /**
     * {@inheritDoc}
     */
    public function forget(string $failedId): bool
    {
        return $this->db()->table($this->failedTable)->where('id', $failedId)->delete() > 0;
    }

    /**
     * {@inheritDoc}
     */
    public function flushFailed(): int
    {
        return $this->db()->table($this->failedTable)->delete();
    }

    /**
     * Returns the connection to use.
     *
     * @return ConnectionInterface
     */
    private function db(): ConnectionInterface
    {
        return $this->connection ?? Capsule::connection();
    }

    /**
     * Picks the row lock clause: SKIP LOCKED where supported so workers do not wait on each other.
     *
     * @param ConnectionInterface $db
     * @return string|bool
     */
    private function lockClause(ConnectionInterface $db): string|bool
    {
        $driver = method_exists($db, 'getDriverName') ? $db->getDriverName() : '';
        return in_array($driver, ['mysql', 'mariadb', 'pgsql'], true) ? 'for update skip locked' : true;
    }
}
