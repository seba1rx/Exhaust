<?php

/**
 * Console commands and scheduled tasks of the app (read by bin/engeen).
 */

use Exhaust\Scheduling\Schedule;

return [
    /**
     * Command classes (extending Exhaust\Console\Command) added to the built-in ones.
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
