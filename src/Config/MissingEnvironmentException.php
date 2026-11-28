<?php

declare(strict_types=1);

namespace Exhaust\Config;

/**
 * Thrown at bootstrap when required environment variables are missing or invalid.
 */
class MissingEnvironmentException extends \RuntimeException
{
}
