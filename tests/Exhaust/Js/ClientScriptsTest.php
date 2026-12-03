<?php

declare(strict_types=1);

namespace tests\Exhaust\Js;

use PHPUnit\Framework\TestCase;

/**
 * Runs the unit tests of the client scripts (tests/js, node:test) so the suite covers
 * engeen.js and its dialog drivers. Needs Node.js 18 or later on the PATH.
 */
final class ClientScriptsTest extends TestCase
{
    public function test_the_client_script_tests_pass(): void
    {
        exec('command -v node', $found, $code);
        if ($code !== 0) {
            $this->markTestSkipped('Node.js is not installed: the client scripts were NOT verified');
        }

        $dir = dirname(__DIR__, 2) . '/js';
        exec('node --test ' . escapeshellarg($dir) . ' 2>&1', $output, $code);

        $this->assertSame(0, $code, "node --test failed:\n" . implode("\n", $output));
    }
}
