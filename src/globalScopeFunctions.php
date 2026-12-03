<?php

/**
 * Writes a value to PHP's error log (the server log, error_log ini setting), not to the
 * browser console. For the browser console use Commands::console_log() or Commands::log().
 *
 * Strings are written as they are; anything else (arrays, objects, numbers, booleans, null)
 * as JSON, so false and null are visible.
 *
 * @param mixed $arg
 * @return void
 */
function clog(mixed $arg): void
{
    error_log(is_string($arg) ? $arg : (string) json_encode($arg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
}

if (!function_exists('config')) {
    /**
     * Reads the app configuration (app()->conf) with dot notation.
     *
     *   config('health.enabled', true);
     *
     * @param string|null $key dot-notation key; null returns the whole config object
     * @param mixed $default value returned when the key is missing or the app is not bootstrapped
     * @return mixed
     */
    function config(?string $key = null, mixed $default = null): mixed
    {
        if (!function_exists('app')) {
            return $default;
        }
        try {
            $conf = app()->conf;
        } catch (\Throwable) {
            return $default;
        }
        return $key === null ? $conf : \Exhaust\Config\Config::get($conf, $key, $default);
    }
}
