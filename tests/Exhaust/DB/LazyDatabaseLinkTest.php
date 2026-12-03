<?php

declare(strict_types=1);

namespace tests\Exhaust\DB;

use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\Subprocess;

/**
 * App::init() used to connect to the database on every request, even when no route used it:
 * without a database every request logged "PDO E ... Connection refused" (or waited for the
 * connection timeout of an unreachable host). The link now connects on first use.
 *
 * Runs in a subprocess: the handler needs the global app() helper, which must not leak into
 * other tests.
 */
final class LazyDatabaseLinkTest extends TestCase
{
    public function test_the_link_does_not_connect_until_it_is_used(): void
    {
        $out = Subprocess::run(<<<'PHP'
            function app(): Exhaust\App { return Exhaust\App::getInstance(); }
            $log = tempnam(sys_get_temp_dir(), 'exhaust-db-log-');
            ini_set('error_log', $log);
            // port 1 on localhost: refused at once, no timeout
            app()->conf = (object) [
                'debug' => (object) ['backend' => false, 'database' => false],
                'DB' => (object) [
                    'use' => 'main',
                    'environment' => (object) ['main' => (object) [
                        'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1,
                        'user' => 'nobody', 'password' => 'x', 'database' => 'nothing',
                    ]],
                ],
            ];

            $link = Exhaust\App::databaseLink();
            $reflection = new ReflectionClass($link);
            $out = [
                'class' => $link instanceof Exhaust\DB\DBConnection\DatabaseHandler,
                'lazy_before' => $reflection->isUninitializedLazyObject($link),
                'log_before' => (string) file_get_contents($log),
            ];
            $link->link; // first use
            $out['lazy_after'] = $reflection->isUninitializedLazyObject($link);
            $out['log_after'] = (string) file_get_contents($log);
            unlink($log);
            echo "\n" . json_encode($out);
            PHP);

        $this->assertTrue($out['class']);
        $this->assertTrue($out['lazy_before'], 'the constructor (which connects) has not run');
        $this->assertSame('', $out['log_before'], 'no connection attempt before the first use');
        $this->assertFalse($out['lazy_after']);
        $this->assertStringContainsString('PDO E', $out['log_after'], 'the first use connects (refused here, logged as before)');
    }
}
