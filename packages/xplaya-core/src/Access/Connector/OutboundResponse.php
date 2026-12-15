<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Connector;

/**
 * What came back. A call that never got an answer (no network, timeout, a
 * destination that is not allowed) has status 0 and an error message.
 */
final class OutboundResponse
{
    public function __construct(
        public readonly int $statusCode,
        public readonly string $bodyExcerpt,
        public readonly int $durationMs,
        public readonly ?string $error = null,
        public readonly ?int $retryAfterSeconds = null,
        public readonly ?string $body = null,
    ) {
    }

    public function gotAnswer(): bool
    {
        return $this->statusCode > 0 && $this->error === null;
    }
}
