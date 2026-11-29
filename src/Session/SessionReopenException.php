<?php

declare(strict_types=1);

namespace Exhaust\Session;

/**
 * Thrown when a released session can not be started again
 * (usually because output was already sent).
 */
final class SessionReopenException extends \RuntimeException
{
}
