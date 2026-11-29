<?php

declare(strict_types=1);

namespace tests\Exhaust\Fixtures;

/**
 * Built-in PHP web server (`php -S`) serving a temporary directory, for
 * integration tests that need real HTTP headers and parallel requests.
 */
final class PhpServer
{
    /** @var resource|null */
    private $process = null;

    /**
     * @param string $docroot directory served
     * @param int $port TCP port on 127.0.0.1
     */
    private function __construct(public readonly string $docroot, public readonly int $port)
    {
    }

    /**
     * Creates a docroot with the given files and starts the server on a free port.
     *
     * The docroot also gets preamble.php (autoloader + session save path in
     * the docroot): scripts start with require __DIR__ . '/preamble.php';
     *
     * @param array<string, string> $files file name => contents
     * @param int $workers PHP_CLI_SERVER_WORKERS
     * @return self|null null when the server did not start
     */
    public static function start(array $files, int $workers = 1): ?self
    {
        $docroot = sys_get_temp_dir() . '/exhaust-server-' . bin2hex(random_bytes(4));
        mkdir($docroot . '/sessions', 0775, true);
        $files['preamble.php'] = "<?php\n" . self::preamble($docroot);
        foreach ($files as $name => $contents) {
            file_put_contents($docroot . '/' . $name, $contents);
        }

        $server = new self($docroot, self::freePort());
        $server->process = $server->launch($workers);
        if ($server->waitUntilListening()) {
            return $server;
        }
        $server->stop();
        return null;
    }

    /**
     * PHP that loads the package autoloader and stores sessions in the docroot.
     *
     * @param string $docroot
     * @return string code to put right after the opening tag
     */
    private static function preamble(string $docroot): string
    {
        $autoload = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        $sessions = var_export($docroot . '/sessions', true);
        return "require {$autoload};\nsession_save_path({$sessions});\n";
    }

    /**
     * Returns the URL of a path.
     *
     * @param string $path e.g. /index.php?mode=readonly
     * @return string
     */
    public function url(string $path): string
    {
        return "http://127.0.0.1:{$this->port}{$path}";
    }

    /**
     * Stops the server and deletes the docroot.
     *
     * @return void the process is gone and the files removed
     */
    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->process = null;
        exec('rm -rf ' . escapeshellarg($this->docroot));
    }

    /**
     * Finds a free TCP port.
     *
     * @return int
     */
    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        return $port;
    }

    /**
     * Starts the php -S process.
     *
     * @param int $workers
     * @return resource|false
     */
    private function launch(int $workers)
    {
        $command = [PHP_BINARY, '-d', 'xdebug.mode=off'];
        $ini = php_ini_loaded_file();
        if ($ini !== false) {
            array_push($command, '-c', $ini);
        }
        array_push($command, '-S', '127.0.0.1:' . $this->port, '-t', $this->docroot);

        $env = ['PHP_CLI_SERVER_WORKERS' => (string) $workers] + getenv();
        return proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
    }

    /**
     * Waits up to 5 seconds for the port to accept connections.
     *
     * @return bool
     */
    private function waitUntilListening(): bool
    {
        for ($i = 0; $i < 50; $i++) {
            $connection = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.1);
            if ($connection !== false) {
                fclose($connection);
                return true;
            }
            usleep(100000);
        }
        return false;
    }
}
