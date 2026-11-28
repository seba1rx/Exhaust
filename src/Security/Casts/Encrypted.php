<?php

declare(strict_types=1);

namespace Exhaust\Security\Casts;

use Exhaust\Security\Crypt;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Eloquent cast that stores a string column encrypted with Crypt (AES-256-GCM).
 *
 *   protected $casts = ['client_secret' => Encrypted::class];
 *
 * The column must be TEXT (ciphertexts are longer than the plain value).
 */
class Encrypted implements CastsAttributes
{
    /**
     * Decrypts the stored value.
     *
     * @param Model $model
     * @param string $key
     * @param mixed $value
     * @param array<string, mixed> $attributes
     * @return string|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : Crypt::decryptString((string) $value);
    }

    /**
     * Encrypts the value before storing it.
     *
     * @param Model $model
     * @param string $key
     * @param mixed $value
     * @param array<string, mixed> $attributes
     * @return string|null
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : Crypt::encryptString((string) $value);
    }
}
