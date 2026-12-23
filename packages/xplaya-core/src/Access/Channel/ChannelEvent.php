<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

/** A queued event claimed by one run to be processed. */
final class ChannelEvent
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public readonly string $id,
        public readonly string $kind,
        public readonly string $platform,
        public readonly string $personKey,
        public readonly array $payload,
        public readonly int $attempts,
    ) {
    }
}
