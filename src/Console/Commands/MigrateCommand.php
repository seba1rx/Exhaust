<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;
use Exhaust\DB\Migrations\MigrationRunner;

/**
 * migrate — runs pending migrations.
 */
final class MigrateCommand extends Command
{
    public string $signature = 'migrate [--path=] [--pretend]';
    public string $description = 'Runs the pending migrations';
    public array $help = ['--path' => 'Migrations directory', '--pretend' => 'Show nothing is run (dry run)'];

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $ran = MigrationCommands::runner($this->option('path'))->migrate((bool) $this->option('pretend'));
        if ($ran === []) {
            $this->info('Nothing to migrate.');
            return self::SUCCESS;
        }
        foreach ($ran as $name) {
            $this->line("Migrated: {$name}");
        }
        return self::SUCCESS;
    }
}
