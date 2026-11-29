<?php

declare(strict_types=1);

namespace Exhaust\Health;

use Exhaust\Routing\Router;
use Exhaust\Support\Paths;

/**
 * Built-in liveness/readiness endpoints and the registry of readiness checks.
 *
 *   GET /health → 200 {"status":"ok"}  (process is up; touches nothing)
 *   GET /ready  → 200 when every check passes, 503 otherwise, with each result
 *
 * Register checks at bootstrap:
 *   Health::check('queue', fn () => Queue::driver()->size('webhooks') < 10_000 ?: 'backlog too large');
 *
 * A check passes when it returns true (or null); a string or false fails it
 * (the string is the reason); an exception fails it with its message.
 *
 * The routes are added only when the app does not define the same paths, so
 * an app's own /health keeps working. Disable with config "health" => ["enabled" => false].
 */
final class Health
{
    /**
     * Registered checks: name => callable
     * @var array<string, callable(): (bool|string|null)>
     */
    private static array $checks = [];

    /**
     * Whether the default checks were added
     * @var bool
     */
    private static bool $defaultsLoaded = false;

    /**
     * Registers (or replaces) a readiness check.
     *
     * @param string $name shown in the /ready output
     * @param callable(): (bool|string|null) $check
     * @return void the check runs on every /ready call
     */
    public static function check(string $name, callable $check): void
    {
        self::$checks[$name] = $check;
    }

    /**
     * Removes every check, including the defaults (tests).
     *
     * @return void the registry is empty and defaults will not be re-added
     */
    public static function reset(): void
    {
        self::$checks = [];
        self::$defaultsLoaded = true;
    }

    /**
     * Runs every check.
     *
     * @return array{ok: bool, checks: array<string, array{ok: bool, message?: string, ms: float}>}
     */
    public static function run(): array
    {
        self::loadDefaults();

        $ok = true;
        $results = [];
        foreach (self::$checks as $name => $check) {
            $start = microtime(true);
            try {
                $outcome = $check();
                $passed = $outcome === true || $outcome === null;
                $message = is_string($outcome) ? $outcome : null;
            } catch (\Throwable $e) {
                $passed = false;
                $message = $e->getMessage();
            }
            $results[$name] = ['ok' => $passed, 'ms' => round((microtime(true) - $start) * 1000, 2)];
            if ($message !== null && !$passed) {
                $results[$name]['message'] = $message;
            }
            $ok = $ok && $passed;
        }

        return ['ok' => $ok, 'checks' => $results];
    }

    /**
     * Adds the /health and /ready routes to the router.
     *
     * @param Router $router
     * @param object|null $conf the "health" config section (enabled, live_path, ready_path)
     * @return void the routes are added unless disabled or already defined by the app
     */
    public static function registerRoutes(Router $router, ?object $conf = null): void
    {
        if (!($conf->enabled ?? true)) {
            return;
        }

        $router->addRouteIfMissing('GET', 'exhaust.health', [
            'path' => $conf->live_path ?? '/health',
            'class' => HealthController::class,
            'function' => 'live',
            'type' => 'api',
            'session' => 'readonly',
        ]);
        $router->addRouteIfMissing('GET', 'exhaust.ready', [
            'path' => $conf->ready_path ?? '/ready',
            'class' => HealthController::class,
            'function' => 'ready',
            'type' => 'api',
            'session' => 'readonly',
        ]);
    }

    /**
     * Adds the default checks (database when Eloquent is booted, storage writable).
     *
     * @return void the defaults are registered once, without replacing app checks
     */
    private static function loadDefaults(): void
    {
        if (self::$defaultsLoaded) {
            return;
        }
        self::$defaultsLoaded = true;

        if (class_exists(\Illuminate\Database\Capsule\Manager::class)) {
            self::$checks += ['database' => static function (): bool|string {
                try {
                    $connection = \Illuminate\Database\Capsule\Manager::connection();
                } catch (\Throwable) {
                    return true; // Eloquent not configured: nothing to check
                }
                $connection->select('SELECT 1');
                return true;
            }];
        }

        self::$checks += ['storage' => static function (): bool|string {
            $dir = Paths::storage();
            if (!is_dir($dir)) {
                return true;
            }
            return is_writable($dir) ?: "storage directory '{$dir}' is not writable";
        }];
    }
}
