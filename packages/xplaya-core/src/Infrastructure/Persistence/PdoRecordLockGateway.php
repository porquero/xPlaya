<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\RecordLockGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Reads and writes the lock state of records with plain PDO. The row is never
 * deleted: unlocking sets is_locked to 0, so who locked it last and when stays
 * on record.
 */
final class PdoRecordLockGateway implements RecordLockGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function isLocked(string $entityName, string $recordId): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM {$this->naming->physical('record_lock')}
             WHERE entity_name = :entity AND record_id = :id AND is_locked = 1"
        );
        $stmt->execute(['entity' => $entityName, 'id' => $recordId]);

        return $stmt->fetchColumn() !== false;
    }

    public function lockedAmong(string $entityName, array $recordIds): array
    {
        if ($recordIds === []) {
            return [];
        }

        $recordIds = array_values(array_unique(array_map('strval', $recordIds)));
        $placeholders = implode(',', array_fill(0, count($recordIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT record_id FROM {$this->naming->physical('record_lock')}
             WHERE entity_name = ? AND is_locked = 1 AND record_id IN ({$placeholders})"
        );
        $stmt->execute([$entityName, ...$recordIds]);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function setLocked(string $entityName, string $recordId, bool $locked, string $actorUserId): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('record_lock')} (entity_name, record_id, is_locked, changed_by_id)
             VALUES (:entity, :id, :locked, :actor)
             ON DUPLICATE KEY UPDATE is_locked = VALUES(is_locked), changed_by_id = VALUES(changed_by_id)"
        );
        $stmt->execute(['entity' => $entityName, 'id' => $recordId, 'locked' => $locked ? 1 : 0, 'actor' => $actorUserId]);
    }
}
