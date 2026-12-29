<?php

declare(strict_types=1);

namespace Exhaust\Queue;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;

/**
 * What the database connections of the global Capsule looked like before a job, so the worker can
 * undo what the job left in them. A worker keeps its connections for hours: a transaction one job
 * did not close would swallow the writes of the worker and of every following job.
 *
 * @internal used by Worker and by App before the onTerminate() hooks
 */
final class DatabaseState
{
    /** @var array<string, array{level: int, raw: bool}> open transactions per connection name */
    private array $before = [];

    /**
     * Remembers the transactions already open, which belong to whoever called the worker.
     *
     * @param bool $remember false to remember nothing: rollBack() then undoes every open transaction
     */
    public function __construct(bool $remember = true)
    {
        if (!$remember) {
            return;
        }
        foreach (self::connections() as $name => $connection) {
            $this->before[$name] = ['level' => $connection->transactionLevel(), 'raw' => self::inRawTransaction($connection)];
        }
    }

    /**
     * Rolls back the transactions opened since the constructor, with the query builder or with plain SQL.
     * A connection that can not roll back is reconnected.
     *
     * @return bool true when there was something to roll back
     */
    public function rollBack(): bool
    {
        $leaked = false;
        foreach (self::connections() as $name => $connection) {
            $before = $this->before[$name] ?? ['level' => 0, 'raw' => false];
            try {
                if ($connection->transactionLevel() > $before['level']) {
                    $leaked = true;
                    $connection->rollBack($before['level']);
                }
                if (!$before['raw'] && $connection->transactionLevel() === 0 && self::inRawTransaction($connection)) {
                    $leaked = true;
                    $connection->getRawPdo()->rollBack();
                }
            } catch (\Throwable) {
                $leaked = true;
                $connection->reconnect();
            }
        }
        return $leaked;
    }

    /**
     * Replaces the session of every connection without an open transaction: the new one has none of
     * the settings, temporary tables or locks of the previous one.
     *
     * reconnect() and not disconnect(): after disconnect() getPdo() answers null until a query runs.
     *
     * @return void the new session is opened on first use
     */
    public function reconnect(): void
    {
        foreach (self::connections() as $connection) {
            if ($connection->transactionLevel() === 0 && !self::inRawTransaction($connection)) {
                $connection->reconnect();
            }
        }
    }

    /**
     * @return array<string, Connection> connections opened so far, none when the app has no database
     */
    private static function connections(): array
    {
        $capsule = \Closure::bind(static fn (): ?Capsule => Capsule::$instance, null, Capsule::class)();
        return $capsule?->getDatabaseManager()->getConnections() ?? [];
    }

    /**
     * @param Connection $connection
     * @return bool whether its PDO, if it already has one, is inside a transaction
     */
    private static function inRawTransaction(Connection $connection): bool
    {
        $pdo = $connection->getRawPdo();
        return $pdo instanceof \PDO && $pdo->inTransaction();
    }
}
