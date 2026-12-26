<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Access\Contract\FileGatewayInterface;
use Xplaya\Core\Access\Exception\InvalidFileException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FileList;

/**
 * Keeps a file field honest. The only values a file field accepts are ids of
 * files that were uploaded for that very field: by the person saving, still
 * waiting to be attached, or already attached to this same record. Without
 * this, anyone able to write the field could point it at another record's
 * file and then read it through their own record.
 */
final class FileReferenceGuard
{
    public function __construct(private readonly FileGatewayInterface $files)
    {
    }

    /**
     * @param array<string, mixed> $columns by column name, as about to be written
     * @param array<string, mixed>|null $currentRow the stored row on an update
     */
    public function assertReferences(EntityMeta $meta, array $columns, ?array $currentRow, UserContext $actor): void
    {
        foreach ($meta->fields as $field) {
            if (!$this->holdsFiles($field->type) || !array_key_exists($field->column, $columns)) {
                continue;
            }
            // Keeping the files already there is always fine.
            $current = $this->ids($field->type, $currentRow[$field->column] ?? null);
            foreach ($this->ids($field->type, $columns[$field->column]) as $value) {
                if (in_array($value, $current, true)) {
                    continue;
                }

                $file = is_string($value) ? $this->files->find($value) : null;
                $ownedHere = $file !== null
                    && $file['entity'] === $meta->name
                    && $file['field'] === $field->logicalName
                    && $file['recordId'] === null
                    && $file['uploadedById'] === $actor->userId;
                if (!$ownedHere) {
                    throw new InvalidFileException($field->logicalName, 'el archivo no es válido, súbelo de nuevo.');
                }
            }
        }
    }

    /**
     * After the row is written: the new files become the record's, the ones
     * replaced or removed are marked deleted.
     *
     * @param array<string, mixed> $columns
     * @param array<string, mixed>|null $currentRow
     */
    public function attach(EntityMeta $meta, array $columns, string $recordId, ?array $currentRow): void
    {
        foreach ($meta->fields as $field) {
            if (!$this->holdsFiles($field->type) || !array_key_exists($field->column, $columns)) {
                continue;
            }
            $new = $this->ids($field->type, $columns[$field->column]);
            $old = $this->ids($field->type, $currentRow[$field->column] ?? null);
            foreach ($new as $id) {
                if (is_string($id) && !in_array($id, $old, true)) {
                    $this->files->markAttached($id, $recordId);
                }
            }
            foreach ($old as $id) {
                if (is_string($id) && !in_array($id, $new, true)) {
                    $this->files->markDeleted($id);
                }
            }
        }
    }

    private function holdsFiles(FieldType $type): bool
    {
        return $type === FieldType::File || $type === FieldType::Files;
    }

    /** @return list<mixed> the file ids a stored or submitted value refers to */
    private function ids(FieldType $type, mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        return $type === FieldType::Files ? FileList::parse($value) : [$value];
    }
}
