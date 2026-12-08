<?php

declare(strict_types=1);

namespace tests\Exhaust\DB;

use Exhaust\DB\Migrations\MigrationRunner;
use PHPUnit\Framework\TestCase;

final class MigrationHintTest extends TestCase
{
    public function test_error_1419_says_what_to_configure(): void
    {
        $denied = new \PDOException('SQLSTATE[HY000]: 1419 You do not have the SUPER privilege');
        $denied->errorInfo = ['HY000', 1419, 'You do not have the SUPER privilege'];

        $this->assertStringContainsString('log_bin_trust_function_creators', MigrationRunner::hint(new \RuntimeException('wrapped', 0, $denied)));
        $this->assertNull(MigrationRunner::hint(new \RuntimeException('other')));
    }
}
