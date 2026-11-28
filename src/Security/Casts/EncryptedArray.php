<?php

declare(strict_types=1);

namespace Exhaust\Security\Casts;

use Exhaust\Security\Crypt;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Eloquent cast that stores an array (e.g. an OAuth token set) as encrypted JSON.
 *
 *   protected $casts = ['oauth_tokens' => EncryptedArray::class];
 */
class EncryptedArray implements CastsAttributes
{
    /**
     * Decrypts and decodes the stored value.
     *
     * @param Model $model
     * @param string $key
     * @param mixed $value
     * @param array<string, mixed> $attributes
     * @return array<mixed>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null) {
            return null;
        }
        $decoded = json_decode(Crypt::decryptString((string) $value), true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Encodes and encrypts the value before storing it.
     *
     * @param Model $model
     * @param string $key
     * @param mixed $value
     * @param array<string, mixed> $attributes
     * @return string|null
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : Crypt::encryptString((string) json_encode($value, JSON_THROW_ON_ERROR));
    }
}
