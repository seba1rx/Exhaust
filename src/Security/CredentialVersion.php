<?php

declare(strict_types=1);

namespace Exhaust\Security;

use Exhaust\Contracts\ReleasableSessionBlueprint;

/**
 * Ends the other sessions of a user when their credentials change.
 *
 * Keep an integer per user that grows on every password change or reset
 * (not a timestamp: two changes in the same second would share it). At login
 * the session remembers the value it saw; on every request the
 * RequireCredentialVersion middleware compares it with the current one.
 *
 *   // login and after the user's own password change
 *   app()->sessionManager->createUserSession($user->id);
 *   CredentialVersion::remember($user->credential_version);
 */
final class CredentialVersion
{
    /** Session key of the remembered version */
    public const SESSION_KEY = '_exhaust_credential_version';

    /**
     * Stores the version this session was opened with.
     *
     * @param int $version
     * @return void the session remembers it (a released session is reopened for the write)
     */
    public static function remember(int $version): void
    {
        $manager = function_exists('app') ? (app()->sessionManager ?? null) : null;
        if ($manager instanceof ReleasableSessionBlueprint && $manager->isReleased()) {
            $manager->write(function () use ($version): void {
                $_SESSION[self::SESSION_KEY] = $version;
            });
            return;
        }
        $_SESSION[self::SESSION_KEY] = $version;
    }

    /**
     * Tells whether the session was opened with the current version.
     *
     * @param int $current the user's version now
     * @return bool false when it differs or the session never remembered one
     */
    public static function matches(int $current): bool
    {
        return ($_SESSION[self::SESSION_KEY] ?? null) === $current;
    }
}
