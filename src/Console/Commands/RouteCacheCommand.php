<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;
use Exhaust\Http\Pipeline;
use Exhaust\Routing\RouteCache;
use Exhaust\Routing\Router;
use Exhaust\Support\Paths;

/**
 * route:cache — compiles config/routes.php into storage/cache/routes.php.
 *
 * Fails (and leaves no cache file) when routes are ambiguous or hold
 * closures/instances, so a broken route file never reaches production cached.
 */
final class RouteCacheCommand extends Command
{
    public string $signature = 'route:cache';
    public string $description = 'Caches the routes (App reads the cache while routes.php is unchanged)';

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $cacheFile = Paths::storage('cache/routes.php');
        RouteCache::clear($cacheFile);

        $aliasesBefore = Pipeline::aliases();
        $compiled = RouteCache::compile(Paths::config('routes.php'));
        $this->warnAboutSideEffects(array_diff_assoc(Pipeline::aliases(), $aliasesBefore));
        $pairs = (new Router($compiled['routes'], checkAmbiguity: false))->ambiguities();
        if ($pairs !== []) {
            $this->error(count($pairs) . " ambiguous route pair(s), routes not cached. Run 'php bin/engeen route:check' for the list");
            return self::FAILURE;
        }

        try {
            RouteCache::write($compiled, $cacheFile);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        foreach (RouteCheckCommand::brokenMiddlewares($compiled['routes']) as [$method, $path, $spec, $error]) {
            $this->warn("{$method} {$path}: middleware '{$spec}' can not be built ({$error})");
        }
        $this->info("Routes cached: {$cacheFile}");
        if (ini_get('opcache.validate_timestamps') === '0') {
            $this->warn('opcache.validate_timestamps=0: restart PHP-FPM/Apache (or reset opcache) so the web server loads the new cache');
        }
        return self::SUCCESS;
    }

    /**
     * Warns about middleware aliases registered inside routes.php: with a
     * fresh cache routes.php does not run, so they would be missing at runtime.
     *
     * @param array<string, string> $aliases aliases added or changed while compiling
     * @return void a warning is written when there are any
     */
    private function warnAboutSideEffects(array $aliases): void
    {
        if ($aliases === []) {
            return;
        }
        $this->warn('routes.php registers middleware aliases (' . implode(', ', array_keys($aliases)) . '). '
            . 'With the route cache routes.php does not run: register them in bootstrap.php');
    }
}
