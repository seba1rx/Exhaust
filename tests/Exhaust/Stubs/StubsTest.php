<?php

declare(strict_types=1);

namespace tests\Exhaust\Stubs;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StubsTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function stubs(): array
    {
        $files = array_merge(glob(__DIR__ . '/../../../stubs/config/*.php'), glob(__DIR__ . '/../../../stubs/config/templating/*.php'));
        $cases = [];
        foreach ($files as $file) {
            $cases[basename(dirname($file)) . '/' . basename($file)] = [$file];
        }
        return $cases;
    }

    #[DataProvider('stubs')]
    public function test_stub_is_valid_php_and_resolves_paths_with_paths(string $file): void
    {
        exec(escapeshellarg(PHP_BINARY) . ' -d xdebug.mode=off -l ' . escapeshellarg($file) . ' 2>/dev/null', $output, $code);
        $this->assertSame(0, $code, implode("\n", $output));

        $source = (string) file_get_contents($file);
        $this->assertStringNotContainsString('DOCUMENT_ROOT', $source);
        $this->assertDoesNotMatchRegularExpression('/rtrim\([^)]*public/', $source);
        $this->assertStringNotContainsString('__DIR__', $source);
    }

    public function test_config_stub_documents_the_1_2_options(): void
    {
        $conf = require __DIR__ . '/../../../stubs/config/config.php';

        $this->assertSame(['check_ambiguity' => null, 'not_found_controller' => 'App\\Controllers\\NotFound'], $conf['routing']);
        $this->assertSame('write', $conf['session']['default_mode']);
        $this->assertFalse($conf['request']['legacy_null_as_empty_string']);
        $this->assertSame(['title' => '{reason}', 'text' => null], $conf['exception']['dialog']);
        $this->assertSame(['retry_after' => null], $conf['maintenance']);
        $this->assertFalse($conf['exception']['show_detail'], 'internal messages only in development');
    }
}
