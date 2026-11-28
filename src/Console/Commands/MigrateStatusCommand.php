<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;

/**
 * migrate:status — shows which migrations ran.
 */
final class MigrateStatusCommand extends Command
{
    public string $signature = 'migrate:status [--path=]';
    public string $description = 'Shows the status of each migration';
    public array $help = ['--path' => 'Migrations directory'];

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $rows = array_map(
            static fn (array $m): array => [$m['name'], $m['ran'] ? 'Ran' : 'Pending', $m['batch'] ?? ''],
            MigrationCommands::runner($this->option('path'))->status()
        );
        if ($rows === []) {
            $this->info('No migrations found.');
            return self::SUCCESS;
        }
        $this->table(['Migration', 'Status', 'Batch'], $rows);
        return self::SUCCESS;
    }
}
