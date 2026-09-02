<?php

declare(strict_types=1);

namespace Xplaya\Core\Security\ServiceCredential;

/**
 * Generates and verifies service-credential tokens as selector + verifier
 * (docs/12 section 2). Deliberately NOT password_hash()/bcrypt: a token is
 * 32 random bytes from random_bytes(), not something a person chose, so
 * there is no dictionary of candidates to make expensive to try - a fast
 * hash bought nothing there and would only slow down every request. What a
 * fast hash cannot do on its own is answer "does a credential with THIS
 * value exist" without an indexed column to look it up by; the selector is
 * that column, stored in the clear, while the verifier is what proves the
 * token is genuine and is never stored in the clear.
 *
 * Deliberately free of any Symfony dependency, unlike the rest of
 * Security/ - this is pure token arithmetic, testable without booting
 * anything.
 */
final class ApiTokenCodec
{
    private const SELECTOR_BYTES = 12;
    private const SECRET_BYTES = 32;
    private const SEPARATOR = '.';

    public static function generate(): GeneratedApiToken
    {
        $selector = bin2hex(random_bytes(self::SELECTOR_BYTES));
        $secret = bin2hex(random_bytes(self::SECRET_BYTES));

        return new GeneratedApiToken(
            plaintext: $selector . self::SEPARATOR . $secret,
            selector: $selector,
            verifierHash: self::hash($secret),
        );
    }

    /**
     * Splits a bearer token into its selector (to look the credential up)
     * and secret (to verify it once found). Returns null for anything that
     * does not have the expected shape - a malformed token is simply not
     * found, never a reason to throw from deep inside request handling.
     *
     * @return array{selector: string, secret: string}|null
     */
    public static function parse(string $token): ?array
    {
        $parts = explode(self::SEPARATOR, $token, 2);

        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        return ['selector' => $parts[0], 'secret' => $parts[1]];
    }

    /** What gets stored and compared against - never the secret itself. */
    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * Constant-time comparison against the stored hash. Never compare
     * hashes with `===` - a length/prefix side channel is still a side
     * channel even when the thing being compared is itself a hash.
     */
    public static function verify(string $secret, string $storedHash): bool
    {
        return hash_equals($storedHash, self::hash($secret));
    }
}
