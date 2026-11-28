<?php

declare(strict_types=1);

namespace Exhaust\Security;

/**
 * Thrown when a ciphertext can not be decrypted (tampered, wrong or unknown key).
 */
class DecryptException extends \RuntimeException
{
}
