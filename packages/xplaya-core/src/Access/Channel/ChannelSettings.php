<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

/** What the administrator saved. The secrets themselves are never part of it, only whether they are there. */
final class ChannelSettings
{
    public const DEFAULT_GRAPH_VERSION = 'v27.0';

    public function __construct(
        public readonly bool $enabled = false,
        public readonly string $verifyToken = '',
        public readonly bool $hasAppSecret = false,
        public readonly bool $hasPageToken = false,
        public readonly string $graphVersion = self::DEFAULT_GRAPH_VERSION,
    ) {
    }
}
