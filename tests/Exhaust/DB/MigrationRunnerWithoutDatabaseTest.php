<?php

declare(strict_types=1);

namespace tests\Exhaust\DB;

use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\Subprocess;

/**
 * migrate without a configured database printed "Call to a member function getConnection()
 * on null" (Capsule not booted). It now says what is missing.
 *
 * Subprocess: Capsule keeps a global instance, which other tests may set.
 */
final class MigrationRunnerWithoutDatabaseTest extends TestCase
{
    public function test_without_eloquent_the_runner_explains_that_a_database_is_needed(): void
    {
        $out = Subprocess::run(<<<'PHP'
            try {
                new Exhaust\DB\Migrations\MigrationRunner(sys_get_temp_dir());
                $out = ['threw' => null];
            } catch (Throwable $e) {
                $out = ['threw' => $e::class, 'message' => $e->getMessage()];
            }
            echo "\n" . json_encode($out);
            PHP);

        $this->assertSame(\Exhaust\Exceptions\LogicException::class, $out['threw']);
        $this->assertStringContainsString('No database connection', $out['message']);
    }
}
