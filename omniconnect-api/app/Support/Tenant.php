<?php

namespace App\Support;

/**
 * Holds the active business (tenant) for the current request or job.
 * Set by the ResolveBusiness middleware; jobs call Tenant::set() before touching tenant models.
 */
class Tenant
{
    private static ?string $businessId = null;

    public static function set(?string $businessId): void
    {
        self::$businessId = $businessId;
    }

    public static function id(): ?string
    {
        return self::$businessId;
    }

    public static function idOrFail(): string
    {
        if (! self::$businessId) {
            throw new \RuntimeException('No active business in context.');
        }

        return self::$businessId;
    }

    /** Run a callback scoped to a business, restoring the previous tenant afterwards. */
    public static function run(string $businessId, callable $callback): mixed
    {
        $previous = self::$businessId;
        self::$businessId = $businessId;
        try {
            return $callback();
        } finally {
            self::$businessId = $previous;
        }
    }
}
