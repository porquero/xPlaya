<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Connector;

/**
 * One call waiting in the outgoing queue (or already finished), with
 * everything needed to send it again without recomputing anything. It holds
 * no credential: the login is added at the moment of sending.
 */
final class OutboundCall
{
    public const PENDING = 'pending';

    public const SENDING = 'sending';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const DEAD = 'dead';

    /**
     * @param list<array{field: string, isFormula: bool, value: mixed}> $onSuccess what to write on the origin record when the call works
     */
    public function __construct(
        public readonly string $id,
        public readonly string $connectorId,
        public readonly string $operationCode,
        public readonly ?string $ruleId,
        public readonly string $entityName,
        public readonly string $recordId,
        public readonly string $idempotencyKey,
        public readonly string $requestPath,
        public readonly ?string $requestBody,
        public readonly array $onSuccess = [],
        public readonly string $status = self::PENDING,
        public readonly int $attempts = 0,
    ) {
    }
}
