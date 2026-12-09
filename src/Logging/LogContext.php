<?php

declare(strict_types=1);

namespace Exhaust\Logging;

use Exhaust\Tenancy\Tenant;

/**
 * Fields added to every JsonLogger entry: request_id, tenant and anything
 * set here (e.g. the delivery platform handling the request).
 *
 *   LogContext::set('platform', 'uber');
 */
final class LogContext
{
    /**
     * Shared fields
     * @var array<string, mixed>
     */
    private static array $fields = [];

    /**
     * Sets a shared field.
     *
     * @param string $key
     * @param mixed $value null removes it
     * @return void the field is added to every following log entry
     */
    public static function set(string $key, mixed $value): void
    {
        if ($value === null) {
            unset(self::$fields[$key]);
            return;
        }
        self::$fields[$key] = $value;
    }

    /**
     * The fields set with set(), without the derived ones (tenant): what to save and restore.
     *
     * @return array<string, mixed>
     */
    public static function fields(): array
    {
        return self::$fields;
    }

    /**
     * Replaces the stored fields, e.g. with an earlier fields().
     *
     * @param array<string, mixed> $fields
     * @return void only these fields remain
     */
    public static function replace(array $fields): void
    {
        self::$fields = $fields;
    }

    /**
     * Removes every shared field.
     *
     * @return void following entries only get the tenant
     */
    public static function clear(): void
    {
        self::$fields = [];
    }

    /**
     * Returns the shared fields plus the current tenant.
     *
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        $fields = self::$fields;
        try {
            $tenant = Tenant::id();
        } catch (\Throwable) {
            // a failing resolver must not break logging, nor hide the error being logged
            $tenant = null;
        }
        if ($tenant !== null) {
            $fields['tenant'] = $tenant;
        }
        return $fields;
    }
}
