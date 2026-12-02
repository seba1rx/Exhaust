<?php

declare(strict_types=1);

namespace Exhaust\Security;

use Exhaust\Contracts\CacheBlueprint;

/**
 * An attempt allowed by LoginThrottle: it stays counted unless it succeeds.
 */
final class LoginAttempt
{
    /**
     * @param CacheBlueprint $store
     * @param string $key counter of this identifier + IP
     */
    public function __construct(private readonly CacheBlueprint $store, private readonly string $key)
    {
    }

    /**
     * Clears the failed attempts of this identifier + IP after a correct password.
     *
     * The per-IP counter is kept: other identifiers tried from that address still count.
     *
     * @return void the identifier + IP starts from zero
     */
    public function succeeded(): void
    {
        $this->store->delete($this->key);
    }
}
