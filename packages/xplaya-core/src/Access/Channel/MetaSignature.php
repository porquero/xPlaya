<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

/** Checks X-Hub-Signature-256: HMAC SHA-256 of the raw body with the app secret. */
final class MetaSignature
{
    public static function matches(string $rawBody, ?string $header, string $appSecret): bool
    {
        if ($appSecret === '' || $header === null || !str_starts_with($header, 'sha256=')) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $rawBody, $appSecret), substr($header, 7));
    }
}
