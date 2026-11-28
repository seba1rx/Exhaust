<?php

declare(strict_types=1);

namespace Exhaust\Cache;

use Exhaust\Contracts\CacheBlueprint;
use Exhaust\Support\Paths;

/**
 * Holds the default cache store used by the framework components.
 *
 * Defaults to a FileCache in <app>/storage/cache. Swap it with Cache::use()
 * (e.g. an ArrayCache in tests or a Redis-backed store in production).
 */
final class Cache
{
    /**
     * The default store, created on first use
     * @var CacheBlueprint|null
     */
    private static ?CacheBlueprint $store = null;

    /**
     * Returns the default store.
     *
     * @return CacheBlueprint
     */
    public static function store(): CacheBlueprint
    {
        return self::$store ??= new FileCache(Paths::storage('cache'));
    }

    /**
     * Replaces the default store.
     *
     * @param CacheBlueprint|null $store null to go back to the FileCache default
     * @return void the new store is used by every component from now on
     */
    public static function use(?CacheBlueprint $store): void
    {
        self::$store = $store;
    }
}
