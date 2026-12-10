<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Encrypts a secret (such as an API key) before it is stored, and reads it
 * back. The stored text is never the secret itself.
 */
interface SecretCipherInterface
{
    public function encrypt(string $plain): string;

    /** Null when the text was not produced by this cipher or the key changed. */
    public function decrypt(string $stored): ?string;
}
