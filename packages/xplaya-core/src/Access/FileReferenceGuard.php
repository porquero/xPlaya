<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Access\Contract\FileGatewayInterface;
use Xplaya\Core\Access\Exception\InvalidFileException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldType;

/**
 * Keeps a file field honest. The only value a file field accepts is the id of
 * a file that was uploaded for that very field: by the person saving, still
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
            if ($field->type !== FieldType::File || !array_key_exists($field->column, $columns)) {
                continue;
            }
            $value = $columns[$field->column];
            if ($value === null || $value === '') {
                continue;
            }
            // Keeping the file already there is always fine.
            if ($currentRow !== null && ($currentRow[$field->column] ?? null) === $value) {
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

    /**
     * After the row is written: the new file becomes the record's, the one it
     * replaces (or the one that was cleared) is marked deleted.
     *
     * @param array<string, mixed> $columns
     * @param array<string, mixed>|null $currentRow
     */
    public function attach(EntityMeta $meta, array $columns, string $recordId, ?array $currentRow): void
    {
        foreach ($meta->fields as $field) {
            if ($field->type !== FieldType::File || !array_key_exists($field->column, $columns)) {
                continue;
            }
            $new = $columns[$field->column];
            $old = $currentRow[$field->column] ?? null;
            if ($new === $old) {
                continue;
            }
            if (is_string($new) && $new !== '') {
                $this->files->markAttached($new, $recordId);
            }
            if (is_string($old) && $old !== '') {
                $this->files->markDeleted($old);
            }
        }
    }
}
