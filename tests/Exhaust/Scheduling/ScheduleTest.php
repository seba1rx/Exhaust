<?php

declare(strict_types=1);

namespace tests\Exhaust\Scheduling;

use Exhaust\Cache\ArrayCache;
use Exhaust\Queue\Queue;
use Exhaust\Scheduling\CronExpression;
use Exhaust\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use tests\Exhaust\Fixtures\RecordingJob;

final class ScheduleTest extends TestCase
{
    private static function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }

    /** @return array<int, array{0: string, 1: string, 2: bool}> */
    public static function cronCases(): array
    {
        return [
            ['* * * * *', '2026-11-28 10:07', true],
            ['*/5 * * * *', '2026-11-28 10:10', true],
            ['*/5 * * * *', '2026-11-28 10:07', false],
            ['0 3 * * *', '2026-11-28 03:00', true],
            ['0 3 * * *', '2026-11-28 03:01', false],
            ['30 9-17/2 * * *', '2026-11-28 11:30', true],
            ['30 9-17/2 * * *', '2026-11-28 10:30', false],
            ['0 0 1,15 * *', '2026-11-15 00:00', true],
            ['0 0 * * 1-5', '2026-11-28 00:00', false], // Saturday
            ['0 0 * * 6', '2026-11-28 00:00', true],
            ['0 0 * * 7', '2026-11-29 00:00', true],   // Sunday as 7
            ['0 0 * * 0', '2026-11-29 00:00', true],
            ['0 0 1 * 1', '2026-11-30 00:00', true],    // dom OR dow: Monday
            ['0 0 1 * 1', '2026-12-01 00:00', true],    // dom OR dow: day 1
            ['0 0 1 * 1', '2026-12-02 00:00', false],
            ['15 * * 2 *', '2026-11-28 10:15', false],
        ];
    }

    #[DataProvider('cronCases')]
    public function test_cron_expression(string $expression, string $time, bool $due): void
    {
        $this->assertSame($due, CronExpression::isDue($expression, self::at($time)));
    }

    public function test_invalid_expressions(): void
    {
        $this->assertFalse(CronExpression::isValid('* * * *'));
        $this->assertFalse(CronExpression::isValid('60 * * * *'));
        $this->assertFalse(CronExpression::isValid('a * * * *'));
        $this->expectException(\InvalidArgumentException::class);
        (new Schedule())->call(fn () => null)->cron('bad');
    }

    public function test_frequency_helpers(): void
    {
        $s = new Schedule();
        $this->assertSame('*/5 * * * *', $s->call(fn () => null)->everyMinutes(5)->getExpression());
        $this->assertSame('30 3 * * *', $s->call(fn () => null)->dailyAt('03:30')->getExpression());
        $this->assertSame('15 * * * *', $s->call(fn () => null)->hourlyAt(15)->getExpression());
        $this->assertSame('0 0 * * 1', $s->call(fn () => null)->weekly()->getExpression());
    }

    public function test_run_due_runs_only_due_events_and_isolates_failures(): void
    {
        $ran = [];
        $s = new Schedule();
        $s->call(function () use (&$ran) { $ran[] = 'every5'; })->everyMinutes(5)->name('every5');
        $s->call(function () use (&$ran) { $ran[] = 'daily'; })->dailyAt('03:00')->name('daily');
        $s->call(fn () => throw new \RuntimeException('down'))->everyMinute()->name('broken');
        $s->call(function () use (&$ran) { $ran[] = 'skipped'; })->everyMinute()->when(fn () => false)->name('filtered');

        $results = $s->runDue(self::at('2026-11-28 10:05'));

        $this->assertSame(['every5'], $ran);
        $this->assertSame(['every5' => 'ran', 'broken' => 'failed: down'], $results);
    }

    public function test_timezone(): void
    {
        $event = (new Schedule())->call(fn () => null)->dailyAt('09:00')->timezone('America/Santiago');
        // 09:00 in Santiago (UTC-3 in November) is 12:00 UTC
        $this->assertTrue($event->isDue(self::at('2026-11-28 12:00')));
        $this->assertFalse($event->isDue(self::at('2026-11-28 09:00')));
    }

    public function test_without_overlapping_skips_while_locked(): void
    {
        $store = new ArrayCache();
        $s = new Schedule();
        $inner = null;
        $event = $s->call(function () use (&$inner, $s) {
            $inner = $s->events()[0]->run(); // a second run while the first is going
        })->withoutOverlapping()->lockUsing($store)->name('sync');

        $this->assertTrue($event->run());
        $this->assertFalse($inner, 'nested run must be skipped');
        $this->assertTrue($event->run(), 'lock released after the run');
    }

    public function test_job_event_pushes_to_queue(): void
    {
        $fake = Queue::fake();
        (new Schedule())->job(new RecordingJob('scheduled'), 'sync')->everyMinute()->run();

        $this->assertSame(1, $fake->size('sync'));
        Queue::use(null);
    }
}
