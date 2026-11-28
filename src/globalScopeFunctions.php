<?php

/**
 * Wrapper for error_log function
 *
 * @param mixed $arg - [numeric, string, array, object]
 * @return void
 */
function clog(mixed $arg): void
{
    if(is_array($arg) || is_object($arg)){
        error_log(json_encode($arg));
    }else{
        error_log($arg);
    }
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
