<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Http;

use Xplaya\Tests\Unit\Access\Channel\InMemoryChannelGateway;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Xplaya\Core\Access\Channel\ChannelInbox;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Http\Controller\MetaWebhookController;
use Xplaya\Core\Infrastructure\Crypto\OpenSslSecretCipher;

final class MetaWebhookControllerTest extends TestCase
{
    private const SECRET = 'secreto-de-la-app';

    private InMemoryChannelGateway $gateway;
    private ChannelInbox $inbox;

    protected function setUp(): void
    {
        $cipher = new OpenSslSecretCipher('clave-de-la-instancia');
        $this->gateway = new InMemoryChannelGateway();
        $this->gateway->appSecret = $cipher->encrypt(self::SECRET);
        $ids = new class implements IdGeneratorInterface {
            private int $next = 0;

            public function generate(): string
            {
                return 'id' . ++$this->next;
            }
        };
        $this->inbox = new ChannelInbox($this->gateway, $cipher, $ids);
    }

    private function post(string $body, string $secret = self::SECRET): Request
    {
        return Request::create('/webhooks/meta', 'POST', [], [], [], ['HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, $secret)], $body);
    }

    public function testVerificationReturnsTheChallenge(): void
    {
        $controller = new MetaWebhookController($this->inbox);
        $ok = $controller(Request::create('/webhooks/meta?hub.mode=subscribe&hub.verify_token=token-de-prueba&hub.challenge=4321'));
        $bad = $controller(Request::create('/webhooks/meta?hub.mode=subscribe&hub.verify_token=otro&hub.challenge=4321'));

        self::assertSame(200, $ok->getStatusCode());
        self::assertSame('4321', $ok->getContent());
        self::assertSame(403, $bad->getStatusCode());
    }

    public function testSignedEventIsQueuedOnce(): void
    {
        $controller = new MetaWebhookController($this->inbox);
        $body = '{"object":"page","entry":[{"id":"P","changes":[{"field":"leadgen","value":{"leadgen_id":"1"}}]}]}';

        self::assertSame(200, $controller($this->post($body))->getStatusCode());
        self::assertTrue($this->inbox->takeQueuedFlag());
        self::assertSame(200, $controller($this->post($body))->getStatusCode());
        self::assertFalse($this->inbox->takeQueuedFlag());
        self::assertCount(1, $this->gateway->events);
    }

    public function testWrongSignatureIsRefused(): void
    {
        $response = (new MetaWebhookController($this->inbox))($this->post('{"object":"page"}', 'otro'));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame([], $this->gateway->events);
    }

    public function testDisabledModuleDoesNotExist(): void
    {
        $this->gateway->enabled = false;
        $this->expectException(NotFoundHttpException::class);

        (new MetaWebhookController($this->inbox))($this->post('{}'));
    }
}
