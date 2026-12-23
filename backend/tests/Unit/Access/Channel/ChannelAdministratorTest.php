<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Channel;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Admin\ChannelAdministrator;
use Xplaya\Core\Infrastructure\Crypto\OpenSslSecretCipher;

final class ChannelAdministratorTest extends TestCase
{
    public function testEnablingNeedsTheAppSecretAndBlankKeepsIt(): void
    {
        $gateway = new InMemoryChannelGateway();
        $gateway->enabled = false;
        $cipher = new OpenSslSecretCipher('clave-de-la-instancia');
        $admin = new ChannelAdministrator($gateway, $cipher);

        self::assertNotSame([], $admin->save(true, 'v27.0', '', ''));
        self::assertFalse($gateway->enabled);
        self::assertNotSame([], $admin->save(false, '27', '', ''));

        self::assertSame([], $admin->save(true, 'v27.0', 'secreto', 'token-pagina'));
        $stored = $gateway->appSecret;
        self::assertNotSame('secreto', $stored);
        self::assertSame('secreto', $cipher->decrypt((string) $stored));

        self::assertSame([], $admin->save(true, 'v27.0', '', ''));
        self::assertSame($stored, $gateway->appSecret);
    }

    public function testVerifyTokenIsGeneratedOnce(): void
    {
        $gateway = new InMemoryChannelGateway();
        $gateway->verifyToken = '';
        $admin = new ChannelAdministrator($gateway, new OpenSslSecretCipher('x'));

        $first = $admin->settings()->verifyToken;

        self::assertSame(48, strlen($first));
        self::assertSame($first, $admin->settings()->verifyToken);
    }
}
