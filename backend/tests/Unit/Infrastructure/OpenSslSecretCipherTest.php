<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Infrastructure;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Infrastructure\Crypto\OpenSslSecretCipher;

final class OpenSslSecretCipherTest extends TestCase
{
    public function test_it_round_trips_and_does_not_store_the_plain_text(): void
    {
        $cipher = new OpenSslSecretCipher('secret-a');
        $stored = $cipher->encrypt('sk-abc');

        self::assertStringNotContainsString('sk-abc', $stored);
        self::assertSame('sk-abc', $cipher->decrypt($stored));
        self::assertNotSame($stored, $cipher->encrypt('sk-abc'), 'cada cifrado usa su propio vector');
    }

    public function test_another_secret_or_garbage_cannot_read_it(): void
    {
        $stored = (new OpenSslSecretCipher('secret-a'))->encrypt('sk-abc');

        self::assertNull((new OpenSslSecretCipher('secret-b'))->decrypt($stored));
        self::assertNull((new OpenSslSecretCipher('secret-a'))->decrypt('no-es-base64!'));
    }
}
