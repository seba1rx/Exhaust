<?php

declare(strict_types=1);

namespace Exhaust\Config;

use Dotenv\Dotenv;
use Dotenv\Exception\ExceptionInterface as DotenvException;
use Illuminate\Support\Env as IlluminateEnv;

/**
 * Loads the app's .env file and validates required variables early.
 *
 *   // bootstrap.php, before reading config/config.php
 *   Env::load(APP_ROOT, required: ['APP_ENV', 'APP_KEY', 'DB_HOST', 'DB_PASSWORD']);
 *
 * - Real environment variables (docker-compose, Kubernetes) win over the file.
 * - A missing .env is fine when the variables come from the environment.
 * - A missing/empty required variable stops the app with a message listing
 *   all of them, instead of starting half-configured.
 * - Required variables are opt-in: nothing is required unless listed.
 * - APP_ENV is optional. load() never defines it, so env('APP_ENV') is
 *   null when it is not set, while environment() and isProduction() treat
 *   a missing APP_ENV as 'production'. List it in $required to make it
 *   mandatory. When it is set, it must be one of Env::ENVIRONMENTS
 *   (an invalid value always fails).
 *
 * Values are read with env('KEY', $default) (the illuminate/support helper).
 */
final class Env
{
    /** Accepted APP_ENV values */
    public const ENVIRONMENTS = ['local', 'development', 'testing', 'staging', 'production'];

    /**
     * Loads <dir>/.env (if present) and validates variables.
     *
     * @param string $dir directory holding the .env file
     * @param array<int, string> $required variables that must exist and not be empty
     * @param string $file file name inside $dir
     * @return void the variables are available through env(), getenv(), $_ENV and $_SERVER
     * @throws MissingEnvironmentException when a required variable is missing, or APP_ENV is set to an unknown value
     */
    public static function load(string $dir, array $required = [], string $file = '.env'): void
    {
        $dotenv = Dotenv::create(IlluminateEnv::getRepository(), $dir, $file);

        try {
            $dotenv->safeLoad();
        } catch (DotenvException $e) {
            throw new MissingEnvironmentException("{$dir}/{$file} can not be parsed: " . $e->getMessage(), 0, $e);
        }

        $missing = [];
        foreach ($required as $name) {
            $value = IlluminateEnv::get($name);
            if ($value === null || (is_string($value) && trim($value) === '')) {
                $missing[] = $name;
            }
        }
        if ($missing !== []) {
            throw new MissingEnvironmentException(
                'Missing required environment variables: ' . implode(', ', $missing)
                . ". Define them in {$dir}/{$file} or in the container environment."
            );
        }

        $appEnv = IlluminateEnv::get('APP_ENV');
        if ($appEnv !== null && !in_array($appEnv, self::ENVIRONMENTS, true)) {
            throw new MissingEnvironmentException("APP_ENV='{$appEnv}' is not valid, use one of: " . implode(', ', self::ENVIRONMENTS));
        }
    }

    /**
     * Returns the current environment name.
     *
     * @return string APP_ENV, or 'production' when it is not set
     */
    public static function environment(): string
    {
        return (string) (IlluminateEnv::get('APP_ENV') ?? 'production');
    }

    /**
     * Tells whether the app runs in production.
     *
     * @return bool
     */
    public static function isProduction(): bool
    {
        return self::environment() === 'production';
    }
}
