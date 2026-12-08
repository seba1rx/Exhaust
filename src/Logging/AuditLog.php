<?php

declare(strict_types=1);

namespace Exhaust\Logging;

use Exhaust\Tenancy\Tenant;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder as SchemaBuilder;

/**
 * Persists audit events (e.g. every webhook received: raw body + processing status).
 *
 *   $id = AuditLog::record('uber.order.created', $request->json(), reference: $eventId, raw: $request->rawBody());
 *   // later, in the job
 *   AuditLog::update($id, 'processed', ['order_id' => $order->id]);
 *
 * Create the table with AuditLog::createTable() from a migration.
 */
final class AuditLog
{
    /**
     * Connection used, null for the Capsule default
     * @var ConnectionInterface|null
     */
    private static ?ConnectionInterface $connection = null;

    /**
     * Table name
     * @var string
     */
    private static string $table = 'audit_events';

    /**
     * Type prefixes whose events can not be updated
     * @var list<string>
     */
    private static array $immutable = [];

    /**
     * Declares event types that are written once: update() refuses them. It protects from the app's
     * own code, not from SQL; for a tamper-proof log also deny UPDATE and DELETE in the database.
     *
     *   AuditLog::immutable(['admin.']);   // at bootstrap
     *
     * @param list<string> $prefixes type prefixes, e.g. 'admin.'
     * @return void those events can only be recorded from now on
     */
    public static function immutable(array $prefixes): void
    {
        self::$immutable = array_values(array_unique([...self::$immutable, ...$prefixes]));
    }

    /**
     * Restores the defaults (tests).
     *
     * @return void default connection and table, no immutable types
     */
    public static function reset(): void
    {
        self::$connection = null;
        self::$table = 'audit_events';
        self::$immutable = [];
    }

    /**
     * Sets the connection and/or table.
     *
     * @param ConnectionInterface|null $connection
     * @param string $table
     * @return void following calls use them
     */
    public static function using(?ConnectionInterface $connection, string $table = 'audit_events'): void
    {
        self::$connection = $connection;
        self::$table = $table;
    }

    /**
     * Creates the audit table when missing.
     *
     * @param SchemaBuilder $schema
     * @param string $table
     * @return void the table exists afterwards
     */
    public static function createTable(SchemaBuilder $schema, string $table = 'audit_events'): void
    {
        if ($schema->hasTable($table)) {
            return;
        }
        $schema->create($table, function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->string('tenant_id', 64)->nullable()->index();
            $t->string('type', 100)->index();
            $t->string('reference', 191)->nullable()->index();
            $t->string('status', 30)->index();
            $t->json('payload')->nullable();
            $t->longText('raw')->nullable();
            $t->json('result')->nullable();
            $t->string('request_id', 128)->nullable();
            $t->unsignedInteger('created_at');
            $t->unsignedInteger('updated_at');
        });
    }

    /**
     * Stores an event.
     *
     * @param string $type e.g. 'uber.order.created'
     * @param array<mixed>|null $payload parsed data
     * @param string $status e.g. 'received'
     * @param string|null $reference external id (event/order id)
     * @param string|null $raw exact body received
     * @return int id of the stored event
     */
    public static function record(string $type, ?array $payload = null, string $status = 'received', ?string $reference = null, ?string $raw = null): int
    {
        $now = time();
        $context = LogContext::all();
        return (int) self::db()->table(self::$table)->insertGetId([
            'tenant_id' => Tenant::has() ? (string) Tenant::id() : null,
            'type' => $type,
            'reference' => $reference,
            'status' => $status,
            'payload' => $payload === null ? null : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'raw' => $raw,
            'result' => null,
            'request_id' => isset($context['request_id']) ? (string) $context['request_id'] : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Changes the status (and optionally the result) of an event.
     *
     * @param int $id
     * @param string $status e.g. 'processed', 'failed'
     * @param array<mixed>|null $result details of the outcome
     * @return bool false when the event does not exist
     * @throws \LogicException when the event's type is immutable
     */
    public static function update(int $id, string $status, ?array $result = null): bool
    {
        if (self::$immutable !== []) {
            $type = (string) self::db()->table(self::$table)->where('id', $id)->value('type');
            foreach (self::$immutable as $prefix) {
                if ($type !== '' && str_starts_with($type, $prefix)) {
                    throw new \LogicException("Audit events of type '{$type}' can not be updated");
                }
            }
        }
        $values = ['status' => $status, 'updated_at' => time()];
        if ($result !== null) {
            $values['result'] = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        return self::db()->table(self::$table)->where('id', $id)->update($values) > 0;
    }

    /**
     * Returns the connection to use.
     *
     * @return ConnectionInterface
     */
    private static function db(): ConnectionInterface
    {
        return self::$connection ?? Capsule::connection();
    }
}
