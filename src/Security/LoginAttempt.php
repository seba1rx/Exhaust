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
     * @param string|null $identifierKey counter of the identifier alone, when that limit is on
     * @param int|null $decaySeconds window of the counters
     */
    public function __construct(
        private readonly CacheBlueprint $store,
        private readonly string $key,
        private readonly ?string $identifierKey = null,
        private readonly ?int $decaySeconds = null,
    ) {
    }

    /**
     * Clears the failed attempts of this identifier + IP after a correct password.
     *
     * The per-IP counter is kept: other identifiers tried from that address still count.
     * The per-identifier counter only gives back this attempt: failures from other addresses still count.
     *
     * @return void the identifier + IP starts from zero
     */
    public function succeeded(): void
    {
        $this->store->delete($this->key);
        if ($this->identifierKey !== null && $this->store->has($this->identifierKey)) {
            $this->store->increment($this->identifierKey, -1, $this->decaySeconds);
        }
    }
}
