<?php

declare(strict_types=1);

namespace Exhaust\Security;

/**
 * Password hashing that refuses what bcrypt would silently truncate.
 *
 * bcrypt only uses the first 72 BYTES of a password: two long passwords with the
 * same 72-byte prefix are the same password for password_verify(). hash() rejects
 * longer passwords instead of hashing them truncated; validate the length in the
 * form with tooLong() and the same limit.
 *
 *   if (Password::tooLong($input)) { ... "at most 72 bytes" ... }
 *   $hash = Password::hash($input);
 *   Password::verify($input, $hash);
 */
final class Password
{
    /** Bytes bcrypt reads; anything after them is ignored */
    public const MAX_BYTES = 72;

    /**
     * Tells whether a password exceeds what bcrypt can hash (bytes, not characters: "ñ" is 2).
     *
     * @param string $password
     * @return bool
     */
    public static function tooLong(string $password): bool
    {
        return strlen($password) > self::MAX_BYTES;
    }

    /**
     * Hashes a password with bcrypt.
     *
     * @param string $password
     * @param int $cost bcrypt cost (10-14 is the usual range)
     * @return string the hash to store
     * @throws \InvalidArgumentException when the password is empty or longer than MAX_BYTES
     */
    public static function hash(#[\SensitiveParameter] string $password, int $cost = 12): string
    {
        if ($password === '') {
            throw new \InvalidArgumentException('The password is empty');
        }
        if (self::tooLong($password)) {
            throw new \InvalidArgumentException('The password is longer than ' . self::MAX_BYTES . ' bytes; bcrypt would ignore the rest');
        }
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => $cost]);
    }

    /**
     * Checks a password against a stored hash.
     *
     * A password longer than MAX_BYTES never matches: it could only match by its prefix.
     *
     * @param string $password
     * @param string|null $hash null (no password set) never matches
     * @return bool
     */
    public static function verify(#[\SensitiveParameter] string $password, ?string $hash): bool
    {
        if ($hash === null || $hash === '' || self::tooLong($password)) {
            return false;
        }
        return password_verify($password, $hash);
    }

    /**
     * Tells whether a stored hash should be recomputed (older cost or algorithm).
     *
     * @param string $hash
     * @param int $cost the cost used by hash()
     * @return bool
     */
    public static function needsRehash(string $hash, int $cost = 12): bool
    {
        return password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => $cost]);
    }
}
