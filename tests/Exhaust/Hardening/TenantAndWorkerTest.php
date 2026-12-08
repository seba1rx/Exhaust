<?php

declare(strict_types=1);

namespace tests\Exhaust\Hardening;

use Exhaust\Cache\ArrayCache;
use Exhaust\Exceptions\TooManyRequestsHttpException;
use Exhaust\Http\Middleware\RateLimit;
use Exhaust\Http\Pipeline;
use Exhaust\Cache\Cache;
use Exhaust\Logging\LogContext;
use Exhaust\Queue\Drivers\MemoryQueue;
use Exhaust\Queue\Queue;
use Exhaust\Queue\Worker;
use Exhaust\Request\Request;
use Exhaust\Tenancy\Tenant;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use tests\Exhaust\Fixtures\ContextJob;

final class TenantAndWorkerTest extends TestCase
{
    protected function tearDown(): void
    {
        Tenant::forgetListeners();
        Tenant::clear();
        LogContext::clear();
        Queue::use(null);
        Cache::use(null);
    }

    public function test_listeners_see_every_change_of_tenant(): void
    {
        $seen = [];
        Tenant::onChange(function (int|string|null $id, int|string|null $previous) use (&$seen): void {
            $seen[] = [$previous, $id];
        });

        Tenant::set(1);
        Tenant::set(1);                                   // no change, no call
        Tenant::run(2, fn () => Tenant::run(2, fn () => null));
        try {
            Tenant::run(3, function (): never {
                throw new \RuntimeException('x');
            });
        } catch (\RuntimeException) {
        }
        Tenant::clear();

        $this->assertSame([[null, 1], [1, 2], [2, 1], [1, 3], [3, 1], [1, null]], $seen);
    }

    public function test_a_failing_listener_does_not_leave_the_new_tenant_active(): void
    {
        Tenant::set(1);
        Tenant::onChange(function (int|string|null $id): void {
            if ($id === 2) {
                throw new \RuntimeException('can not switch');
            }
        });
        $ran = false;
        try {
            Tenant::run(2, function () use (&$ran): void {
                $ran = true;
            });
            $this->fail('the error of the listener must reach the caller');
        } catch (\RuntimeException) {
        }
        $this->assertFalse($ran, 'fail closed: the work does not run without its database context');
        $this->assertSame(1, Tenant::id());

        try {
            Tenant::set(2);
        } catch (\RuntimeException) {
        }
        $this->assertSame(1, Tenant::id());
    }

    public function test_the_worker_restores_the_log_context_and_names_the_tenant(): void
    {
        $driver = new MemoryQueue();
        Queue::use($driver);
        LogContext::set('process', 'worker');
        $logger = new class extends AbstractLogger {
            /** @var list<array{0: string, 1: array<mixed>}> */
            public array $lines = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->lines[] = [(string) $message, $context];
            }
        };
        Tenant::run(7, fn () => Queue::push(new ContextJob(fail: true)));

        (new Worker($driver, $logger))->runNextJob(['default']);

        $this->assertSame(['process' => 'worker'], LogContext::all(), 'what the job added is gone');
        [$message, $context] = $logger->lines[0];
        $this->assertSame('Job moved to failed jobs', $message);
        $this->assertSame(7, $context['tenant']);
        $this->assertStringNotContainsString('s3cr3t', $context['error'], 'database errors are logged without values');
    }

    public function test_log_context_fields_leave_the_tenant_out(): void
    {
        LogContext::set('a', 1);
        Tenant::set(5);

        $this->assertSame(['a' => 1], LogContext::fields());
        $this->assertSame(['a' => 1, 'tenant' => 5], LogContext::all());
        LogContext::replace(['b' => 2]);
        $this->assertSame(['b' => 2], LogContext::fields());
    }

    public function test_a_named_rate_limit_has_its_own_budget(): void
    {
        Cache::use(new ArrayCache());
        $request = Request::create('GET', '/x');
        $ok = static fn (): string => 'ok';

        $this->assertSame('ok', (new RateLimit(1, 60, 'by-key'))->handle($request, $ok));
        $this->assertSame('ok', (new RateLimit(1, 60, 'burst'))->handle($request, $ok), 'another name, another budget');
        $this->assertSame('ok', Pipeline::run($request, ['throttle:1,60,from-a-spec'], $ok));

        $this->expectException(TooManyRequestsHttpException::class);
        (new RateLimit(1, 60, 'by-key'))->handle($request, $ok);
    }
    public function test_a_failing_listener_does_not_leave_the_others_with_the_old_tenant(): void
    {
        $database = null;
        $fail = false;
        Tenant::onChange(function () use (&$fail): void {
            if ($fail) {
                throw new \RuntimeException('listener down');
            }
        });
        Tenant::onChange(function (int|string|null $new) use (&$database): void {
            $database = $new;
        });
        Tenant::set(1);

        $fail = true;
        try {
            Tenant::clear();
            $this->fail('The error must propagate');
        } catch (\RuntimeException) {
        }

        $this->assertNull(Tenant::id());
        $this->assertNull($database, 'every listener is told, even after one failed');
    }

    public function test_after_a_failure_the_listeners_are_told_again_even_without_a_change(): void
    {
        $database = null;
        $fail = false;
        Tenant::onChange(function (int|string|null $new) use (&$database, &$fail): void {
            if ($fail) {
                throw new \RuntimeException('transaction aborted');
            }
            $database = $new;
        });
        Tenant::set(1);
        $fail = true;
        try {
            Tenant::clear();
        } catch (\RuntimeException) {
        }
        $this->assertSame(1, $database);

        $fail = false;
        Tenant::clear();   // a later request or job without tenant

        $this->assertNull($database);
    }

}
