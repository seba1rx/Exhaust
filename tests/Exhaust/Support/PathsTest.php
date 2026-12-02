<?php

declare(strict_types=1);

namespace tests\Exhaust\Support;

use Exhaust\Support\Paths;
use PHPUnit\Framework\TestCase;

final class PathsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/exhaust-paths-' . bin2hex(random_bytes(4));
        mkdir($this->root);
        Paths::setBase($this->root);
    }

    protected function tearDown(): void
    {
        Paths::setBase(null);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function test_app_dir_comes_from_composer_psr4(): void
    {
        file_put_contents($this->root . '/composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'App/']]]));
        $this->assertSame('App', Paths::appDir());
    }

    public function test_app_dir_falls_back_to_the_existing_directory(): void
    {
        $this->assertSame('app', Paths::appDir());
        mkdir($this->root . '/App');
        $this->assertSame('App', Paths::appDir());
    }
}
