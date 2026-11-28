<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;
use Exhaust\Health\Health;
use Exhaust\Routing\Router;
use Exhaust\Support\Paths;

/**
 * route:list — prints the routes of config/routes.php.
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
        $router = new Router(require Paths::config('routes.php'));
        Health::registerRoutes($router, function_exists('app') ? (app()->conf->health ?? null) : null);

        $rows = [];
        foreach ($router->getRoutes() as $method => $routes) {
            foreach ($routes as $name => $route) {
                $action = $route['class'] . ($route['function'] ? '@' . $route['function'] : '');
                $middlewares = array_map(
                    static fn ($m): string => is_string($m) ? $m : (is_object($m) ? $m::class : get_debug_type($m)),
                    $route['pipeline'] ?? []
                );
                $rows[] = [$method, $route['path'], $route['type'], $name, $action, implode(', ', $middlewares)];
            }
        }
        usort($rows, static fn (array $a, array $b): int => [$a[1], $a[0]] <=> [$b[1], $b[0]]);
        $this->table(['Method', 'Path', 'Type', 'Name', 'Action', 'Middleware'], $rows);
        return self::SUCCESS;
    }
}
