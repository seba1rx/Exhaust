<?php

declare(strict_types=1);

namespace Exhaust\Http\Client;

/**
 * Thrown when the server can not be reached (DNS, refused, timeout).
 */
class ConnectionException extends \RuntimeException
{
}
