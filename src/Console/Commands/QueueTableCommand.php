<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;
use Exhaust\DB\Migrations\MigrationRunner;

/**
 * queue:table — writes a migration that creates jobs, failed_jobs, idempotency_keys and audit_events.
 */
final class QueueTableCommand extends Command
{
    public string $signature = 'queue:table [--path=]';
    public string $description = 'Creates a migration for the queue, idempotency and audit tables';
    public array $help = ['--path' => 'Migrations directory (defaults to database/migrations)'];

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $dir = $this->option('path') ?: MigrationRunner::defaultPath(function_exists('app') ? (app()->conf->migrations ?? null) : null);
        $file = MakeMigrationCommand::write((string) $dir, 'create_queue_tables', <<<'PHP'
<?php

use Exhaust\DB\Migrations\Migration;
use Exhaust\Idempotency\DatabaseIdempotencyStore;
use Exhaust\Logging\AuditLog;
use Exhaust\Queue\Drivers\DatabaseQueue;

return new class extends Migration {
    public function up(): void
    {
        DatabaseQueue::createTables($this->schema());
        DatabaseIdempotencyStore::createTable($this->schema());
        AuditLog::createTable($this->schema());
    }

    public function down(): void
    {
        $this->schema()->dropIfExists('jobs');
        $this->schema()->dropIfExists('failed_jobs');
        $this->schema()->dropIfExists('idempotency_keys');
        $this->schema()->dropIfExists('audit_events');
    }
};

PHP);
        $this->info("Migration created: {$file}");
        return self::SUCCESS;
    }
}
