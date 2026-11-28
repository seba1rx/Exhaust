<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Config\Config;
use Exhaust\Console\Command;
use Exhaust\Support\Paths;

/**
 * config:cache — writes config/config.php (with the current .env values) to storage/cache/config.php.
 */
final class ConfigCacheCommand extends Command
{
    public string $signature = 'config:cache';
    public string $description = 'Caches the configuration (load it with Config::load() in bootstrap.php)';

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $cache = Paths::storage('cache/config.php');
        Config::clear($cache);
        Config::cache(Config::load(Paths::config('config.php')), $cache);
        $this->info("Configuration cached: {$cache}");
        return self::SUCCESS;
    }
}
