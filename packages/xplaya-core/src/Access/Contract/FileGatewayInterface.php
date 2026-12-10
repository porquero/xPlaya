<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/** The metadata of uploaded files (the table behind every file field). */
interface FileGatewayInterface
{
    public function insertPending(string $id, string $entity, string $field, string $originalName, string $mimeType, int $size, string $storageKey, string $uploadedById): void;

    /** @return array{id: string, entity: string, field: string, recordId: ?string, originalName: string, mimeType: string, size: int, storageKey: string, uploadedById: string}|null */
    public function find(string $id): ?array;

    /** @param array<int, string> $ids @return array<string, array{originalName: string, size: int}> by id */
    public function findNames(array $ids): array;

    public function markAttached(string $id, string $recordId): void;

    /** Soft delete: the row stays, the bytes are removed later by the purge command. */
    public function markDeleted(string $id): void;

    /** @return array<int, array{id: string, storageKey: string}> files marked deleted or never attached for longer than $olderThanSeconds */
    public function findPurgeable(int $olderThanSeconds): array;

    public function remove(string $id): void;
}
