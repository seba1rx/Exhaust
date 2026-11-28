<?php

declare(strict_types=1);

namespace tests\Exhaust\Queue;

use Exhaust\Cache\ArrayCache;
use Exhaust\Http\Middleware\Idempotent;
use Exhaust\Idempotency\CacheIdempotencyStore;
use Exhaust\Idempotency\Idempotency;
use Exhaust\Queue\Drivers\MemoryQueue;
use tests\Exhaust\Fixtures\RecordingJob;
use Exhaust\Queue\Queue;
use Exhaust\Queue\Worker;
use Exhaust\Queue\WorkerOptions;
use Exhaust\Request\Request;
use Exhaust\Response\Response;
use Exhaust\Tenancy\Tenant;
use PHPUnit\Framework\TestCase;

final class QueueTest extends TestCase
{
    private int $now = 1_000_000;
    private MemoryQueue $driver;

    protected function setUp(): void
    {
        RecordingJob::$log = [];
        RecordingJob::$attempts = [];
        RecordingJob::$failedCalls = [];
        Tenant::clear();
        $this->driver = new MemoryQueue(fn () => $this->now);
        Queue::use($this->driver);
    }

    protected function tearDown(): void
    {
        Queue::use(null);
        Tenant::clear();
    }

    public function test_push_uses_job_queue_or_default(): void
    {
        $job = new RecordingJob('a');
        $job->queue = 'webhooks';

        Queue::push($job);
        Queue::push(new RecordingJob('b'));
        Queue::push(new RecordingJob('c'), 'sync');

        $this->assertSame(1, $this->driver->size('webhooks'));
        $this->assertSame(1, $this->driver->size('default'));
        $this->assertSame(1, $this->driver->size('sync'));
    }

    public function test_unique_key_skips_duplicates_while_pending(): void
    {
        $this->assertNotNull(Queue::push(new RecordingJob('a', key: 'evt-1')));
        $this->assertNull(Queue::push(new RecordingJob('a', key: 'evt-1')));
        $this->assertNotNull(Queue::push(new RecordingJob('a', key: 'evt-2')));
        $this->assertSame(2, $this->driver->size('default'));
    }

    public function test_worker_runs_job_and_deletes_it(): void
    {
        Queue::push(new RecordingJob('a'));
        $worker = new Worker($this->driver);

        $this->assertTrue($worker->runNextJob(['default']));
        $this->assertFalse($worker->runNextJob(['default']));
        $this->assertSame(['a@none'], RecordingJob::$log);
        $this->assertSame(0, $this->driver->size('default'));
    }

    public function test_worker_respects_queue_priority(): void
    {
        Queue::push(new RecordingJob('low'), 'low');
        Queue::push(new RecordingJob('high'), 'high');

        $worker = new Worker($this->driver);
        $worker->run(new WorkerOptions(queues: ['high', 'low'], stopWhenEmpty: true));

        $this->assertSame(['high@none', 'low@none'], RecordingJob::$log);
    }

    public function test_failed_attempt_is_released_with_backoff_then_succeeds(): void
    {
        $job = new RecordingJob('flaky', failTimes: 1);
        Queue::push($job);
        $worker = new Worker($this->driver);

        $worker->runNextJob(['default']); // attempt 1 throws
        $this->assertSame(1, $this->driver->size('default'));
        $this->assertFalse($worker->runNextJob(['default']), 'backoff (10s) not elapsed yet');

        $this->now += 10;
        $worker->runNextJob(['default']); // attempt 2 succeeds
        $this->assertSame(0, $this->driver->size('default'));
        $this->assertSame([], $this->driver->failed());
    }

    public function test_job_goes_to_failed_jobs_after_tries(): void
    {
        $job = new RecordingJob('always-fails');
        $job->tries = 2;
        Queue::push($job);
        $worker = new Worker($this->driver);

        $worker->runNextJob(['default']);
        $this->now += 3600;
        $worker->runNextJob(['default']);

        $this->assertSame(0, $this->driver->size('default'));
        $failed = $this->driver->failed();
        $this->assertCount(1, $failed);
        $this->assertStringContainsString('nope', $failed[0]['exception']);
        $this->assertSame(['always-fails:nope'], RecordingJob::$failedCalls);
    }

    public function test_retry_and_flush_failed(): void
    {
        $job = new RecordingJob('always-fails');
        $job->tries = 1;
        Queue::push($job);
        (new Worker($this->driver))->runNextJob(['default']);

        $id = $this->driver->failed()[0]['id'];
        $this->assertTrue($this->driver->retry($id));
        $this->assertSame(1, $this->driver->size('default'));
        $this->assertSame([], $this->driver->failed());
        $this->assertFalse($this->driver->retry('missing'));

        (new Worker($this->driver))->runNextJob(['default']);
        $this->assertSame(1, $this->driver->flushFailed());
    }

    public function test_crashed_reservation_is_retried_and_then_failed(): void
    {
        $job = new RecordingJob('a');
        $job->tries = 1;
        Queue::push($job);

        $this->driver->pop('default', 90); // a worker reserved it and died
        $this->now += 91;

        (new Worker($this->driver))->runNextJob(['default']);

        $this->assertSame([], RecordingJob::$log, 'attempts > tries: must not run again');
        $this->assertCount(1, $this->driver->failed());
    }

    public function test_corrupt_payload_goes_to_failed_jobs(): void
    {
        $this->driver->push('default', '{"class":"Gone\\\\Job","job":"x","tries":3}');
        (new Worker($this->driver))->runNextJob(['default']);

        $this->assertStringContainsString('does not exist', $this->driver->failed()[0]['exception']);
    }

    public function test_tenant_is_captured_at_push_and_restored_in_worker(): void
    {
        Tenant::set(42);
        Queue::push(new RecordingJob('t'));
        Tenant::set(7);

        (new Worker($this->driver))->runNextJob(['default']);

        $this->assertSame(['t@42'], RecordingJob::$log);
        $this->assertSame(7, Tenant::id(), 'worker restores the previous tenant');
    }

    public function test_worker_stops_after_max_jobs(): void
    {
        foreach (range(1, 5) as $i) {
            Queue::push(new RecordingJob("j{$i}"));
        }
        (new Worker($this->driver))->run(new WorkerOptions(maxJobs: 2));

        $this->assertCount(2, RecordingJob::$log);
    }

    public function test_fake_and_pushed(): void
    {
        Queue::fake();
        Queue::push(new RecordingJob('x'));

        $pushed = Queue::pushed(RecordingJob::class);
        $this->assertCount(1, $pushed);
        $this->assertSame('x', $pushed[0]->name);
    }

    public function test_default_backoff_is_exponential_and_capped(): void
    {
        $job = new RecordingJob('a');
        $this->assertSame([10, 20, 40, 80], array_map($job->backoff(...), [1, 2, 3, 4]));
        $this->assertSame(3600, $job->backoff(20));
    }

    // --- Idempotency ---

    public function test_idempotency_once(): void
    {
        Idempotency::use(new CacheIdempotencyStore(new ArrayCache()));
        $count = 0;

        $this->assertTrue(Idempotency::once('k', function () use (&$count) { $count++; }));
        $this->assertFalse(Idempotency::once('k', function () use (&$count) { $count++; }));
        $this->assertSame(1, $count);

        try {
            Idempotency::once('boom', fn () => throw new \RuntimeException('x'));
        } catch (\RuntimeException) {
        }
        $this->assertTrue(Idempotency::once('boom', fn () => null), 'key released after failure');

        Idempotency::use(null);
    }

    public function test_idempotent_middleware_answers_duplicates_without_running_controller(): void
    {
        $store = new CacheIdempotencyStore(new ArrayCache());
        $mw = new Idempotent(fn (Request $r) => $r->json()['event_id'] ?? null, $store);
        $runs = 0;
        $controller = function () use (&$runs) { $runs++; return Response::json(['ok' => true]); };
        $request = fn () => Request::create('POST', '/hook', [], ['event_id' => 'e1']);

        $first = $mw->handle($request(), $controller);
        $second = $mw->handle($request(), $controller);

        $this->assertSame(1, $runs);
        $this->assertSame(['ok' => true], $first->getJson());
        $this->assertSame(200, $second->getStatus());
        $this->assertSame('duplicate', $second->getJson()['status']);
        $this->assertSame('true', $second->getHeader('X-Idempotent-Replay'));
    }

    public function test_idempotent_middleware_releases_key_on_server_error(): void
    {
        $store = new CacheIdempotencyStore(new ArrayCache());
        $mw = new Idempotent('Idempotency-Key', $store);
        $request = fn () => Request::create('POST', '/hook', ['Idempotency-Key' => 'abc']);

        $mw->handle($request(), fn () => Response::error(503));
        $retry = $mw->handle($request(), fn () => Response::json(['processed' => true]));

        $this->assertSame(['processed' => true], $retry->getJson());

        // no key → no check
        $runs = 0;
        $mw->handle(Request::create('POST', '/hook'), function () use (&$runs) { $runs++; return null; });
        $mw->handle(Request::create('POST', '/hook'), function () use (&$runs) { $runs++; return null; });
        $this->assertSame(2, $runs);
    }
}
