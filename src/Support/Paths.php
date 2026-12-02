<?php

declare(strict_types=1);

namespace Exhaust\Support;

/**
 * Resolves paths relative to the root of the consuming application.
 *
 * The package lives in vendor/, so __DIR__-relative paths point inside the
 * package instead of the app. The root is resolved, in order, from an
 * explicit override, the APP_ROOT constant, the parent of DOCUMENT_ROOT
 * (web SAPI, where DOCUMENT_ROOT is <app>/public) or the current directory (CLI).
 */
final class Paths
{
    /**
     * Explicit base path set by the app or by tests
     * @var string|null
     */
    private static ?string $base = null;

    /**
     * Overrides the detected application root.
     *
     * @param string|null $path absolute path to the app root, null to go back to auto-detection
     * @return void the override is kept for the rest of the process
     */
    public static function setBase(?string $path): void
    {
        self::$base = $path === null ? null : rtrim($path, '/');
    }

    /**
     * Returns the application root, optionally joined with a relative path.
     *
     * @param string $relative path relative to the app root (leading slash optional)
     * @return string absolute path
     */
    public static function base(string $relative = ''): string
    {
        $root = self::$base ?? self::detect();

        if ($relative === '') {
            return $root;
        }

        return $root . '/' . ltrim($relative, '/');
    }

    /**
     * Shortcut for a path inside <app>/config.
     *
     * @param string $relative path relative to the config directory
     * @return string absolute path
     */
    public static function config(string $relative = ''): string
    {
        return self::base('config' . ($relative === '' ? '' : '/' . ltrim($relative, '/')));
    }

    /**
     * Shortcut for a path inside <app>/storage.
     *
     * @param string $relative path relative to the storage directory
     * @return string absolute path
     */
    public static function storage(string $relative = ''): string
    {
        return self::base('storage' . ($relative === '' ? '' : '/' . ltrim($relative, '/')));
    }

    /**
     * Returns the directory of the app's `App\` namespace, relative to the app root.
     *
     * Read from the PSR-4 map of the app's composer.json (`"App\\": "App/"` in the Engeen
     * skeleton); defaults to `app`.
     *
     * @return string e.g. 'App' or 'app', without slashes
     */
    public static function appDir(): string
    {
        $composer = self::base('composer.json');
        $data = is_file($composer) ? json_decode((string) file_get_contents($composer), true) : null;
        $dir = $data['autoload']['psr-4']['App\\'] ?? null;
        if (is_string($dir) && trim($dir, '/') !== '') {
            return trim($dir, '/');
        }
        return !is_dir(self::base('app')) && is_dir(self::base('App')) ? 'App' : 'app';
    }

    /**
     * Detects the app root when no override was set.
     *
     * @return string absolute path without trailing slash
     */
    private static function detect(): string
    {
        if (defined('APP_ROOT')) {
            return rtrim((string) constant('APP_ROOT'), '/');
        }

        $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
        if ($documentRoot !== '') {
            return rtrim(dirname(rtrim($documentRoot, '/')), '/');
        }

        return rtrim((string) getcwd(), '/');
    }
}
