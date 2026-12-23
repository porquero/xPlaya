<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

use Xplaya\Core\Access\Contract\ChannelGatewayInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\SecretCipherInterface;

/** The webhook side of the module: verification, signature and queueing. Nothing is processed here. */
final class ChannelInbox
{
    private bool $queued = false;

    public function __construct(
        private readonly ChannelGatewayInterface $gateway,
        private readonly SecretCipherInterface $cipher,
        private readonly IdGeneratorInterface $ids,
        private readonly MetaEventParser $parser = new MetaEventParser(),
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->gateway->settings()->enabled;
    }

    public function acceptsVerifyToken(string $token): bool
    {
        $expected = $this->gateway->settings()->verifyToken;

        return $expected !== '' && hash_equals($expected, $token);
    }

    public function acceptsSignature(string $rawBody, ?string $header): bool
    {
        $stored = $this->gateway->encryptedAppSecret();
        $secret = $stored === null ? null : $this->cipher->decrypt($stored);

        return $secret !== null && MetaSignature::matches($rawBody, $header, $secret);
    }

    /**
     * Queues what the body brings. An event Meta sends again is ignored.
     *
     * @param array<mixed> $body
     * @return int how many new events were queued
     */
    public function receive(array $body): int
    {
        $added = 0;
        foreach ($this->parser->parse($body) as $event) {
            if ($this->gateway->enqueue($this->ids->generate(), $event)) {
                $added++;
            }
        }
        $this->queued = $this->queued || $added > 0;

        return $added;
    }

    /** True once if this request queued something, so it can be processed right after answering. */
    public function takeQueuedFlag(): bool
    {
        [$queued, $this->queued] = [$this->queued, false];

        return $queued;
    }
}
