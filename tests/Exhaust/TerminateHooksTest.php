<?php

declare(strict_types=1);

namespace tests\Exhaust;

use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\Subprocess;

/**
 * app()->onTerminate(): hooks that run after run() sent the response. In a subprocess, because
 * run() sends output and closes the session.
 */
final class TerminateHooksTest extends TestCase
{
    private const APP = <<<'PHP'
        function app(): Exhaust\App { return Exhaust\App::getInstance(); }
        ini_set('error_log', '/dev/null');
        final class TerminateController
        {
            public function ok(): Exhaust\Response\Response { $_SESSION['seen'] = true; return Exhaust\Response\Response::text('BODY'); }
        }
        $routes = new Exhaust\Routing\Route();
        $routes->get('/t', [TerminateController::class, 'ok'])->api()->name('t');
        $app = app();
        $app->conf = (object) ['debug' => (object) ['backend' => false], 'exception' => (object) ['show_trace' => false]];
        $app->router = new Exhaust\Routing\Router($routes->all());
        $app->sessionManager = null;
        session_save_path(sys_get_temp_dir());
        session_start();
        $app->request = Exhaust\Request\Request::create('GET', '/t');
        PHP;

    public function test_hooks_run_after_the_response_once_in_order_and_survive_a_failing_one(): void
    {
        $result = Subprocess::run(self::APP . <<<'PHP'
            $out = [];
            $app->onTerminate(function (Exhaust\Response\Response $response, Exhaust\Request\Request $request) use (&$out): void {
                $out[] = [$response->getStatus(), $response->getBody(), (string) $request->uri->path, headers_sent(), session_status() === PHP_SESSION_ACTIVE];
            });
            $app->onTerminate(fn () => throw new LogicException('hook broke'));
            $app->onTerminate(function () use (&$out): void { $out[] = 'after the failing hook'; });
            $app->run();
            $app->terminate(Exhaust\Response\Response::text('again'));
            $out[] = 'end';
            $stored = session_id();
            session_start(['read_and_close' => true]);
            $out[] = $_SESSION['seen'] ?? false;
            session_id($stored);
            echo "\n" . json_encode($out);
            PHP);

        $this->assertSame([
            [200, 'BODY', '/t', true, false],   // sent before the hook; session written and closed
            'after the failing hook',
            'end',                              // terminate() again: hooks run once
            true,                               // the controller's session write was kept
        ], $result);
    }

    public function test_a_releasable_session_manager_is_released_after_the_response_and_before_the_hooks(): void
    {
        $result = Subprocess::run(self::APP . <<<'PHP'
            final class ReleasableFake implements Exhaust\Contracts\ReleasableSessionBlueprint
            {
                /** @var list<string> */
                public static array $log = [];
                private bool $released = false;
                public function release(): void { self::$log[] = 'release, headers sent: ' . json_encode(headers_sent()); $this->released = true; }
                public function reopen(): void { $this->released = false; }
                public function write(callable $callback): mixed { return $callback(); }
                public function isReleased(): bool { return $this->released; }
                public function modifiedWhileReleased(): bool { return false; }
            }
            $app->sessionManager = new ReleasableFake();
            $app->onTerminate(function () use ($app): void {
                ReleasableFake::$log[] = 'hook, released: ' . json_encode($app->sessionManager->isReleased());
            });
            $app->run();
            echo "\n" . json_encode(ReleasableFake::$log);
            PHP);

        // the manager releases the session (not session_write_close()), after the response was sent
        $this->assertSame('hook, released: true', end($result));
        $this->assertContains('release, headers sent: true', $result);
        $this->assertLessThan(
            array_search('hook, released: true', $result, true),
            array_search('release, headers sent: true', $result, true),
        );
    }

    public function test_a_hook_may_register_another_one(): void
    {
        $result = Subprocess::run(self::APP . <<<'PHP'
            $out = [];
            $app->onTerminate(function () use ($app, &$out): void {
                $out[] = 'first';
                $app->onTerminate(function () use (&$out): void { $out[] = 'registered by the first'; });
            });
            $app->onTerminate(function () use (&$out): void { $out[] = 'second'; });
            $app->run();
            echo "\n" . json_encode($out);
            PHP);

        $this->assertSame(['first', 'second', 'registered by the first'], $result);
    }

    public function test_a_transaction_left_open_is_rolled_back_before_the_hooks(): void
    {
        $host = getenv('EXHAUST_TEST_DB_HOST');
        if ($host === false || $host === '') {
            $this->markTestSkipped('Set EXHAUST_TEST_DB_HOST (and friends) to run it against MySQL');
        }
        $result = Subprocess::run(self::APP . <<<'PHP'
            $capsule = new Illuminate\Database\Capsule\Manager();
            $capsule->addConnection([
                'driver' => 'mysql', 'host' => getenv('EXHAUST_TEST_DB_HOST'), 'port' => getenv('EXHAUST_TEST_DB_PORT') ?: '3306',
                'database' => '', 'username' => getenv('EXHAUST_TEST_DB_USERNAME') ?: 'root', 'password' => getenv('EXHAUST_TEST_DB_PASSWORD') ?: '',
            ]);
            $capsule->setAsGlobal();
            $db = $capsule->getConnection();
            $db->beginTransaction();   // what a controller that threw before commit() leaves behind
            $out = [];
            $app->onTerminate(function () use ($db, &$out): void { $out[] = [$db->transactionLevel(), $db->getPdo()->inTransaction()]; });
            $app->run();
            echo "\n" . json_encode($out);
            PHP);

        $this->assertSame([[0, false]], $result);
    }

    public function test_without_hooks_run_leaves_the_session_and_the_request_as_before(): void
    {
        $result = Subprocess::run(self::APP . <<<'PHP'
            $app->run();
            echo "\n" . json_encode(['session_active' => session_status() === PHP_SESSION_ACTIVE]);
            PHP);

        $this->assertSame(['session_active' => true], $result);
    }
}
