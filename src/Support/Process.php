<?php

declare(strict_types=1);

namespace Exhaust\Support;

/**
 * Runs an external program with a time limit and an output limit. No shell is involved: every
 * element of the command reaches the program as one argument.
 *
 *   $result = Process::run(['openssl', 'pkcs12', '-in', $file, '-passin', 'fd:3', '-nodes'],
 *       channels: [3 => $password], timeout: 10);
 *   if (!$result->ok()) { ... $result->stderr, $result->exitCode, $result->timedOut ... }
 */
final class Process
{
    /**
     * Runs a program and waits for it. It is killed (SIGKILL) when it exceeds a limit.
     *
     * @param list<string> $command program and arguments
     * @param string $input written to the program's stdin
     * @param float $timeout seconds
     * @param int $maxOutput bytes of stdout plus stderr
     * @param array<int, string> $channels extra file descriptor (3 or higher) => data the program reads
     *                from it, e.g. a password that must not appear in the process list
     * @param string|null $cwd working directory, null for the current one
     * @param array<string, string>|null $env environment, null to inherit it
     *
     * @return ProcessResult
     *
     * @throws \InvalidArgumentException on a channel below 3
     * @throws \RuntimeException when the program can not be started
     */
    public static function run(
        array $command,
        string $input = '',
        float $timeout = 60.0,
        int $maxOutput = 10_485_760,
        array $channels = [],
        ?string $cwd = null,
        ?array $env = null,
    ): ProcessResult {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        foreach (array_keys($channels) as $fd) {
            if ($fd < 3) {
                throw new \InvalidArgumentException('Extra channels start at file descriptor 3');
            }
            $descriptors[$fd] = ['pipe', 'r'];
        }

        $process = @proc_open($command, $descriptors, $pipes, $cwd, $env);
        if ($process === false) {
            throw new \RuntimeException('Can not run ' . ($command[0] ?? 'an empty command'));
        }

        $writes = [0 => $input] + $channels;
        foreach ($pipes as $fd => $pipe) {
            stream_set_blocking($pipe, false);
            if (($writes[$fd] ?? null) === '') {
                fclose($pipe);
                unset($pipes[$fd], $writes[$fd]);
            }
        }

        $output = [1 => '', 2 => ''];
        $timedOut = $truncated = false;
        $exitCode = null;
        $deadline = microtime(true) + $timeout;

        while (true) {
            if ($exitCode === null) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $exitCode = $status['exitcode'];
                }
            }
            if ($exitCode !== null && $pipes === []) {
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = $exitCode === null;
                break;
            }

            $read = array_values(array_intersect_key($pipes, $output));
            $write = array_values(array_intersect_key($pipes, $writes));
            $except = null;
            if ($read === [] && $write === []) {
                usleep(5_000);
                continue;
            }
            $ready = @stream_select($read, $write, $except, 0, 50_000);
            if ($ready === false) {
                continue;
            }
            // it ended and nothing is left to read (a grandchild may keep the pipes open)
            if ($ready === 0 && $exitCode !== null) {
                break;
            }

            foreach ($write as $pipe) {
                $fd = array_search($pipe, $pipes, true);
                $sent = @fwrite($pipe, substr($writes[$fd], 0, 65_536));
                $writes[$fd] = $sent === false ? '' : substr($writes[$fd], $sent);
                if ($writes[$fd] === '') {
                    fclose($pipe);
                    unset($pipes[$fd], $writes[$fd]);
                }
            }
            foreach ($read as $pipe) {
                $fd = array_search($pipe, $pipes, true);
                $chunk = (string) fread($pipe, 65_536);
                $room = $maxOutput - strlen($output[1]) - strlen($output[2]);
                $output[$fd] .= substr($chunk, 0, max(0, $room));
                if (strlen($chunk) > $room) {
                    $truncated = true;
                    break 2;
                }
                if ($chunk === '' && feof($pipe)) {
                    fclose($pipe);
                    unset($pipes[$fd]);
                }
            }
        }

        if ($exitCode === null) {
            proc_terminate($process, 9);
        }
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);

        return new ProcessResult($timedOut || $truncated ? -1 : (int) $exitCode, $output[1], $output[2], $timedOut, $truncated);
    }
}
