<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Connector;

/** One line of the outgoing queue as the administration screen shows it, with its outcome. */
final class OutboundCallRow
{
    public function __construct(
        public readonly string $id,
        public readonly string $connectorId,
        public readonly string $operationCode,
        public readonly string $entityName,
        public readonly string $recordId,
        public readonly string $status,
        public readonly int $attempts,
        public readonly string $nextAttemptAt,
        public readonly ?int $httpStatus,
        public readonly ?string $errorMessage,
        public readonly ?string $responseExcerpt,
        public readonly string $requestPath,
        public readonly ?string $requestBody,
        public readonly string $createdAt,
        public readonly ?string $finishedAt,
        public readonly bool $purged,
    ) {
    }

    /** A call can be sent again only while its content is still there. */
    public function canRetry(): bool
    {
        return !$this->purged && in_array($this->status, [OutboundCall::FAILED, OutboundCall::DEAD], true);
    }

    public function canDiscard(): bool
    {
        return in_array($this->status, [OutboundCall::PENDING, OutboundCall::FAILED], true);
    }
}
