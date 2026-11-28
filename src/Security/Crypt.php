<?php

declare(strict_types=1);

namespace Exhaust\Security;

/**
 * Authenticated encryption (AES-256-GCM) with key rotation.
 *
 * Every ciphertext carries the id of the key that produced it, so old values
 * still decrypt after a new key becomes current:
 *
 *   APP_KEY=k2:base64:<32 bytes>          (current key, "kid:" prefix optional)
 *   APP_KEYS_OLD=k1:base64:<32 bytes>     (comma-separated, only used to decrypt)
 *
 *   $token = Crypt::encrypt($accessToken);
 *   $plain = Crypt::decrypt($token);
 *
 * Generate a key with: php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;'
 */
final class Crypt
{
    /** Prefix and version of the ciphertext format */
    private const PREFIX = 'ex1';

    /** Cipher used */
    private const CIPHER = 'aes-256-gcm';

    /**
     * Keys by id (raw 32-byte strings)
     * @var array<string, string>
     */
    private static array $keys = [];

    /**
     * Id of the key used to encrypt
     * @var string|null
     */
    private static ?string $current = null;

    /**
     * Sets the keys explicitly.
     *
     * @param array<string, string> $keys key id => key ('base64:...' or 32 raw bytes)
     * @param string $current id of the key used for new ciphertexts
     * @return void replaces any key loaded before
     * @throws \InvalidArgumentException when a key is not 32 bytes or $current is unknown
     */
    public static function setKeys(array $keys, string $current): void
    {
        $parsed = [];
        foreach ($keys as $id => $key) {
            $parsed[(string) $id] = self::parseKey((string) $key);
        }
        if (!isset($parsed[$current])) {
            throw new \InvalidArgumentException("Current key '{$current}' is not among the keys");
        }
        self::$keys = $parsed;
        self::$current = $current;
    }

    /**
     * Loads the keys from APP_KEY and APP_KEYS_OLD (env).
     *
     * @return void the keys are ready
     * @throws \RuntimeException when APP_KEY is missing
     */
    public static function loadFromEnv(): void
    {
        $current = self::env('APP_KEY');
        if ($current === null || $current === '') {
            throw new \RuntimeException('APP_KEY is not set: generate one with php -r \'echo "base64:".base64_encode(random_bytes(32));\'');
        }

        $keys = [];
        [$currentId, $currentKey] = self::splitKey($current, 'default');
        $keys[$currentId] = $currentKey;
        foreach (array_filter(array_map('trim', explode(',', (string) self::env('APP_KEYS_OLD')))) as $i => $old) {
            [$id, $key] = self::splitKey($old, 'old' . $i);
            $keys[$id] = $key;
        }
        self::setKeys($keys, $currentId);
    }

    /**
     * Forgets the loaded keys (tests).
     *
     * @return void the next call reloads from env
     */
    public static function reset(): void
    {
        self::$keys = [];
        self::$current = null;
    }

    /**
     * Encrypts any serializable value.
     *
     * @param mixed $value
     * @return string ciphertext safe to store in a text column
     */
    public static function encrypt(mixed $value): string
    {
        return self::encryptString(serialize($value));
    }

    /**
     * Decrypts a value produced by encrypt().
     *
     * @param string $payload
     * @return mixed
     * @throws DecryptException when the payload is invalid, tampered or the key is unknown
     */
    public static function decrypt(string $payload): mixed
    {
        $plain = self::decryptString($payload);
        $value = @unserialize($plain, ['allowed_classes' => false]);
        if ($value === false && $plain !== serialize(false)) {
            throw new DecryptException('The decrypted payload can not be unserialized');
        }
        return $value;
    }

    /**
     * Encrypts a string.
     *
     * @param string $plain
     * @return string "ex1.<kid>.<iv>.<tag>.<ciphertext>" (base64url parts)
     */
    public static function encryptString(string $plain): string
    {
        self::boot();
        $kid = (string) self::$current;
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, self::$keys[$kid], OPENSSL_RAW_DATA, $iv, $tag, self::aad($kid));
        if ($cipher === false) {
            throw new \RuntimeException('Encryption failed');
        }
        return implode('.', [self::PREFIX, $kid, self::b64($iv), self::b64($tag), self::b64($cipher)]);
    }

    /**
     * Decrypts a string produced by encryptString().
     *
     * @param string $payload
     * @return string
     * @throws DecryptException when the payload is invalid, tampered or the key is unknown
     */
    public static function decryptString(string $payload): string
    {
        self::boot();
        $parts = explode('.', $payload);
        if (count($parts) !== 5 || $parts[0] !== self::PREFIX) {
            throw new DecryptException('Invalid encrypted payload');
        }
        [, $kid, $iv, $tag, $cipher] = $parts;
        if (!isset(self::$keys[$kid])) {
            throw new DecryptException("Unknown encryption key '{$kid}'");
        }

        $plain = openssl_decrypt(self::unb64($cipher), self::CIPHER, self::$keys[$kid], OPENSSL_RAW_DATA, self::unb64($iv), self::unb64($tag), self::aad($kid));
        if ($plain === false) {
            throw new DecryptException('The payload was tampered with or the key is wrong');
        }
        return $plain;
    }

    /**
     * Tells whether a value looks like a ciphertext of this class.
     *
     * @param mixed $value
     * @return bool
     */
    public static function isEncrypted(mixed $value): bool
    {
        return is_string($value) && str_starts_with($value, self::PREFIX . '.') && substr_count($value, '.') === 4;
    }

    /**
     * Returns the id of the current key.
     *
     * @return string
     */
    public static function currentKeyId(): string
    {
        self::boot();
        return (string) self::$current;
    }

    /**
     * Generates a new random key in 'base64:...' form.
     *
     * @return string
     */
    public static function generateKey(): string
    {
        return 'base64:' . base64_encode(random_bytes(32));
    }

    /**
     * Loads the keys from env on first use.
     *
     * @return void keys are loaded
     */
    private static function boot(): void
    {
        if (self::$current === null) {
            self::loadFromEnv();
        }
    }

    /**
     * Additional authenticated data: binds the ciphertext to its format and key id.
     *
     * @param string $kid
     * @return string
     */
    private static function aad(string $kid): string
    {
        return self::PREFIX . '.' . $kid;
    }

    /**
     * Splits "kid:base64:..." into id and key.
     *
     * @param string $value
     * @param string $defaultId id when there is no prefix
     * @return array{0: string, 1: string}
     */
    private static function splitKey(string $value, string $defaultId): array
    {
        if (preg_match('/^([A-Za-z0-9_-]+):(base64:.+)$/', $value, $m)) {
            return [$m[1], $m[2]];
        }
        return [$defaultId, $value];
    }

    /**
     * Decodes a key and checks its length.
     *
     * @param string $key 'base64:...' or 32 raw bytes
     * @return string raw key
     * @throws \InvalidArgumentException when it is not 32 bytes
     */
    private static function parseKey(string $key): string
    {
        $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
        if (!is_string($raw) || strlen($raw) !== 32) {
            throw new \InvalidArgumentException('Encryption keys must be 32 bytes (AES-256)');
        }
        return $raw;
    }

    /**
     * Reads an env var from getenv/$_ENV/$_SERVER.
     *
     * @param string $name
     * @return string|null
     */
    private static function env(string $name): ?string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
        return $value === false || $value === null ? null : (string) $value;
    }

    /**
     * base64url encode without padding.
     *
     * @param string $raw
     * @return string
     */
    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /**
     * base64url decode.
     *
     * @param string $encoded
     * @return string
     * @throws DecryptException when not valid base64url
     */
    private static function unb64(string $encoded): string
    {
        $raw = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($raw === false) {
            throw new DecryptException('Invalid encrypted payload encoding');
        }
        return $raw;
    }
}
