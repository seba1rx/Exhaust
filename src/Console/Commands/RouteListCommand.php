<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;
use Exhaust\Health\Health;
use Exhaust\Routing\AmbiguityDetector;
use Exhaust\Routing\Router;
use Exhaust\Support\Paths;

/**
 * route:list — prints the routes of config/routes.php.
 *
 * Ambiguous routes are listed too (route:check reports them). The Session
 * column is empty for routes that follow session.default_mode.
 */
final class RouteListCommand extends Command
{
    public string $signature = 'route:list';
    public string $description = 'Lists the registered routes';

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $router = new Router(require Paths::config('routes.php'), checkAmbiguity: false);
        Health::registerRoutes($router, function_exists('app') ? (app()->conf->health ?? null) : null);

        $rows = [];
        foreach ($router->getRoutes() as $method => $routes) {
            foreach ($routes as $name => $route) {
                $middlewares = array_map(
                    static fn ($m): string => is_string($m) ? $m : (is_object($m) ? $m::class : get_debug_type($m)),
                    $route['pipeline'] ?? []
                );
                $rows[] = [$method, $route['path'], $route['type'], $name, AmbiguityDetector::action($route), implode(', ', $middlewares), (string) $route['session']];
            }
        }
        usort($rows, static fn (array $a, array $b): int => [$a[1], $a[0]] <=> [$b[1], $b[0]]);

        $this->table(['Method', 'Path', 'Type', 'Name', 'Action', 'Middleware', 'Session'], $rows);
        return self::SUCCESS;
    }
}
