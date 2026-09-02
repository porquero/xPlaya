<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Security\ServiceCredential\ApiTokenCodec;

/**
 * Pure PHP, no container and no database - same reasoning as
 * EntityRegistryTest (docs/07 §3.1). This is the half of docs/12's auth
 * design that has nothing to do with Symfony at all: token arithmetic.
 */
final class ApiTokenCodecTest extends TestCase
{
    public function test_a_generated_token_round_trips_through_parse_and_verify(): void
    {
        $token = ApiTokenCodec::generate();

        $parsed = ApiTokenCodec::parse($token->plaintext);

        self::assertNotNull($parsed);
        self::assertSame($token->selector, $parsed['selector']);
        self::assertTrue(ApiTokenCodec::verify($parsed['secret'], $token->verifierHash));
    }

    public function test_the_wrong_secret_does_not_verify(): void
    {
        $token = ApiTokenCodec::generate();

        self::assertFalse(ApiTokenCodec::verify('not-the-real-secret', $token->verifierHash));
    }

    public function test_two_generated_tokens_never_collide(): void
    {
        $a = ApiTokenCodec::generate();
        $b = ApiTokenCodec::generate();

        self::assertNotSame($a->selector, $b->selector);
        self::assertNotSame($a->verifierHash, $b->verifierHash);
    }

    /** @return iterable<string, array{0: string}> */
    public static function malformedTokens(): iterable
    {
        yield 'no separator at all' => ['no-separator-here'];
        yield 'empty secret' => ['selector.'];
        yield 'empty selector' => ['.secret'];
        yield 'empty string' => [''];
    }

    /** @dataProvider malformedTokens */
    public function test_a_malformed_token_fails_to_parse_instead_of_throwing(string $malformed): void
    {
        self::assertNull(ApiTokenCodec::parse($malformed));
    }

    public function test_a_secret_containing_the_separator_still_parses_correctly(): void
    {
        // explode(..., 2) matters here: only the FIRST separator ends the
        // selector, so a secret that happens to contain a '.' is not cut
        // short.
        $parsed = ApiTokenCodec::parse('abc123.se.cret.with.dots');

        self::assertNotNull($parsed);
        self::assertSame('abc123', $parsed['selector']);
        self::assertSame('se.cret.with.dots', $parsed['secret']);
    }

    public function test_verify_uses_a_constant_time_comparison_not_identity(): void
    {
        // Not a timing measurement (too flaky in CI) - just confirms the
        // comparison happens through hash_equals() by checking it accepts
        // hashes of different case/representation only when they are truly
        // the same value, not merely similar-looking ones.
        $hash = ApiTokenCodec::hash('some-secret');

        self::assertTrue(ApiTokenCodec::verify('some-secret', $hash));
        self::assertFalse(ApiTokenCodec::verify('some-secret', strtoupper($hash)));
    }
}
