<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * The "locked" state of a record: while it is on, the record cannot be edited
 * or deleted by a person. The state lives in its own table, keyed by entity
 * and record id, so it works for every entity - code-defined or created by an
 * administrator - without touching their tables.
 */
interface RecordLockGatewayInterface
{
    public function isLocked(string $entityName, string $recordId): bool;

    /**
     * Which of $recordIds are locked.
     *
     * @param array<int, string> $recordIds
     * @return array<int, string>
     */
    public function lockedAmong(string $entityName, array $recordIds): array;

    /** Turns the lock on or off. Idempotent. */
    public function setLocked(string $entityName, string $recordId, bool $locked, string $actorUserId): void;
}
