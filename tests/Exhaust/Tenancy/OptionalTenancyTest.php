<?php

declare(strict_types=1);

namespace tests\Exhaust\Tenancy;

use PHPUnit\Framework\TestCase;

/**
 * An app without a multitenant schema pays nothing: its models are untouched and only the
 * (empty) Tenant context that queue, logs and idempotency consult is ever loaded.
 */
final class OptionalTenancyTest extends TestCase
{
    public function test_an_app_without_tenants_loads_only_the_empty_context(): void
    {
        $script = <<<'PHP'
            require $argv[1];
            $db = new \Illuminate\Database\MySqlConnection(fn () => null, 'app');
            $resolver = new \Illuminate\Database\ConnectionResolver(['app' => $db]);
            $resolver->setDefaultConnection('app');
            \Illuminate\Database\Eloquent\Model::setConnectionResolver($resolver);
            $model = new class extends \Illuminate\Database\Eloquent\Model {
                protected $table = 'products';
            };
            final class PlainJob extends \Exhaust\Queue\Job {
                public function handle(): void
                {
                }
            }
            $job = new PlainJob();
            \Exhaust\Queue\Queue::use(new \Exhaust\Queue\Drivers\MemoryQueue());
            \Exhaust\Queue\Queue::push($job);
            $loaded = array_filter(
                array_merge(get_declared_classes(), get_declared_traits()),
                static fn (string $class): bool => str_starts_with($class, 'Exhaust\\Tenancy\\'),
            );
            echo json_encode([$model->newQuery()->toSql(), $job->tenantId, \Exhaust\Logging\LogContext::all(), array_values($loaded)]);
            PHP;
        $command = [PHP_BINARY, '-d', 'display_errors=stderr', '-r', $script, '--', dirname(__DIR__, 3) . '/vendor/autoload.php'];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        proc_close($process);

        $result = json_decode($output, true);
        $this->assertSame(['select * from `products`', null, [], ['Exhaust\\Tenancy\\Tenant']], $result, $output . $errors);
    }
}
