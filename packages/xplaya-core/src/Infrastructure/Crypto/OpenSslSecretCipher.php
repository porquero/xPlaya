<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Crypto;

use Xplaya\Core\Access\Contract\SecretCipherInterface;

/**
 * AES-256-GCM with a key derived from the instance secret (APP_SECRET).
 * Changing that secret makes stored values unreadable: they must be entered
 * again.
 */
final class OpenSslSecretCipher implements SecretCipherInterface
{
    private const CIPHER = 'aes-256-gcm';

    public function __construct(private readonly string $secret)
    {
        if (trim($secret) === '') {
            throw new \InvalidArgumentException('Falta el secreto de la instancia (APP_SECRET).');
        }
    }

    public function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipherText = openssl_encrypt($plain, self::CIPHER, $this->key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipherText === false) {
            throw new \RuntimeException('No se pudo cifrar el valor.');
        }

        return base64_encode($iv . $tag . $cipherText);
    }

    public function decrypt(string $stored): ?string
    {
        $raw = base64_decode($stored, true);
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }

        $plain = openssl_decrypt(substr($raw, 28), self::CIPHER, $this->key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));

        return $plain === false ? null : $plain;
    }

    private function key(): string
    {
        return hash('sha256', 'xplaya.secret-cipher|' . $this->secret, true);
    }
}
