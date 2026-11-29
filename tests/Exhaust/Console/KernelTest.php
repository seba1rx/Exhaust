<?php

declare(strict_types=1);

namespace tests\Exhaust\Console;

use Exhaust\Console\Command;
use Exhaust\Console\Kernel;
use Exhaust\Queue\Drivers\MemoryQueue;
use Exhaust\Queue\Queue;
use Exhaust\Scheduling\Schedule;
use Exhaust\Support\Paths;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use tests\Exhaust\Fixtures\RecordingJob;

final class GreetCommand extends Command
{
    public string $signature = 'app:greet name [--shout]';
    public string $description = 'Says hi';

    protected function handle(): int
    {
        $text = 'Hi ' . $this->argument('name');
        $this->line($this->option('shout') ? strtoupper($text) : $text);
        return self::SUCCESS;
    }
}

final class KernelTest extends TestCase
{
    private string $root;
    private MemoryQueue $queue;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/exhaust-kernel-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/config', 0775, true);
        Paths::setBase($this->root);
        $this->queue = Queue::fake();
        RecordingJob::$log = [];
        RecordingJob::$attempts = [];
    }

    protected function tearDown(): void
    {
        Paths::setBase(null);
        Queue::use(null);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function call(Kernel $kernel, string $command, array $params = []): array
    {
        $out = new BufferedOutput();
        $code = $kernel->call($command, $params, $out);
        return [$code, $out->fetch()];
    }

    public function test_custom_command_with_arguments(): void
    {
        $kernel = (new Kernel())->add(GreetCommand::class);

        $this->assertSame([0, "HI ANA\n"], $this->call($kernel, 'app:greet', ['name' => 'Ana', '--shout' => true]));
        $this->assertInstanceOf(GreetCommand::class, $kernel->find('app:greet'));
    }

    public function test_from_config_loads_stub(): void
    {
        $kernel = Kernel::fromConfig(__DIR__ . '/../../../stubs/config/console.php');

        $this->assertNotNull($kernel->find('queue:work'));
        $this->assertSame([], $kernel->buildSchedule()->events());
        $this->assertNotNull(Kernel::fromConfig('/nope.php')->find('migrate'));
    }

    public function test_disable_skips_matching_built_in_commands(): void
    {
        $kernel = (new Kernel())->disable('migrate', 'migrate:*', 'make:migration')->withDefaults();

        $this->assertNull($kernel->find('migrate'));
        $this->assertNull($kernel->find('migrate:rollback'));
        $this->assertNull($kernel->find('make:migration'));
        $this->assertNotNull($kernel->find('make:controller'));
        $this->assertNotNull($kernel->find('queue:work'));
    }

    public function test_disable_after_defaults_is_rejected(): void
    {
        $this->expectException(\LogicException::class);
        (new Kernel())->withDefaults()->disable('migrate');
    }

    public function test_from_config_disables_and_app_command_replaces_built_in(): void
    {
        file_put_contents($this->root . '/config/console.php', <<<'PHP'
<?php
return [
    'disable' => ['db:seed', 'migrate:*'],
    'commands' => [new class extends Exhaust\Console\Command {
        public string $signature = 'migrate';
        protected function handle(): int { $this->line('app migrate'); return self::SUCCESS; }
    }],
];
PHP);
        $kernel = Kernel::fromConfig($this->root . '/config/console.php');

        $this->assertNull($kernel->find('db:seed'));
        $this->assertNull($kernel->find('migrate:status'));
        $this->assertSame([0, "app migrate\n"], $this->call($kernel, 'migrate'));
    }

    public function test_run_with_argv(): void
    {
        $kernel = (new Kernel())->add(GreetCommand::class);
        $out = new BufferedOutput();

        $this->assertSame(0, $kernel->run(['engeen', 'app:greet', 'Bo'], $out));
        $this->assertSame("Hi Bo\n", $out->fetch());
    }

    public function test_add_rejects_non_commands(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Kernel())->add(\stdClass::class);
    }

    public function test_queue_work_failed_retry_flush(): void
    {
        $kernel = (new Kernel())->withDefaults();
        $job = new RecordingJob('ok');
        Queue::push($job, 'webhooks');
        $bad = new RecordingJob('bad', failTimes: 99);
        $bad->tries = 1;
        Queue::push($bad, 'webhooks');

        [$code, $output] = $this->call($kernel, 'queue:work', ['--queue' => 'webhooks', '--stop-when-empty' => true]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Worker started on: webhooks', $output);
        $this->assertSame(['ok@none', 'bad@none'], RecordingJob::$log);

        [, $output] = $this->call($kernel, 'queue:failed');
        $this->assertStringContainsString(RecordingJob::class, $output);

        $id = $this->queue->failed()[0]['id'];
        $this->assertSame(0, $this->call($kernel, 'queue:retry', ['ids' => [$id]])[0]);
        $this->assertSame(1, $this->queue->size('webhooks'));
        $this->assertSame(1, $this->call($kernel, 'queue:retry', ['ids' => ['nope']])[0]);

        $this->call($kernel, 'queue:work', ['--queue' => 'webhooks', '--stop-when-empty' => true]);
        $this->assertStringContainsString('1 failed job(s) deleted', $this->call($kernel, 'queue:flush')[1]);
    }

    public function test_schedule_run_and_list(): void
    {
        $ran = 0;
        $kernel = (new Kernel())->withDefaults()->add(GreetCommand::class)->schedule(function (Schedule $s) use (&$ran): void {
            $s->call(function () use (&$ran) { $ran++; })->everyMinute()->name('tick');
            $s->command('app:greet', ['name' => 'cron'])->everyMinute();
            $s->call(fn () => null)->cron('0 0 31 2 *')->name('never');
        });

        [$code, $output] = $this->call($kernel, 'schedule:run');
        $this->assertSame(0, $code);
        $this->assertSame(1, $ran);
        $this->assertStringContainsString('tick: ran', $output);
        $this->assertStringContainsString('app:greet cron: ran', $output);

        [, $list] = $this->call($kernel, 'schedule:list');
        $this->assertStringContainsString('0 0 31 2 *', $list);
        $this->assertStringContainsString('never', $list);
    }

    public function test_schedule_run_reports_failing_command(): void
    {
        $kernel = (new Kernel())->withDefaults()->schedule(fn (Schedule $s) => $s->call(fn () => throw new \RuntimeException('x'))->name('boom'));

        [$code, $output] = $this->call($kernel, 'schedule:run');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('boom: failed: x', $output);
    }

    public function test_make_commands_generate_valid_php(): void
    {
        $kernel = (new Kernel())->withDefaults();

        foreach ([
            ['make:controller', ['name' => 'Webhooks/UberController', '--api' => true], 'app/Controllers/Webhooks/UberController.php', 'namespace App\Controllers\Webhooks;'],
            ['make:controller', ['name' => 'OrdersController'], 'app/Controllers/OrdersController.php', 'extends Controller'],
            ['make:model', ['name' => 'Order', '--tenant' => true], 'app/Models/Order.php', 'use BelongsToTenant;'],
            ['make:job', ['name' => 'ProcessOrder'], 'app/Jobs/ProcessOrder.php', 'extends Job'],
            ['make:command', ['name' => 'RefreshTokens'], 'app/Console/Commands/RefreshTokens.php', 'extends Command'],
            ['make:middleware', ['name' => 'VerifyUber'], 'app/Middlewares/VerifyUber.php', 'RouteMiddlewareBlueprint'],
        ] as [$command, $params, $file, $needle]) {
            $this->assertSame(0, $this->call($kernel, $command, $params)[0], $command);
            $source = file_get_contents($this->root . '/' . $file);
            $this->assertStringContainsString($needle, $source);
            exec('php -l ' . escapeshellarg($this->root . '/' . $file) . ' 2>&1', $lint, $lintCode);
            $this->assertSame(0, $lintCode, implode("\n", $lint));
        }

        $this->assertSame(1, $this->call($kernel, 'make:job', ['name' => 'ProcessOrder'])[0], 'refuses to overwrite');
        $this->assertSame(1, $this->call($kernel, 'make:job', ['name' => 'bad-name'])[0]);
    }

    public function test_make_migration_and_queue_table(): void
    {
        $kernel = (new Kernel())->withDefaults();

        $this->assertSame(0, $this->call($kernel, 'make:migration', ['name' => 'create_orders_table', '--create' => 'orders'])[0]);
        $this->assertSame(0, $this->call($kernel, 'queue:table')[0]);

        $files = glob($this->root . '/database/migrations/*.php');
        $this->assertCount(2, $files);
        foreach ($files as $file) {
            exec('php -l ' . escapeshellarg($file) . ' 2>&1', $lint, $lintCode);
            $this->assertSame(0, $lintCode, implode("\n", $lint));
        }
        $this->assertSame(1, $this->call($kernel, 'make:migration', ['name' => 'Bad Name'])[0]);
    }

    public function test_config_cache_and_clear(): void
    {
        file_put_contents($this->root . '/config/config.php', '<?php return ["headless" => true];');
        $kernel = (new Kernel())->withDefaults();

        $this->assertSame(0, $this->call($kernel, 'config:cache')[0]);
        $this->assertSame(['headless' => true], require $this->root . '/storage/cache/config.php');
        $this->assertStringContainsString('cleared', $this->call($kernel, 'config:clear')[1]);
        $this->assertFileDoesNotExist($this->root . '/storage/cache/config.php');
    }

    public function test_route_list(): void
    {
        file_put_contents($this->root . '/config/routes.php', <<<'PHP'
<?php
$r = new Exhaust\Routing\Route();
$r->group(['prefix' => 'webhooks', 'type' => 'api', 'middleware' => ['throttle:60,60']], function ($r) {
    $r->post('/uber', ['App\Webhooks', 'uber'])->name('wh.uber');
});
return $r->all();
PHP);

        [, $output] = $this->call((new Kernel())->withDefaults(), 'route:list');
        $this->assertStringContainsString('/webhooks/uber', $output);
        $this->assertStringContainsString('throttle:60,60', $output);
        $this->assertStringContainsString('/health', $output);
    }
}
