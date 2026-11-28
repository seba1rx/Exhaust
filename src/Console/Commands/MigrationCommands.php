<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\DB\Migrations\MigrationRunner;
use Exhaust\Support\Paths;

/**
 * Shared helper of the migrate:* commands.
 */
final class MigrationCommands
{
    /**
     * Builds the runner for the --path option or the configured default.
     *
     * @param mixed $path value of --path (relative to the app root) or null
     * @return MigrationRunner
     */
    public static function runner(mixed $path): MigrationRunner
    {
        $dir = is_string($path) && $path !== ''
            ? (str_starts_with($path, '/') ? $path : Paths::base($path))
            : MigrationRunner::defaultPath(function_exists('app') ? (app()->conf->migrations ?? null) : null);
        return new MigrationRunner($dir);
    }
}
