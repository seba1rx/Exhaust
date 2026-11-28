<?php

declare(strict_types=1);

namespace tests\Exhaust\Logging;

use Exhaust\Logging\JsonLogger;
use Exhaust\Logging\Log;
use Exhaust\Logging\LogContext;
use Exhaust\Support\Paths;
use Exhaust\Tenancy\Tenant;
use PHPUnit\Framework\TestCase;

final class JsonLoggerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/exhaust-log-' . bin2hex(random_bytes(4));
        LogContext::clear();
        Tenant::clear();
    }

    protected function tearDown(): void
    {
        LogContext::clear();
        Tenant::clear();
        Log::configure([]);
        Paths::setBase(null);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return array<int, array<string, mixed>> */
    private function lines(string $file): array
    {
        return array_map(fn ($l) => json_decode($l, true), array_filter(explode("\n", (string) file_get_contents($file))));
    }

    public function test_writes_one_json_line_with_context(): void
    {
        $file = $this->dir . '/logs/app.log';
        $logger = new JsonLogger($file, 'webhooks');
        LogContext::set('request_id', 'r-1');
        Tenant::set(42);

        $logger->info('Order {id} from {platform}', ['id' => 'A1', 'platform' => 'uber', 'token' => 'secret', 'error' => new \RuntimeException('boom')]);

        $entry = $this->lines($file)[0];
        $this->assertSame('info', $entry['level']);
        $this->assertSame('webhooks', $entry['channel']);
        $this->assertSame('Order A1 from uber', $entry['message']);
        $this->assertSame('[REDACTED]', $entry['context']['token']);
        $this->assertSame('boom', $entry['context']['error']['message']);
        $this->assertSame('r-1', $entry['request_id']);
        $this->assertSame(42, $entry['tenant']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T/', $entry['time']);
    }

    public function test_min_level_filters_entries(): void
    {
        $file = $this->dir . '/x.log';
        $logger = new JsonLogger($file, 'app', 'warning');
        $logger->info('skip');
        $logger->error('keep');

        $this->assertSame(['keep'], array_column($this->lines($file), 'message'));
    }

    public function test_unknown_level_is_rejected(): void
    {
        $this->expectException(\Psr\Log\InvalidArgumentException::class);
        (new JsonLogger($this->dir . '/x.log'))->log('loud', 'x');
    }

    public function test_channels(): void
    {
        Paths::setBase($this->dir);
        Log::configure(['default' => 'app', 'channels' => [
            'app' => ['path' => 'storage/logs/app.log'],
            'jobs' => ['path' => $this->dir . '/jobs.log', 'level' => 'error'],
        ]]);

        Log::info('hello');
        Log::channel('jobs')->info('dropped');
        Log::channel('jobs')->error('failed');

        $this->assertSame('hello', $this->lines($this->dir . '/storage/logs/app.log')[0]['message']);
        $this->assertSame(['failed'], array_column($this->lines($this->dir . '/jobs.log'), 'message'));
        $this->assertSame(Log::channel('jobs'), Log::channel('jobs'));
    }
}
