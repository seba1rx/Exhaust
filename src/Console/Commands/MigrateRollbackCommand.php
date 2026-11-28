<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;

/**
 * migrate:rollback — reverts the last batch (or N steps).
 */
final class MigrateRollbackCommand extends Command
{
    public string $signature = 'migrate:rollback [--step=] [--path=]';
    public string $description = 'Reverts the last batch of migrations';
    public array $help = ['--step' => 'Number of migrations to revert instead of the last batch', '--path' => 'Migrations directory'];
    public array $defaults = ['step' => '0'];

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $reverted = MigrationCommands::runner($this->option('path'))->rollback((int) $this->option('step'));
        if ($reverted === []) {
            $this->info('Nothing to roll back.');
            return self::SUCCESS;
        }
        foreach ($reverted as $name) {
            $this->line("Rolled back: {$name}");
        }
        return self::SUCCESS;
    }
}
