<?php

declare(strict_types=1);

namespace Exhaust\Tools;

use Exhaust\Support\Paths;
use PhpZip\Exception\ZipException;
use PhpZip\ZipFile;

/**
 * Zips files with Ne-Lexa/php-zip.
 *
 * @see https://github.com/Ne-Lexa/php-zip
 */
class ZipTool
{
    /**
     * Creates a zip file with the given files (each stored under its base name).
     *
     * The zip goes to storage/temp of the app by default, never to the public
     * web root, where anyone could download it.
     *
     * @param array<int, string> $files paths of the files to add
     * @param string $outputName file name of the zip (only its base name is used: no directories)
     * @param string|null $directory where to save it; null means Paths::storage('temp')
     * @return string|bool the path of the zip, or false when it could not be created (logged)
     */
    public static function fileToZip(array $files, string $outputName, ?string $directory = null): string|bool
    {
        $directory = rtrim($directory ?? Paths::storage('temp'), '/');
        $name = basename($outputName);
        if ($name === '' || $name === '.' || $name === '..') {
            error_log('ZipTool: invalid output name');
            return false;
        }
        $path = $directory . '/' . $name;

        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            error_log("ZipTool: can not create directory {$directory}");
            return false;
        }

        $zipFile = new ZipFile();
        $writing = false;
        try {
            foreach ($files as $file) {
                $zipFile->addFile($file);
            }
            $writing = true;
            $zipFile->saveAsFile($path);
            return $path;
        } catch (ZipException|\RuntimeException $e) {   // PhpZip: unreadable file, bad entry
            error_log('ZipTool: ' . $e->getMessage());
            if ($writing && is_file($path)) {
                @unlink($path);   // no half-written zip left behind (an older zip is kept when adding failed)
            }
            return false;
        } finally {
            $zipFile->close();
        }
    }
}
