<?php

/**
 * Console commands and scheduled tasks of the app (read by bin/engeen).
 */

use Exhaust\Scheduling\Schedule;

return [
    /**
     * Built-in commands to leave out, as fnmatch() patterns on the command name.
     * Example for an app that manages its schema with another tool:
     *   'disable' => ['migrate', 'migrate:*', 'make:migration', 'db:seed', 'tenancy:audit'],
     */
    'disable' => [],

    /**
     * Command classes (extending Exhaust\Console\Command) added to the built-in ones.
     * A command with the name of a built-in one (e.g. 'migrate') replaces it.
     */
    'commands' => [
        // App\Console\Commands\RefreshTokens::class,
    ],

    /**
     * Scheduled tasks. Run them with one cron entry
     *   * * * * * cd /var/www/html && php bin/engeen schedule:run >> /dev/null 2>&1
     * or a long-running process in the container: php bin/engeen schedule:work
     */
    'schedule' => function (Schedule $schedule): void {
        // $schedule->command('tokens:refresh')->everyMinutes(5)->withoutOverlapping();
        // $schedule->call(fn () => (new Exhaust\Idempotency\DatabaseIdempotencyStore())->prune())->daily()->name('prune-idempotency-keys');
    },
];
