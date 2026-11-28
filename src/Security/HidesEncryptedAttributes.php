<?php

declare(strict_types=1);

namespace Exhaust\Security;

use Exhaust\Security\Casts\Encrypted;
use Exhaust\Security\Casts\EncryptedArray;

/**
 * Eloquent trait: attributes cast as Encrypted/EncryptedArray are left out of
 * toArray()/toJson(), so secrets never leak into API responses or logs.
 */
trait HidesEncryptedAttributes
{
    /**
     * Returns the hidden attributes plus every encrypted one.
     *
     * @return array<int, string>
     */
    public function getHidden()
    {
        $encrypted = array_keys(array_filter(
            $this->getCasts(),
            static fn ($cast): bool => in_array($cast, [Encrypted::class, EncryptedArray::class], true)
        ));
        return array_values(array_unique([...parent::getHidden(), ...$encrypted]));
    }
}
