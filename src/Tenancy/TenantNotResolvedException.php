<?php

declare(strict_types=1);

namespace Exhaust\Tenancy;

/**
 * Thrown when tenant-scoped code runs without a current tenant.
 */
class TenantNotResolvedException extends \RuntimeException
{
}
