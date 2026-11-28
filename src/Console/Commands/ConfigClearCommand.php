<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Config\Config;
use Exhaust\Console\Command;
use Exhaust\Support\Paths;

/**
 * config:clear — removes the cached configuration.
 */
final class ConfigClearCommand extends Command
{
    public string $signature = 'config:clear';
    public string $description = 'Removes the configuration cache';

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $this->info(Config::clear(Paths::storage('cache/config.php')) ? 'Configuration cache cleared.' : 'No configuration cache.');
        return self::SUCCESS;
    }
}
