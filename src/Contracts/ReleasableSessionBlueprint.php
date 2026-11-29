<?php

declare(strict_types=1);

namespace Exhaust\Contracts;

use Exhaust\Session\SessionReopenException;

/**
 * A session manager that can release the PHP session lock mid-request.
 *
 * PHP's file handler locks the session file from session_start() until the
 * end of the request, so parallel requests of one user run one after the
 * other. App releases the lock before the controller of a read-only route.
 */
interface ReleasableSessionBlueprint
{
    /**
     * Writes the session and releases its lock; $_SESSION stays readable.
     *
     * @return void the session is written and closed (no-op when it is not active)
     */
    public function release(): void;

    /**
     * Starts the released session again with the same id. Session cookies stay
     * enabled, so a logout/login right after reopening sends the new id (the
     * Set-Cookie of the same name replaces the earlier one).
     *
     * $_SESSION is reloaded from storage, so changes made while released are lost.
     *
     * @return void the session is active again (no-op when it was not released)
     * @throws SessionReopenException when output already started or the session can not start
     */
    public function reopen(): void;

    /**
     * Runs a callback with the session open, and releases it again afterwards
     * when it was released before.
     *
     * @param callable(): mixed $callback writes to $_SESSION
     * @return mixed what the callback returned
     * @throws SessionReopenException when the session can not be reopened
     */
    public function write(callable $callback): mixed;

    /**
     * Tells whether release() ran and the session was not reopened since.
     *
     * @return bool
     */
    public function isReleased(): bool;

    /**
     * Tells whether $_SESSION changed after release() (those changes are not saved).
     *
     * @return bool
     */
    public function modifiedWhileReleased(): bool;
}
