<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

/** The exchange with one person on one platform. */
final class Conversation
{
    public const BY_AGENT = 'agent';
    public const DERIVED = 'derived';

    public function __construct(
        public readonly string $id,
        public readonly string $platform,
        public readonly string $senderId,
        public readonly string $status = self::BY_AGENT,
        public readonly ?string $recordId = null,
        public readonly bool $disclosed = false,
        public readonly int $lastInboundAt = 0,
    ) {
    }

    /** The external identifier of the person's record. */
    public function externalId(): string
    {
        return ($this->platform === IncomingEvent::PLATFORM_INSTAGRAM ? 'ig_' : 'fb_') . $this->senderId;
    }
}
