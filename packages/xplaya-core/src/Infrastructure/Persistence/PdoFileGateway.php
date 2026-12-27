<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\FileGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/** Plain PDO over the file table: small, fixed shape, no entity metadata involved. */
final class PdoFileGateway implements FileGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function insertPending(string $id, string $entity, string $field, string $originalName, string $mimeType, int $size, string $storageKey, string $uploadedById): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('file')}
                (id, entity_name, field_name, record_id, original_name, mime_type, size_bytes, storage_key, uploaded_by_id, created_at, deleted)
             VALUES (:id, :entity, :field, NULL, :name, :mime, :size, :key, :by, NOW(), 0)"
        );
        $stmt->execute(['id' => $id, 'entity' => $entity, 'field' => $field, 'name' => $originalName, 'mime' => $mimeType, 'size' => $size, 'key' => $storageKey, 'by' => $uploadedById]);
    }

    public function find(string $id): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, entity_name, field_name, record_id, original_name, mime_type, size_bytes, storage_key, uploaded_by_id
             FROM {$this->naming->physical('file')}
             WHERE id = :id AND deleted = 0"
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return [
            'id' => (string) $row['id'],
            'entity' => (string) $row['entity_name'],
            'field' => (string) $row['field_name'],
            'recordId' => $row['record_id'] === null ? null : (string) $row['record_id'],
            'originalName' => (string) $row['original_name'],
            'mimeType' => (string) $row['mime_type'],
            'size' => (int) $row['size_bytes'],
            'storageKey' => (string) $row['storage_key'],
            'uploadedById' => (string) $row['uploaded_by_id'],
        ];
    }

    public function findNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (string $id): bool => $id !== '')));
        if ($ids === []) {
            return [];
        }

        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT id, original_name, size_bytes FROM {$this->naming->physical('file')} WHERE deleted = 0 AND id IN ({$marks})");
        $stmt->execute($ids);

        $found = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $found[(string) $row['id']] = ['originalName' => (string) $row['original_name'], 'size' => (int) $row['size_bytes']];
        }

        // In the order asked for: a field keeps its files as they were added.
        $out = [];
        foreach ($ids as $id) {
            if (isset($found[$id])) {
                $out[$id] = $found[$id];
            }
        }

        return $out;
    }

    public function markAttached(string $id, string $recordId): void
    {
        $stmt = $this->pdo->prepare("UPDATE {$this->naming->physical('file')} SET record_id = :record WHERE id = :id");
        $stmt->execute(['record' => $recordId, 'id' => $id]);
    }

    public function markDeleted(string $id): void
    {
        $stmt = $this->pdo->prepare("UPDATE {$this->naming->physical('file')} SET deleted = 1, deleted_at = NOW() WHERE id = :id");
        $stmt->execute(['id' => $id]);
    }

    public function findPurgeable(int $olderThanSeconds): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, storage_key FROM {$this->naming->physical('file')}
             WHERE (deleted = 1 AND deleted_at < DATE_SUB(NOW(), INTERVAL :seconds SECOND))
                OR (deleted = 0 AND record_id IS NULL AND created_at < DATE_SUB(NOW(), INTERVAL :seconds2 SECOND))"
        );
        $stmt->execute(['seconds' => $olderThanSeconds, 'seconds2' => $olderThanSeconds]);

        return array_map(
            static fn (array $row): array => ['id' => (string) $row['id'], 'storageKey' => (string) $row['storage_key']],
            $stmt->fetchAll(PDO::FETCH_ASSOC),
        );
    }

    public function remove(string $id): void
    {
        $stmt = $this->pdo->prepare("DELETE FROM {$this->naming->physical('file')} WHERE id = :id");
        $stmt->execute(['id' => $id]);
    }
}
