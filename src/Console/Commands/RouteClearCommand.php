<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;
use Exhaust\Routing\RouteCache;
use Exhaust\Support\Paths;

/**
 * route:clear — deletes storage/cache/routes.php.
 */
final class RouteClearCommand extends Command
{
    public string $signature = 'route:clear';
    public string $description = 'Deletes the route cache';

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $cacheFile = Paths::storage('cache/routes.php');
        $this->info(RouteCache::clear($cacheFile) ? "Route cache cleared: {$cacheFile}" : 'There was no route cache');
        return self::SUCCESS;
    }
}
