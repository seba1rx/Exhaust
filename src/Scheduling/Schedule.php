<?php

declare(strict_types=1);

namespace Exhaust\Scheduling;

use Exhaust\Console\Kernel;
use Exhaust\Queue\Job;
use Exhaust\Queue\Queue;

/**
 * The list of scheduled tasks, declared in code:
 *
 *   $kernel->schedule(function (Schedule $s): void {
 *       $s->command('tokens:refresh')->everyMinutes(5)->withoutOverlapping();
 *       $s->job(new SyncMenus())->hourly();
 *       $s->call(fn () => (new DatabaseIdempotencyStore())->prune())->daily()->name('prune-idempotency');
 *   });
 *
 * One cron entry (`* * * * * php bin/engeen schedule:run`) or a loop in the
 * container entrypoint (`php bin/engeen schedule:work`) runs what is due.
 */
class Schedule
{
    /**
     * Declared events
     * @var array<int, Event>
     */
    private array $events = [];

    /**
     * @param Kernel|null $kernel needed by command() events
     */
    public function __construct(private readonly ?Kernel $kernel = null)
    {
    }

    /**
     * Schedules a console command.
     *
     * @param string $command command name
     * @param array<string, mixed> $parameters arguments and '--options'
     * @return Event
     */
    public function command(string $command, array $parameters = []): Event
    {
        $kernel = $this->kernel;
        $task = function () use ($kernel, $command, $parameters): void {
            if ($kernel === null) {
                throw new \LogicException("Schedule needs a Kernel to run command '{$command}'");
            }
            $code = $kernel->call($command, $parameters);
            if ($code !== 0) {
                throw new \RuntimeException("Scheduled command '{$command}' exited with code {$code}");
            }
        };
        return $this->events[] = new Event($task, trim($command . ' ' . self::describe($parameters)));
    }

    /**
     * Schedules a callback.
     *
     * @param callable(): mixed $callback
     * @return Event
     */
    public function call(callable $callback): Event
    {
        return $this->events[] = new Event(\Closure::fromCallable($callback), 'closure');
    }

    /**
     * Schedules pushing a job to the queue (the worker runs it).
     *
     * @param Job $job
     * @param string|null $queue
     * @return Event
     */
    public function job(Job $job, ?string $queue = null): Event
    {
        return $this->events[] = new Event(fn () => Queue::push(clone $job, $queue), $job::class);
    }

    /**
     * Returns every declared event.
     *
     * @return array<int, Event>
     */
    public function events(): array
    {
        return $this->events;
    }

    /**
     * Returns the events due at a given minute.
     *
     * @param \DateTimeInterface $now
     * @return array<int, Event>
     */
    public function dueEvents(\DateTimeInterface $now): array
    {
        return array_values(array_filter($this->events, static fn (Event $e): bool => $e->isDue($now)));
    }

    /**
     * Runs every due event, one after the other. A failing event does not stop the rest.
     *
     * @param \DateTimeInterface $now
     * @return array<string, string> event name => 'ran' | 'skipped (overlapping)' | 'failed: <message>'
     */
    public function runDue(\DateTimeInterface $now): array
    {
        $results = [];
        foreach ($this->dueEvents($now) as $event) {
            try {
                $results[$event->getName()] = $event->run() ? 'ran' : 'skipped (overlapping)';
            } catch (\Throwable $e) {
                $results[$event->getName()] = 'failed: ' . $e->getMessage();
            }
        }
        return $results;
    }

    /**
     * Renders command parameters for the event name.
     *
     * @param array<string, mixed> $parameters
     * @return string
     */
    private static function describe(array $parameters): string
    {
        $parts = [];
        foreach ($parameters as $key => $value) {
            $parts[] = str_starts_with((string) $key, '--')
                ? ($value === true ? $key : "{$key}=" . (is_array($value) ? implode(',', $value) : $value))
                : (is_array($value) ? implode(' ', $value) : (string) $value);
        }
        return implode(' ', $parts);
    }
}
