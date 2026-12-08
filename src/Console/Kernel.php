<?php

declare(strict_types=1);

namespace Exhaust\Console;

use Exhaust\Console\Commands\MakeCommand;
use Exhaust\Console\Commands\MigrateCommand;
use Exhaust\Console\Commands\MigrateRollbackCommand;
use Exhaust\Console\Commands\MigrateStatusCommand;
use Exhaust\Console\Commands\MakeMigrationCommand;
use Exhaust\Console\Commands\QueueFailedCommand;
use Exhaust\Console\Commands\QueueFlushCommand;
use Exhaust\Console\Commands\QueueForgetCommand;
use Exhaust\Console\Commands\QueueRetryCommand;
use Exhaust\Console\Commands\QueueTableCommand;
use Exhaust\Console\Commands\QueueWorkCommand;
use Exhaust\Console\Commands\RouteCacheCommand;
use Exhaust\Console\Commands\RouteCheckCommand;
use Exhaust\Console\Commands\RouteClearCommand;
use Exhaust\Console\Commands\RouteListCommand;
use Exhaust\Console\Commands\ScheduleListCommand;
use Exhaust\Console\Commands\ScheduleRunCommand;
use Exhaust\Console\Commands\ScheduleWorkCommand;
use Exhaust\Console\Commands\SeedCommand;
use Exhaust\Console\Commands\TenancyAuditCommand;
use Exhaust\Console\Commands\ConfigCacheCommand;
use Exhaust\Console\Commands\ConfigClearCommand;
use Exhaust\DB\Migrations\MigrationRunner;
use Exhaust\Scheduling\Schedule;
use Exhaust\Exceptions\ErrorResponder;
use Exhaust\Exceptions\SafeMessage;
use Silly\Application;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Console application behind `php bin/engeen`.
 *
 *   $kernel = new Kernel();
 *   $kernel->withDefaults()
 *          ->add(App\Console\RefreshTokens::class)
 *          ->schedule(fn (Schedule $s) => $s->command('tokens:refresh')->everyMinutes(5)->withoutOverlapping());
 *   exit($kernel->run());
 */
class Kernel
{
    /**
     * The underlying Silly/Symfony application
     * @var Application
     */
    private Application $app;

    /**
     * Registered commands by name
     * @var array<string, Command>
     */
    private array $commands = [];

    /**
     * Callbacks that define the schedule
     * @var array<int, callable(Schedule): void>
     */
    private array $scheduleDefinitions = [];

    /**
     * fnmatch() patterns of built-in commands withDefaults() must skip
     * @var array<int, string>
     */
    private array $disabled = [];

    /**
     * Whether withDefaults() already ran
     * @var bool
     */
    private bool $defaultsLoaded = false;

    /**
     * @param string $name shown in the command list
     * @param string $version
     */
    public function __construct(string $name = 'engeen', string $version = '1.x')
    {
        $this->app = new Application($name, $version);
        $this->app->setAutoExit(false);
        $this->app->setCatchExceptions(true);
    }

    /**
     * Builds a kernel with the built-in commands plus the app's config/console.php
     * ('disable' => ['migrate*'], 'commands' => [...], 'schedule' => fn (Schedule $s) => ...).
     *
     * An app command with the name of a built-in one replaces it.
     *
     * @param string|null $configFile path of the console config; missing file = defaults only
     * @return static
     * @throws \UnexpectedValueException when the config file does not return an array
     */
    public static function fromConfig(?string $configFile = null): static
    {
        $kernel = new static();
        if ($configFile === null || !is_file($configFile)) {
            return $kernel->withDefaults();
        }

        $config = require $configFile;
        if (!is_array($config)) {
            throw new \UnexpectedValueException("{$configFile} must return an array");
        }
        $kernel->disable(...array_values((array) ($config['disable'] ?? [])))->withDefaults();
        foreach ($config['commands'] ?? [] as $command) {
            $kernel->add($command);
        }
        if (isset($config['schedule']) && is_callable($config['schedule'])) {
            $kernel->schedule($config['schedule']);
        }
        return $kernel;
    }

    /**
     * Keeps built-in commands out of withDefaults(), e.g. for an app that
     * manages its schema with another tool.
     *
     *   $kernel->disable('migrate', 'migrate:*', 'make:migration', 'db:seed')->withDefaults();
     *
     * @param string ...$patterns fnmatch() patterns matched against command names
     * @return static
     * @throws \LogicException when withDefaults() already ran
     */
    public function disable(string ...$patterns): static
    {
        if ($this->defaultsLoaded) {
            throw new \LogicException('Kernel::disable() must be called before withDefaults()');
        }
        array_push($this->disabled, ...$patterns);
        return $this;
    }

    /**
     * Registers the built-in commands (queue, schedule, migrate, make, route, config, tenancy),
     * except the ones matched by disable().
     *
     * @return static
     */
    public function withDefaults(): static
    {
        $this->defaultsLoaded = true;
        foreach ([
            QueueWorkCommand::class, QueueFailedCommand::class, QueueRetryCommand::class,
            QueueForgetCommand::class, QueueFlushCommand::class, QueueTableCommand::class,
            ScheduleRunCommand::class, ScheduleListCommand::class, ScheduleWorkCommand::class,
            MigrateCommand::class, MigrateStatusCommand::class, MigrateRollbackCommand::class,
            MakeMigrationCommand::class, SeedCommand::class,
            RouteListCommand::class, RouteCheckCommand::class, RouteCacheCommand::class, RouteClearCommand::class,
            TenancyAuditCommand::class,
            ConfigCacheCommand::class, ConfigClearCommand::class,
        ] as $class) {
            $this->addDefault(new $class());
        }
        foreach (MakeCommand::kinds() as $kind) {
            $this->addDefault(new MakeCommand($kind));
        }
        return $this;
    }

    /**
     * Registers a built-in command unless a disable() pattern matches its name.
     *
     * @param Command $command
     * @return void the command is registered or skipped
     */
    private function addDefault(Command $command): void
    {
        foreach ($this->disabled as $pattern) {
            if (fnmatch($pattern, $command->name())) {
                return;
            }
        }
        $this->add($command);
    }

    /**
     * Registers a command (class name or instance). A command with the same name is replaced.
     *
     * @param class-string<Command>|Command $command
     * @return static
     * @throws \InvalidArgumentException when it is not a Command
     */
    public function add(string|Command $command): static
    {
        $instance = is_string($command) ? new $command() : $command;
        if (!$instance instanceof Command) {
            throw new \InvalidArgumentException(get_debug_type($instance) . ' must extend ' . Command::class);
        }
        if ($instance instanceof KernelAware) {
            $instance->setKernel($this);
        }

        $this->commands[$instance->name()] = $instance;
        $this->app->command($instance->signature, function (InputInterface $input, OutputInterface $output) use ($instance): int {
            try {
                return $instance->execute($input, $output);
            } catch (\Throwable $e) {
                // the default console renderer prints the SQL and bindings of a query error
                if ($output->isVerbose()) {
                    throw $e;
                }
                ErrorResponder::report($e);
                $output->writeln('<error>' . OutputFormatter::escape(SafeMessage::of($e)) . '</error>');
                // SafeMessage keeps only the database error, so the advice is added apart
                $hint = MigrationRunner::hint($e);
                if ($hint !== null) {
                    $output->writeln('<comment>' . OutputFormatter::escape($hint) . '</comment>');
                }
                $output->writeln('<comment>Run with -v for the full error.</comment>');
                return Command::FAILURE;
            }
        })->descriptions($instance->description, $instance->help)->defaults($instance->defaults);

        return $this;
    }

    /**
     * Adds a schedule definition (read by schedule:run / schedule:list / schedule:work).
     *
     * @param callable(Schedule): void $definition
     * @return static
     */
    public function schedule(callable $definition): static
    {
        $this->scheduleDefinitions[] = $definition;
        return $this;
    }

    /**
     * Builds the schedule from every definition.
     *
     * @return Schedule
     */
    public function buildSchedule(): Schedule
    {
        $schedule = new Schedule($this);
        foreach ($this->scheduleDefinitions as $definition) {
            $definition($schedule);
        }
        return $schedule;
    }

    /**
     * Returns a registered command.
     *
     * @param string $name
     * @return Command|null
     */
    public function find(string $name): ?Command
    {
        return $this->commands[$name] ?? null;
    }

    /**
     * Runs the application with the process arguments (or the given ones).
     *
     * @param array<int, string>|null $argv full argv including the script name; null = $_SERVER['argv']
     * @param OutputInterface|null $output
     * @return int exit code
     */
    public function run(?array $argv = null, ?OutputInterface $output = null): int
    {
        $input = $argv === null ? null : new \Symfony\Component\Console\Input\ArgvInput($argv);
        return $this->app->run($input, $output);
    }

    /**
     * Runs one command programmatically (scheduler, tests).
     *
     * @param string $command command name
     * @param array<string, mixed> $parameters arguments by name and options as '--name' => value
     * @param OutputInterface|null $output defaults to a buffer that is discarded
     * @return int exit code
     */
    public function call(string $command, array $parameters = [], ?OutputInterface $output = null): int
    {
        $input = new ArrayInput(['command' => $command] + $parameters);
        $input->setInteractive(false);
        return $this->app->find($command)->run($input, $output ?? new BufferedOutput());
    }

    /**
     * Returns the underlying Silly application (to register closures directly).
     *
     * @return Application
     */
    public function application(): Application
    {
        return $this->app;
    }
}
