<?php

declare(strict_types=1);

namespace Exhaust\Idempotency;

use Exhaust\Contracts\ReplayableIdempotencyBlueprint;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Idempotency keys in an SQL table whose primary key is the operation key, so
 * the database guarantees only one claim succeeds, across every host.
 *
 * Create the table with DatabaseIdempotencyStore::createTable() and call
 * prune() periodically (e.g. from the scheduler) to drop expired keys.
 */
class DatabaseIdempotencyStore implements ReplayableIdempotencyBlueprint
{
    /**
     * @param ConnectionInterface|null $connection defaults to the Capsule default connection
     * @param string $table
     */
    public function __construct(
        private readonly ?ConnectionInterface $connection = null,
        private readonly string $table = 'idempotency_keys',
    ) {
    }

    /**
     * Creates the keys table when missing, or adds the column a table created before 1.5 lacks.
     *
     * @param SchemaBuilder $schema
     * @param string $table
     * @return void the table exists afterwards
     */
    public static function createTable(SchemaBuilder $schema, string $table = 'idempotency_keys'): void
    {
        if ($schema->hasTable($table)) {
            if (!$schema->hasColumn($table, 'record')) {
                $schema->table($table, function (Blueprint $t): void {
                    $t->longText('record')->nullable();
                });
            }
            return;
        }
        $schema->create($table, function (Blueprint $t): void {
            $t->string('key', 191)->primary();
            $t->unsignedInteger('created_at');
            $t->unsignedInteger('expires_at')->index();
            $t->longText('record')->nullable();
        });
    }

    /**
     * {@inheritDoc}
     */
    public function claim(string $key, int $ttl): bool
    {
        $db = $this->db();
        $now = time();

        // an expired key may be claimed again
        $db->table($this->table)->where('key', $key)->where('expires_at', '<=', $now)->delete();

        try {
            $db->table($this->table)->insert([
                'key' => $key,
                'created_at' => $now,
                'expires_at' => $now + max(1, $ttl),
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }
        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function remember(string $key, array $record, int $ttl): void
    {
        $this->db()->table($this->table)->where('key', $key)->update([
            'record' => json_encode($record, JSON_THROW_ON_ERROR),
            'expires_at' => time() + max(1, $ttl),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function recall(string $key): ?array
    {
        $json = $this->db()->table($this->table)->where('key', $key)->where('expires_at', '>', time())->value('record');
        $record = is_string($json) ? json_decode($json, true) : null;
        return is_array($record) ? $record : null;
    }

    /**
     * {@inheritDoc}
     */
    public function release(string $key): void
    {
        $this->db()->table($this->table)->where('key', $key)->delete();
    }

    /**
     * {@inheritDoc}
     */
    public function has(string $key): bool
    {
        return $this->db()->table($this->table)->where('key', $key)->where('expires_at', '>', time())->exists();
    }

    /**
     * Deletes expired keys.
     *
     * @return int how many rows were deleted
     */
    public function prune(): int
    {
        return $this->db()->table($this->table)->where('expires_at', '<=', time())->delete();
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
}
