<?php

declare(strict_types=1);

namespace Exhaust\Security;

use Exhaust\Contracts\ReleasableSessionBlueprint;

/**
 * Per-session CSRF token for the asynchronous client.
 *
 * The shell page prints the token in a meta tag; engeen.js sends it as the
 * X-CSRF-Token header on every request that is not GET/HEAD/OPTIONS, and the
 * VerifyCsrfToken middleware (or request.csrf => true) checks it.
 *
 *   <head>{{ csrf_meta|raw }}</head>          // Csrf::metaTag()
 *
 * The token lives in the session: it survives login (the data moves to the new
 * id) and a logout starts a new one.
 */
final class Csrf
{
    /** Session key of the token */
    public const SESSION_KEY = '_exhaust_csrf';

    /** Header the client sends */
    public const HEADER = 'X-CSRF-Token';

    /**
     * Returns the token of the current session, creating it when missing.
     *
     * @return string 64 hex characters
     * @throws \LogicException when there is no active or released session
     */
    public static function token(): string
    {
        $token = $_SESSION[self::SESSION_KEY] ?? null;
        if (is_string($token) && strlen($token) === 64) {
            return $token;
        }
        if (session_status() !== PHP_SESSION_ACTIVE && !self::releasedSession()) {
            throw new \LogicException('A CSRF token needs a session: call activateSession() first');
        }
        return self::store(bin2hex(random_bytes(32)));
    }

    /**
     * Replaces the token (e.g. after a privilege change). Clients must read the new one.
     *
     * @return string the new token
     */
    public static function rotate(): string
    {
        return self::store(bin2hex(random_bytes(32)));
    }

    /**
     * Checks a token sent by the client, in constant time.
     *
     * @param string|null $token
     * @return bool false when either side is missing
     */
    public static function verify(?string $token): bool
    {
        $expected = $_SESSION[self::SESSION_KEY] ?? null;
        return is_string($expected) && $expected !== '' && is_string($token) && hash_equals($expected, $token);
    }

    /**
     * Returns the meta tag engeen.js reads the token from.
     *
     * @return string <meta name="csrf-token" content="...">
     */
    public static function metaTag(): string
    {
        return '<meta name="csrf-token" content="' . htmlspecialchars(self::token(), ENT_QUOTES, 'UTF-8') . '">';
    }

    /**
     * Writes the token to the session, reopening a released (read-only) one.
     *
     * @param string $token
     * @return string the stored token
     */
    private static function store(string $token): string
    {
        $manager = self::releasedSession() ? app()->sessionManager : null;
        if ($manager instanceof ReleasableSessionBlueprint) {
            $manager->write(function () use ($token): void {
                $_SESSION[self::SESSION_KEY] = $token;
            });
        } else {
            $_SESSION[self::SESSION_KEY] = $token;
        }
        return $token;
    }

    /**
     * Tells whether the app's session is released (read-only route), so writes need write().
     *
     * @return bool
     */
    private static function releasedSession(): bool
    {
        if (!function_exists('app')) {
            return false;
        }
        try {
            $manager = app()->sessionManager;
        } catch (\Throwable) {
            return false;
        }
        return $manager instanceof ReleasableSessionBlueprint && $manager->isReleased();
    }
}
