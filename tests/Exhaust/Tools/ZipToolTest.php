<?php

declare(strict_types=1);

namespace tests\Exhaust\Tools;

use Exhaust\Support\Paths;
use Exhaust\Tools\ZipTool;
use PhpZip\ZipFile;
use PHPUnit\Framework\TestCase;

final class ZipToolTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/exhaust_zip_' . uniqid();
        mkdir($this->root . '/src', 0755, true);
        file_put_contents($this->root . '/src/a.txt', 'A');
        file_put_contents($this->root . '/src/b.txt', 'B');
        Paths::setBase($this->root);
        $_SERVER['DOCUMENT_ROOT'] = $this->root . '/public';
    }

    protected function tearDown(): void
    {
        Paths::setBase(null);
        unset($_SERVER['DOCUMENT_ROOT']);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function test_zip_goes_to_storage_temp_and_returns_its_path(): void
    {
        $path = ZipTool::fileToZip([$this->root . '/src/a.txt', $this->root . '/src/b.txt'], 'out.zip');

        $this->assertSame($this->root . '/storage/temp/out.zip', $path);
        $this->assertFileExists($path);
        $this->assertDirectoryDoesNotExist($this->root . '/public');

        $zip = (new ZipFile())->openFile($path);
        $this->assertSame(['a.txt', 'b.txt'], $zip->getListFiles());
        $this->assertSame('B', $zip->getEntryContents('b.txt'));
        $zip->close();
    }

    public function test_custom_directory_is_created(): void
    {
        $path = ZipTool::fileToZip([$this->root . '/src/a.txt'], 'x.zip', $this->root . '/exports/2026');

        $this->assertSame($this->root . '/exports/2026/x.zip', $path);
        $this->assertFileExists($path);
    }

    public function test_output_name_can_not_leave_the_directory(): void
    {
        $path = ZipTool::fileToZip([$this->root . '/src/a.txt'], '../../evil.zip');

        $this->assertSame($this->root . '/storage/temp/evil.zip', $path);
    }

    public function test_empty_or_dot_names_return_false(): void
    {
        foreach (['', '.', '..', 'dir/..'] as $name) {
            $this->assertFalse(@ZipTool::fileToZip([$this->root . '/src/a.txt'], $name), $name);
        }
    }

    public function test_a_failed_add_keeps_an_existing_zip(): void
    {
        $first = ZipTool::fileToZip([$this->root . '/src/a.txt'], 'report.zip');

        $this->assertFalse(@ZipTool::fileToZip([$this->root . '/src/missing.txt'], 'report.zip'));
        $this->assertFileExists($first);
    }

    public function test_missing_file_returns_false(): void
    {
        $this->assertFalse(@ZipTool::fileToZip([$this->root . '/src/missing.txt'], 'out.zip'));
    }
}
