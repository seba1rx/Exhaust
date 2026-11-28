<?php

declare(strict_types=1);

namespace Exhaust\Security;

/**
 * Masks secrets in arrays before they are logged (tokens, passwords, signatures...).
 *
 *   Redactor::redact(['user' => 'a', 'client_secret' => 'xyz']);   // ['user' => 'a', 'client_secret' => '[REDACTED]']
 *
 * A key is sensitive when its lower-cased name contains one of the patterns.
 */
final class Redactor
{
    /** Replacement of sensitive values */
    public const MASK = '[REDACTED]';

    /**
     * Patterns of sensitive key names
     * @var array<int, string>
     */
    private static array $patterns = [
        'password', 'passwd', 'secret', 'token', 'authorization', 'api_key', 'api-key', 'apikey',
        'signature', 'cookie', 'cvv', 'card_number', 'private_key', 'app_key',
    ];

    /**
     * Adds sensitive key patterns.
     *
     * @param string ...$patterns lower-case substrings
     * @return void they apply to every redaction from now on
     */
    public static function addPatterns(string ...$patterns): void
    {
        self::$patterns = array_values(array_unique([...self::$patterns, ...array_map('strtolower', $patterns)]));
    }

    /**
     * Tells whether a key name is sensitive.
     *
     * @param string|int $key
     * @return bool
     */
    public static function isSensitive(string|int $key): bool
    {
        $key = strtolower((string) $key);
        foreach (self::$patterns as $pattern) {
            if (str_contains($key, $pattern)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns a copy of the data with sensitive values masked (recursively).
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    public static function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (self::isSensitive($key)) {
                $data[$key] = self::MASK;
            } elseif (is_array($value)) {
                $data[$key] = self::redact($value);
            } elseif (is_object($value) && !$value instanceof \Throwable && !$value instanceof \Stringable) {
                $data[$key] = self::redact((array) json_decode((string) json_encode($value), true));
            }
        }
        return $data;
    }

    /**
     * Masks sensitive fields of a JSON or form-encoded body string.
     *
     * @param string $body
     * @return string the body with sensitive values masked (unchanged when it can not be parsed)
     */
    public static function redactBody(string $body): string
    {
        $json = json_decode($body, true);
        if (is_array($json)) {
            return (string) json_encode(self::redact($json), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if (str_contains($body, '=') && !str_contains($body, ' ')) {
            parse_str($body, $form);
            if ($form !== []) {
                return http_build_query(self::redact($form));
            }
        }
        return $body;
    }
}
