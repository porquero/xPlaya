<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

/** One thing Meta told us about, ready to be queued. */
final class IncomingEvent
{
    public const KIND_LEADGEN = 'leadgen';
    public const KIND_MESSAGE = 'message';

    public const PLATFORM_PAGE = 'page';
    public const PLATFORM_INSTAGRAM = 'instagram';

    /**
     * @param string $externalKey What Meta would repeat if it sent the same thing again.
     * @param string $personKey Events with the same value are handled one at a time, in order.
     * @param int $eventTime Unix seconds; Meta does not deliver in order.
     * @param array<string, mixed> $payload Only what the processing needs.
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $platform,
        public readonly string $externalKey,
        public readonly string $personKey,
        public readonly int $eventTime,
        public readonly array $payload,
    ) {
    }
}
