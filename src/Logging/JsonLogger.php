<?php

declare(strict_types=1);

namespace Exhaust\Logging;

use Exhaust\Exceptions\SafeMessage;
use Exhaust\Security\Redactor;
use Psr\Log\AbstractLogger;
use Psr\Log\InvalidArgumentException;
use Psr\Log\LogLevel;

/**
 * PSR-3 logger writing one JSON object per line (Docker / log collectors friendly).
 *
 *   {"time":"2026-11-28T10:00:00.123-03:00","level":"info","channel":"webhooks",
 *    "message":"Order received","context":{"order":"A1"},"request_id":"…","tenant":42}
 *
 * Sensitive context keys are redacted. Messages support {placeholder} interpolation.
 */
class JsonLogger extends AbstractLogger
{
    /** Severity order of PSR-3 levels */
    private const LEVELS = [
        LogLevel::DEBUG => 0, LogLevel::INFO => 1, LogLevel::NOTICE => 2, LogLevel::WARNING => 3,
        LogLevel::ERROR => 4, LogLevel::CRITICAL => 5, LogLevel::ALERT => 6, LogLevel::EMERGENCY => 7,
    ];

    /**
     * Open stream
     * @var resource|null
     */
    private $handle = null;

    /**
     * @param string $stream 'php://stdout', 'php://stderr' or a file path (directory created when missing)
     * @param string $channel name written in each entry
     * @param string $minLevel entries below this level are dropped
     */
    public function __construct(
        private readonly string $stream = 'php://stdout',
        private readonly string $channel = 'app',
        private readonly string $minLevel = LogLevel::DEBUG,
    ) {
        if (!isset(self::LEVELS[$minLevel])) {
            throw new InvalidArgumentException("Unknown log level '{$minLevel}'");
        }
    }

    /**
     * Closes the stream.
     */
    public function __destruct()
    {
        if (is_resource($this->handle) && !str_starts_with($this->stream, 'php://')) {
            fclose($this->handle);
        }
    }

    /**
     * Returns the channel name.
     *
     * @return string
     */
    public function channel(): string
    {
        return $this->channel;
    }

    /**
     * {@inheritDoc}
     *
     * @return void one JSON line is written
     * @throws InvalidArgumentException on an unknown level
     */
    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $level = (string) $level;
        if (!isset(self::LEVELS[$level])) {
            throw new InvalidArgumentException("Unknown log level '{$level}'");
        }
        if (self::LEVELS[$level] < self::LEVELS[$this->minLevel]) {
            return;
        }

        $entry = [
            'time' => (new \DateTimeImmutable())->format('Y-m-d\TH:i:s.vP'),
            'level' => $level,
            'channel' => $this->channel,
            'message' => self::interpolate((string) $message, $context),
        ];
        if ($context !== []) {
            $entry['context'] = Redactor::redact(self::normalize($context));
        }
        $entry += LogContext::all();

        $this->write((string) json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * Appends a line to the stream.
     *
     * @param string $line
     * @return void the line is written (errors are sent to error_log)
     */
    private function write(string $line): void
    {
        if ($this->handle === null) {
            if (!str_starts_with($this->stream, 'php://')) {
                $dir = dirname($this->stream);
                if (!is_dir($dir)) {
                    @mkdir($dir, 0775, true);
                }
            }
            $handle = @fopen($this->stream, 'a');
            if ($handle === false) {
                error_log("JsonLogger can not open {$this->stream}: {$line}");
                return;
            }
            $this->handle = $handle;
        }
        fwrite($this->handle, $line . "\n");
    }

    /**
     * Replaces {key} placeholders with context values.
     *
     * @param string $message
     * @param array<string, mixed> $context
     * @return string
     */
    private static function interpolate(string $message, array $context): string
    {
        if (!str_contains($message, '{')) {
            return $message;
        }
        $replace = [];
        foreach ($context as $key => $value) {
            if (is_scalar($value) || $value instanceof \Stringable) {
                $replace['{' . $key . '}'] = Redactor::isSensitive($key) ? Redactor::MASK : (string) $value;
            }
        }
        return strtr($message, $replace);
    }

    /**
     * Turns exceptions and objects in the context into arrays.
     *
     * @param array<mixed> $context
     * @return array<mixed>
     */
    private static function normalize(array $context): array
    {
        foreach ($context as $key => $value) {
            if ($value instanceof \Throwable) {
                $context[$key] = ['class' => $value::class, 'message' => SafeMessage::message($value), 'file' => $value->getFile(), 'line' => $value->getLine()];
            } elseif (is_array($value)) {
                $context[$key] = self::normalize($value);
            } elseif ($value instanceof \JsonSerializable) {
                $context[$key] = $value->jsonSerialize();
            } elseif ($value instanceof \Stringable) {
                $context[$key] = (string) $value;
            } elseif (is_object($value)) {
                $context[$key] = get_object_vars($value) ?: $value::class;
            }
        }
        return $context;
    }
}
