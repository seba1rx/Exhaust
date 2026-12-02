<?php

declare(strict_types=1);

namespace tests\Exhaust\Exceptions;

use Exhaust\App;
use Exhaust\Console\Command;
use Exhaust\Console\Kernel;
use Exhaust\Exceptions\ErrorResponder;
use Exhaust\Exceptions\NotFoundHttpException;
use Exhaust\Exceptions\SafeMessage;
use Exhaust\Request\Request;
use Exhaust\Response\Response;
use Exhaust\Routing\Route;
use Exhaust\Routing\Router;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use tests\Exhaust\Fixtures\Subprocess;

final class FailingQueryCommand extends Command
{
    public string $signature = 'app:fail';

    protected function handle(): int
    {
        throw ErrorReportingTest::queryException();
    }
}

final class HookTestController
{
    public function boom(): never
    {
        throw new \RuntimeException('internal');
    }

    public function ok(): Response
    {
        return Response::json(['ok' => true]);
    }
}

final class ErrorReportingTest extends TestCase
{
    private string $log;
    private string|false $previousLog = false;

    protected function setUp(): void
    {
        $this->log = tempnam(sys_get_temp_dir(), 'exhaust-log-');
        ErrorResponder::reset();
    }

    protected function tearDown(): void
    {
        ErrorResponder::reset();
        if ($this->previousLog !== false) {
            ini_set('error_log', (string) $this->previousLog);
        }
        unlink($this->log);
        (new \ReflectionProperty(App::class, 'responseHooks'))->setValue(App::getInstance(), []);
    }

    /**
     * A query error carrying a password hash in its bindings, as Illuminate builds it.
     *
     * @return QueryException
     */
    public static function queryException(): QueryException
    {
        $pdo = new \PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'ana@x.cl' for key 'users.email'");
        $pdo->errorInfo = ['23000', 1062, "Duplicate entry 'ana@x.cl' for key 'users.email'"];
        return new QueryException('mysql', 'insert into users (email, password) values (?, ?)', ['ana@x.cl', '$2y$12$secrethash'], $pdo);
    }

    /**
     * Sends error_log() to the test file. PHPUnit 12 redirects error_log for every test, after setUp().
     */
    private function captureLog(): void
    {
        $this->previousLog = ini_set('error_log', $this->log);
    }

    private function logged(): string
    {
        return (string) file_get_contents($this->log);
    }

    public function test_safe_message_drops_sql_bindings_and_values(): void
    {
        $e = self::queryException();
        $this->assertStringContainsString('secrethash', $e->getMessage(), 'precondition: the raw message leaks');

        $safe = SafeMessage::of($e);

        $this->assertSame("QueryException [23000]: Duplicate entry '?' for key 'users.email'", $safe);
        $this->assertSame('RuntimeException: plain', SafeMessage::of(new \RuntimeException('plain')));
    }

    public function test_default_reporter_logs_the_safe_message(): void
    {
        $this->captureLog();
        ErrorResponder::report(self::queryException(), Request::create('POST', '/users'));

        $this->assertStringContainsString("POST /users → QueryException [23000]: Duplicate entry '?'", $this->logged());
        $this->assertStringNotContainsString('secrethash', $this->logged());
        $this->assertStringNotContainsString('ana@x.cl', $this->logged());
    }

    public function test_reporters_add_up_and_one_failing_does_not_stop_the_others(): void
    {
        $this->captureLog();
        $calls = [];
        ErrorResponder::addReporter(function () use (&$calls) { $calls[] = 'a'; throw new \LogicException('broken'); });
        ErrorResponder::addReporter(function (\Throwable $e, Request $r, array $context) use (&$calls) { $calls[] = 'b:' . $context['user']; });
        ErrorResponder::withContext(fn () => ['user' => 7]);

        ErrorResponder::report(new \RuntimeException('x'));

        $this->assertSame(['a', 'b:7'], $calls);
        $this->assertStringContainsString('RuntimeException: x', $this->logged(), 'the default reporter still runs');
        $this->assertStringContainsString('{"user":7}', $this->logged());
        $this->assertStringContainsString('Error reporter failed: LogicException: broken', $this->logged());
    }

    public function test_dont_report_and_without_default_reporter(): void
    {
        $this->captureLog();
        $calls = 0;
        ErrorResponder::addReporter(function () use (&$calls) { $calls++; });
        ErrorResponder::dontReport(NotFoundHttpException::class);
        ErrorResponder::withoutDefaultReporter();

        ErrorResponder::report(new NotFoundHttpException());
        ErrorResponder::report(new \RuntimeException('y'));

        $this->assertSame(1, $calls);
        $this->assertSame('', $this->logged());
    }

    public function test_report_using_still_replaces_everything(): void
    {
        $this->captureLog();
        $calls = [];
        ErrorResponder::addReporter(function () use (&$calls) { $calls[] = 'added'; });
        ErrorResponder::reportUsing(function () use (&$calls) { $calls[] = 'only'; });

        ErrorResponder::report(new \RuntimeException('z'));

        $this->assertSame(['only'], $calls);
        $this->assertSame('', $this->logged());

        ErrorResponder::reportUsing(null);
        ErrorResponder::report(new \RuntimeException('back'));
        $this->assertStringContainsString('RuntimeException: back', $this->logged());
    }

    public function test_server_errors_answered_by_respond_are_reported(): void
    {
        $reported = [];
        ErrorResponder::addReporter(function (\Throwable $e) use (&$reported) { $reported[] = $e::class; });

        ErrorResponder::respond(new \RuntimeException('500'), Request::create('GET', '/'));
        ErrorResponder::respond(new NotFoundHttpException(), Request::create('GET', '/'));

        $this->assertSame([\RuntimeException::class], $reported);
    }

    public function test_php_warnings_become_exceptions_except_silenced_and_deprecations(): void
    {
        $result = Subprocess::run(<<<'PHP'
            ini_set('error_log', '/dev/null');
            Exhaust\Exceptions\ErrorResponder::convertPhpErrors();
            $out = [];
            try { $a = []; $a['missing']; $out[] = 'no exception'; } catch (ErrorException $e) { $out[] = 'warning: ' . $e->getMessage(); }
            $silenced = @file_get_contents('/no/such/file');
            $out[] = $silenced === false ? 'silenced ok' : 'silenced broke';
            try { trigger_error('old api', E_USER_DEPRECATED); $out[] = 'deprecation logged'; } catch (ErrorException) { $out[] = 'deprecation thrown'; }
            echo json_encode($out);
            PHP);

        $this->assertSame(['warning: Undefined array key "missing"', 'silenced ok', 'deprecation logged'], $result);
    }

    public function test_warns_once_when_an_own_exception_handler_is_bypassed(): void
    {
        $result = Subprocess::run(<<<'PHP'
            $log = tempnam(sys_get_temp_dir(), 'w');
            ini_set('error_log', $log);
            set_exception_handler(fn () => null);
            Exhaust\Exceptions\ErrorResponder::warnIfHandlerIsBypassed();
            Exhaust\Exceptions\ErrorResponder::warnIfHandlerIsBypassed();
            $warned = substr_count((string) file_get_contents($log), 'own exception handler');
            Exhaust\Exceptions\ErrorResponder::reset();
            Exhaust\Exceptions\ErrorResponder::addReporter(fn () => null);
            Exhaust\Exceptions\ErrorResponder::warnIfHandlerIsBypassed();
            echo json_encode(['warned' => $warned, 'after_reporter' => substr_count((string) file_get_contents($log), 'own exception handler')]);
            unlink($log);
            PHP);

        $this->assertSame(['warned' => 1, 'after_reporter' => 1], $result);
    }

    public function test_console_prints_the_safe_message_and_reports(): void
    {
        $this->captureLog();
        $kernel = (new Kernel())->add(FailingQueryCommand::class);
        $output = new BufferedOutput();

        $code = $kernel->call('app:fail', [], $output);
        $text = $output->fetch();

        $this->assertSame(1, $code);
        $this->assertStringContainsString("QueryException [23000]: Duplicate entry '?'", $text);
        $this->assertStringNotContainsString('secrethash', $text . $this->logged());
        $this->assertStringContainsString('QueryException [23000]', $this->logged());
    }

    public function test_response_hooks_see_and_may_replace_every_response(): void
    {
        $this->captureLog();
        $routes = new Route();
        $routes->get('/ok', [HookTestController::class, 'ok'])->api()->name('ok');
        $routes->get('/boom', [HookTestController::class, 'boom'])->api()->name('boom');
        $app = App::getInstance();
        $app->conf = (object) ['debug' => (object) ['backend' => false], 'exception' => (object) ['show_trace' => false]];
        $app->router = new Router($routes->all());
        $app->sessionManager = null;

        $seen = [];
        $app->onResponse(function (Response $response, Request $request) use (&$seen) { $seen[] = $request->uri->path . ':' . $response->getStatus(); return null; });
        $app->onResponse(fn (Response $r) => $r->getStatus() >= 500 ? Response::text('replaced', 503) : null);
        $app->onResponse(fn () => throw new \LogicException('hook broke'));

        $app->request = Request::create('GET', '/ok');
        $this->assertSame(200, $app->handle()->getStatus());
        $app->request = Request::create('GET', '/boom');
        $replaced = $app->handle();

        $this->assertSame(['/ok:200', '/boom:500'], $seen);
        $this->assertSame([503, 'replaced'], [$replaced->getStatus(), $replaced->getBody()]);
        $this->assertStringContainsString('LogicException: hook broke', $this->logged());
    }
}
