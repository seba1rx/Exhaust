<?php

declare(strict_types=1);

namespace tests\Exhaust\Support;

use Exhaust\Support\Process;
use PHPUnit\Framework\TestCase;

final class ProcessTest extends TestCase
{
    private static function php(string $code): array
    {
        return [PHP_BINARY, '-n', '-r', $code];
    }

    public function test_stdin_stdout_stderr_and_exit_code(): void
    {
        $result = Process::run(self::php('echo strtoupper(stream_get_contents(STDIN)); fwrite(STDERR, "warn"); exit(3);'), 'abc');

        $this->assertSame(['ABC', 'warn', 3], [$result->stdout, $result->stderr, $result->exitCode]);
        $this->assertFalse($result->ok());
        $this->assertFalse($result->timedOut);
    }

    public function test_arguments_are_not_read_by_a_shell(): void
    {
        $result = Process::run([PHP_BINARY, '-n', '-r', 'echo $argv[1];', '--', '$(id); a b']);

        $this->assertSame('$(id); a b', $result->stdout);
        $this->assertTrue($result->ok());
    }

    public function test_extra_channels_carry_secrets_outside_the_command_line(): void
    {
        $result = Process::run(self::php('echo stream_get_contents(fopen("php://fd/3", "r"));'), channels: [3 => 'pass phrase']);

        $this->assertSame('pass phrase', $result->stdout);
    }

    public function test_large_input_and_output_do_not_deadlock(): void
    {
        $data = str_repeat('x', 3_000_000);

        $result = Process::run(self::php('while (!feof(STDIN)) { echo fread(STDIN, 8192); }'), $data, timeout: 20, maxOutput: 4_000_000);

        $this->assertSame(strlen($data), strlen($result->stdout));
    }

    public function test_a_slow_process_is_killed(): void
    {
        $start = microtime(true);

        $result = Process::run(self::php('echo "started"; sleep(30);'), timeout: 0.5);

        $this->assertTrue($result->timedOut);
        $this->assertFalse($result->ok());
        $this->assertSame('started', $result->stdout);
        $this->assertLessThan(5, microtime(true) - $start);
    }

    public function test_output_is_capped(): void
    {
        $result = Process::run(self::php('while (true) { echo str_repeat("x", 8192); }'), timeout: 20, maxOutput: 1000);

        $this->assertTrue($result->truncated);
        $this->assertFalse($result->ok());
        $this->assertSame(1000, strlen($result->stdout));
    }

    public function test_a_child_that_does_not_read_its_input_is_fine(): void
    {
        $result = Process::run(self::php('exit(0);'), str_repeat('x', 1_000_000), timeout: 10);

        $this->assertSame(0, $result->exitCode);
    }

    public function test_a_missing_binary_fails(): void
    {
        $this->expectException(\RuntimeException::class);

        Process::run(['/nonexistent-binary']);
    }
}
