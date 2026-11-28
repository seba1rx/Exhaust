<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;

/**
 * db:seed — runs a seeder class (any class with a run() method).
 */
final class SeedCommand extends Command
{
    public string $signature = 'db:seed [--class=]';
    public string $description = 'Seeds the database';
    public array $help = ['--class' => 'Seeder class to run'];
    public array $defaults = ['class' => 'Database\\Seeders\\DatabaseSeeder'];

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $class = (string) $this->option('class');
        if (!class_exists($class) || !method_exists($class, 'run')) {
            $this->error("Seeder {$class} not found or has no run() method.");
            return self::FAILURE;
        }
        (new $class())->run();
        $this->info("Seeded: {$class}");
        return self::SUCCESS;
    }
}
