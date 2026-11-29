<?php

declare(strict_types=1);

namespace tests\Exhaust\Fixtures;

/**
 * Runs PHP code in a fresh process (sessions, headers, the global handler)
 * and returns what it printed as JSON on its last line.
 */
final class Subprocess
{
    /**
     * Runs a script with the package autoloader loaded.
     *
     * @param string $code PHP code without the opening tag; it must end by echoing json_encode(...)
     * @return array<mixed> the decoded last line of stdout
     * @throws \RuntimeException when the process can not start or does not print JSON
     */
    public static function run(string $code): array
    {
        $script = tempnam(sys_get_temp_dir(), 'exhaust-sub-');
        $autoload = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        file_put_contents($script, "<?php\nrequire {$autoload};\n" . $code);

        try {
            $output = self::execute($script);
        } finally {
            unlink($script);
        }

        $lines = array_values(array_filter(explode("\n", trim($output)), static fn (string $l): bool => $l !== ''));
        $decoded = json_decode((string) end($lines), true);
        if (!is_array($decoded)) {
            throw new \RuntimeException("Subprocess did not print JSON:\n" . $output);
        }
        return $decoded;
    }

    /**
     * Executes a script file and captures stdout (stderr is discarded).
     *
     * @param string $script
     * @return string stdout
     * @throws \RuntimeException when the process can not start
     */
    private static function execute(string $script): string
    {
        $command = [PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'display_errors=stderr'];
        $ini = php_ini_loaded_file();
        if ($ini !== false) {
            array_push($command, '-c', $ini);
        }
        $command[] = $script;

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('Subprocess can not be started');
        }
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);
        return $output;
    }
}
