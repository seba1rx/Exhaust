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
        if (str_starts_with(ltrim($body, "\xEF\xBB\xBF \t\r\n"), '<')) {
            return self::redactXml($body);
        }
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

    /**
     * Masks sensitive elements and attributes of an XML (SOAP) body, by local name.
     *
     * The text is not parsed and rewritten, so everything else stays byte for byte. As with
     * JSON keys, a sensitive element is masked with all its content; one that is never closed
     * (a truncated body) masks the rest.
     *
     * @param string $xml
     * @return string
     */
    private static function redactXml(string $xml): string
    {
        $tokens = preg_split(
            '/(<!\[CDATA\[.*?\]\]>|<!--.*?-->|<(?:"[^"]*"|\'[^\']*\'|[^\'"<>])*>)/s',
            $xml,
            -1,
            PREG_SPLIT_DELIM_CAPTURE
        );
        if ($tokens === false) {
            return self::MASK;
        }

        $out = '';
        $hidden = null;   // name of the sensitive element being skipped
        $depth = 0;       // nesting of elements with that same name inside it
        foreach ($tokens as $token) {
            $isTag = preg_match('/^<(\/?)([^\s\/>!?]+)/', $token, $m) === 1;
            if ($hidden !== null) {
                if ($isTag && $m[2] === $hidden) {
                    if ($m[1] === '/') {
                        if ($depth === 0) {
                            $out .= self::MASK . $token;
                            $hidden = null;
                        } else {
                            $depth--;
                        }
                    } elseif (!str_ends_with($token, '/>')) {
                        $depth++;
                    }
                }
                continue;
            }
            if (!$isTag || $m[1] === '/') {
                $out .= $token;
                continue;
            }

            $out .= preg_replace_callback(
                '/(\s)([^\s=\/<>"\']+)(\s*=\s*)("[^"]*"|\'[^\']*\')/',
                static fn (array $a): string => !str_starts_with($a[2], 'xmlns') && self::isSensitive($a[2])
                    ? $a[1] . $a[2] . $a[3] . '"' . self::MASK . '"'
                    : $a[0],
                $token
            );
            $colon = strrpos($m[2], ':');
            if (!str_ends_with($token, '/>') && self::isSensitive($colon === false ? $m[2] : substr($m[2], $colon + 1))) {
                $hidden = $m[2];
                $depth = 0;
            }
        }
        return $hidden === null ? $out : $out . self::MASK;
    }
}
