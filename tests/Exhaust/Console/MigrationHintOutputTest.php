<?php

declare(strict_types=1);

namespace tests\Exhaust\Console;

use Exhaust\Console\Command;
use Exhaust\Console\Kernel;
use Exhaust\Exceptions\ErrorResponder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

/** A migration that MySQL refuses with 1419, as MigrationRunner rethrows it */
final class FailingMigrate extends Command
{
    public string $signature = 'migrate:fail';

    protected function handle(): int
    {
        $denied = new \PDOException('SQLSTATE[HY000]: 1419 You do not have the SUPER privilege');
        $denied->errorInfo = ['HY000', 1419, 'You do not have the SUPER privilege'];
        throw new \RuntimeException('CREATE TRIGGER ...', 0, $denied);
    }
}

final class MigrationHintOutputTest extends TestCase
{
    protected function tearDown(): void
    {
        ErrorResponder::reset();
    }

    public function test_the_console_shows_what_to_configure_without_verbose(): void
    {
        ErrorResponder::withoutDefaultReporter();
        $out = new BufferedOutput();

        $kernel = new Kernel();
        $kernel->add(FailingMigrate::class);
        $code = $kernel->call('migrate:fail', [], $out);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('log_bin_trust_function_creators', $out->fetch());
    }
}
