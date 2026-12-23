<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

/** An event as the administration screen lists it. It carries no content: no message text and no personal data. */
final class ChannelEventRow
{
    public function __construct(
        public readonly string $id,
        public readonly string $kind,
        public readonly string $platform,
        public readonly string $status,
        public readonly int $attempts,
        public readonly ?string $errorMessage,
        public readonly string $createdAt,
        public readonly ?string $finishedAt,
    ) {
    }
}
