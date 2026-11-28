<?php

declare(strict_types=1);

namespace Exhaust\Scheduling;

use Exhaust\Cache\Cache;
use Exhaust\Contracts\CacheBlueprint;

/**
 * A scheduled task: what to run and when.
 *
 *   $schedule->command('tokens:refresh')->everyMinutes(5)->withoutOverlapping();
 *   $schedule->call(fn () => $store->prune())->dailyAt('03:30')->name('prune-keys');
 */
class Event
{
    /**
     * Cron expression of the event
     * @var string
     */
    private string $expression = '* * * * *';

    /**
     * Timezone the expression is evaluated in (null = PHP default)
     * @var \DateTimeZone|null
     */
    private ?\DateTimeZone $timezone = null;

    /**
     * Minutes the overlap lock lasts, null when overlapping is allowed
     * @var int|null
     */
    private ?int $overlapMinutes = null;

    /**
     * Extra conditions that must all return true
     * @var array<int, callable(): bool>
     */
    private array $filters = [];

    /**
     * Human-readable name, also the lock key
     * @var string
     */
    private string $name;

    /**
     * Store used for the overlap lock
     * @var CacheBlueprint|null
     */
    private ?CacheBlueprint $lockStore = null;

    /**
     * @param \Closure(): mixed $task what to run; its return value is ignored unless it is an int exit code
     * @param string $name default name (the command line or 'closure')
     */
    public function __construct(private readonly \Closure $task, string $name)
    {
        $this->name = $name;
    }

    /**
     * Sets a raw cron expression.
     *
     * @param string $expression 5-field cron expression
     * @return static
     * @throws \InvalidArgumentException when invalid
     */
    public function cron(string $expression): static
    {
        if (!CronExpression::isValid($expression)) {
            throw new \InvalidArgumentException("Invalid cron expression '{$expression}'");
        }
        $this->expression = $expression;
        return $this;
    }

    /**
     * Runs every minute.
     *
     * @return static
     */
    public function everyMinute(): static
    {
        return $this->cron('* * * * *');
    }

    /**
     * Runs every N minutes (N must divide 60 evenly to keep a steady interval).
     *
     * @param int $minutes 1-59
     * @return static
     */
    public function everyMinutes(int $minutes): static
    {
        return $this->cron("*/{$minutes} * * * *");
    }

    /**
     * Runs every hour at minute 0.
     *
     * @return static
     */
    public function hourly(): static
    {
        return $this->cron('0 * * * *');
    }

    /**
     * Runs every hour at a given minute.
     *
     * @param int $minute 0-59
     * @return static
     */
    public function hourlyAt(int $minute): static
    {
        return $this->cron("{$minute} * * * *");
    }

    /**
     * Runs every day at midnight.
     *
     * @return static
     */
    public function daily(): static
    {
        return $this->cron('0 0 * * *');
    }

    /**
     * Runs every day at a given time.
     *
     * @param string $time 'HH:MM'
     * @return static
     * @throws \InvalidArgumentException when the time is malformed
     */
    public function dailyAt(string $time): static
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', $time, $m)) {
            throw new \InvalidArgumentException("Time '{$time}' must be HH:MM");
        }
        return $this->cron(((int) $m[2]) . ' ' . ((int) $m[1]) . ' * * *');
    }

    /**
     * Runs every Monday at midnight.
     *
     * @return static
     */
    public function weekly(): static
    {
        return $this->cron('0 0 * * 1');
    }

    /**
     * Runs on the first day of every month at midnight.
     *
     * @return static
     */
    public function monthly(): static
    {
        return $this->cron('0 0 1 * *');
    }

    /**
     * Evaluates the expression in another timezone.
     *
     * @param string $timezone e.g. 'America/Santiago'
     * @return static
     */
    public function timezone(string $timezone): static
    {
        $this->timezone = new \DateTimeZone($timezone);
        return $this;
    }

    /**
     * Skips a run while the previous one is still going (lock in the cache store).
     *
     * @param int $expiresAfterMinutes the lock is dropped after this long even if the run crashed
     * @return static
     */
    public function withoutOverlapping(int $expiresAfterMinutes = 1440): static
    {
        $this->overlapMinutes = $expiresAfterMinutes;
        return $this;
    }

    /**
     * Only runs when the callback returns true.
     *
     * @param callable(): bool $condition
     * @return static
     */
    public function when(callable $condition): static
    {
        $this->filters[] = $condition;
        return $this;
    }

    /**
     * Renames the event (shown in schedule:list, used as lock key).
     *
     * @param string $name
     * @return static
     */
    public function name(string $name): static
    {
        $this->name = $name;
        return $this;
    }

    /**
     * Uses another store for the overlap lock.
     *
     * @param CacheBlueprint $store
     * @return static
     */
    public function lockUsing(CacheBlueprint $store): static
    {
        $this->lockStore = $store;
        return $this;
    }

    /**
     * Returns the cron expression.
     *
     * @return string
     */
    public function getExpression(): string
    {
        return $this->expression;
    }

    /**
     * Returns the event name.
     *
     * @return string
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Tells whether the event allows overlapping runs.
     *
     * @return bool
     */
    public function allowsOverlapping(): bool
    {
        return $this->overlapMinutes === null;
    }

    /**
     * Tells whether the event must run at a given minute.
     *
     * @param \DateTimeInterface $now
     * @return bool
     */
    public function isDue(\DateTimeInterface $now): bool
    {
        $at = $this->timezone === null
            ? $now
            : \DateTimeImmutable::createFromInterface($now)->setTimezone($this->timezone);

        if (!CronExpression::isDue($this->expression, $at)) {
            return false;
        }
        foreach ($this->filters as $filter) {
            if (!$filter()) {
                return false;
            }
        }
        return true;
    }

    /**
     * Runs the task, honoring the overlap lock.
     *
     * @return bool false when skipped because a previous run holds the lock
     * @throws \Throwable whatever the task throws (the lock is released first)
     */
    public function run(): bool
    {
        if ($this->overlapMinutes === null) {
            ($this->task)();
            return true;
        }

        $store = $this->lockStore ?? Cache::store();
        $key = 'schedule:lock:' . sha1($this->name . '|' . $this->expression);
        if (!$store->add($key, getmypid(), $this->overlapMinutes * 60)) {
            return false;
        }
        try {
            ($this->task)();
        } finally {
            $store->delete($key);
        }
        return true;
    }
}
