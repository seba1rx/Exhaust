<?php

declare(strict_types=1);

namespace tests\Exhaust\Session;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\PhpServer;

/**
 * Four parallel requests of one user against `php -S` with four workers:
 * write routes wait for the session lock one after the other, read-only
 * routes release it and run in parallel.
 */
#[Group('integration')]
final class SessionConcurrencyTest extends TestCase
{
    private const SCRIPT = <<<'PHP'
        <?php
        require __DIR__ . '/preamble.php';
        ob_start();
        $session = new Exhaust\Session\ExhaustSessionAdmin(['sessionLifetime' => 3600]);
        $session->activateSession();
        if (($_GET['mode'] ?? '') === 'readonly') {
            $session->release();
        }
        usleep(1000000);
        ob_end_flush();
        echo 'ok';
        PHP;

    private ?PhpServer $server = null;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || !extension_loaded('curl')) {
            $this->markTestSkipped('Needs Linux (PHP_CLI_SERVER_WORKERS) and ext-curl');
        }
        $this->server = PhpServer::start(['index.php' => self::SCRIPT], 4);
        if ($this->server === null) {
            $this->markTestSkipped('php -S did not start');
        }
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
    }

    private function sessionCookie(): string
    {
        $handle = curl_init($this->server->url('/index.php?mode=readonly'));
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true]);
        $response = (string) curl_exec($handle);
        preg_match('/^Set-Cookie:\s*(SESSION=[^;]+)/mi', $response, $m);
        return $m[1] ?? '';
    }

    private function parallel(string $mode, string $cookie): float
    {
        $multi = curl_multi_init();
        $handles = [];
        $start = microtime(true);
        // starts are 100 ms apart: a php -S worker accepts every connection already queued, and
        // simultaneous requests would pile up on one worker whatever the session does
        for ($i = 0; $i < 4; $i++) {
            $handle = curl_init($this->server->url("/index.php?mode={$mode}"));
            curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => $cookie, CURLOPT_TIMEOUT => 20]);
            curl_multi_add_handle($multi, $handle);
            $handles[] = $handle;
            $until = $start + ($i + 1) * 0.1;
            do {
                curl_multi_exec($multi, $running);
                curl_multi_select($multi, 0.01);
            } while (microtime(true) < $until);
        }

        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.05);
        } while ($running > 0);
        $elapsed = microtime(true) - $start;

        foreach ($handles as $handle) {
            $this->assertSame('ok', curl_multi_getcontent($handle));
            curl_multi_remove_handle($multi, $handle);
        }
        curl_multi_close($multi);
        return $elapsed;
    }

    public function test_readonly_requests_run_in_parallel_and_write_requests_queue(): void
    {
        $cookie = $this->sessionCookie();
        $this->assertNotSame('', $cookie, 'the server must hand out a session cookie');

        $readonly = $this->parallel('readonly', $cookie);
        $write = $this->parallel('write', $cookie);

        fwrite(STDERR, sprintf("\n[session] 4 parallel readonly: %.2fs, write: %.2fs\n", $readonly, $write));
        $this->assertLessThan(2.5, $readonly, "readonly took {$readonly}s");
        $this->assertGreaterThanOrEqual(3.5, $write, "write took {$write}s");
    }
}
