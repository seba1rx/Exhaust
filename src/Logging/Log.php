<?php

declare(strict_types=1);

namespace Exhaust\Logging;

use Exhaust\Support\Paths;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Named log channels.
 *
 *   Log::configure([
 *       'default' => 'app',
 *       'channels' => [
 *           'app'      => ['stream' => 'php://stdout', 'level' => 'info'],
 *           'webhooks' => ['path' => 'storage/logs/webhooks.log'],
 *           'jobs'     => ['stream' => 'php://stdout'],
 *       ],
 *   ]);
 *
 *   Log::channel('webhooks')->info('Order {id} received', ['id' => $id]);
 *   Log::error('Unexpected payload', ['body' => $raw]);    // default channel
 *
 * An unconfigured channel writes JSON to stdout. Any PSR-3 logger (e.g. Monolog)
 * can be plugged in with Log::extend().
 */
final class Log
{
    /**
     * Channel settings by name
     * @var array<string, array{stream?: string, path?: string, level?: string}>
     */
    private static array $channels = [];

    /**
     * Default channel name
     * @var string
     */
    private static string $default = 'app';

    /**
     * Built loggers by channel
     * @var array<string, LoggerInterface>
     */
    private static array $loggers = [];

    /**
     * Sets the channels.
     *
     * @param array{default?: string, channels?: array<string, array{stream?: string, path?: string, level?: string}>} $config
     * @return void loggers are rebuilt with the new settings
     */
    public static function configure(array $config): void
    {
        self::$default = $config['default'] ?? 'app';
        self::$channels = $config['channels'] ?? [];
        self::$loggers = [];
    }

    /**
     * Registers a custom logger for a channel.
     *
     * @param string $channel
     * @param LoggerInterface $logger
     * @return void the channel uses this logger from now on
     */
    public static function extend(string $channel, LoggerInterface $logger): void
    {
        self::$loggers[$channel] = $logger;
    }

    /**
     * Returns the logger of a channel.
     *
     * @param string|null $name null for the default channel
     * @return LoggerInterface
     */
    public static function channel(?string $name = null): LoggerInterface
    {
        $name ??= self::$default;
        if (isset(self::$loggers[$name])) {
            return self::$loggers[$name];
        }

        $settings = self::$channels[$name] ?? [];
        $stream = isset($settings['path'])
            ? (str_starts_with($settings['path'], '/') ? $settings['path'] : Paths::base($settings['path']))
            : ($settings['stream'] ?? 'php://stdout');

        return self::$loggers[$name] = new JsonLogger($stream, $name, $settings['level'] ?? LogLevel::DEBUG);
    }

    /**
     * Logs to the default channel.
     *
     * @param string $level PSR-3 level
     * @param string $message
     * @param array<string, mixed> $context
     * @return void the entry is written
     */
    public static function log(string $level, string $message, array $context = []): void
    {
        self::channel()->log($level, $message, $context);
    }

    /**
     * @param string $message
     * @param array<string, mixed> $context
     * @return void the entry is written to the default channel
     */
    public static function debug(string $message, array $context = []): void
    {
        self::log(LogLevel::DEBUG, $message, $context);
    }

    /**
     * @param string $message
     * @param array<string, mixed> $context
     * @return void the entry is written to the default channel
     */
    public static function info(string $message, array $context = []): void
    {
        self::log(LogLevel::INFO, $message, $context);
    }

    /**
     * @param string $message
     * @param array<string, mixed> $context
     * @return void the entry is written to the default channel
     */
    public static function warning(string $message, array $context = []): void
    {
        self::log(LogLevel::WARNING, $message, $context);
    }

    /**
     * @param string $message
     * @param array<string, mixed> $context
     * @return void the entry is written to the default channel
     */
    public static function error(string $message, array $context = []): void
    {
        self::log(LogLevel::ERROR, $message, $context);
    }
}
