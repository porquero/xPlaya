<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Access\Exception\FieldNotAllowedException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;

/**
 * The camelCase/snake_case boundary, and the place the field mask is
 * actually applied to data (docs/04).
 *
 * Pure translation - no database, no ACL decisions of its own. It is told
 * which fields are readable or editable and enforces exactly that, which
 * is what makes it testable on its own and keeps the interesting decisions
 * in one place (ScopeResolver/FieldSecurity) rather than smeared across
 * the mapping code.
 */
final class RowMapper
{
    /**
     * Raw database row -> API-shaped payload, keyed by logical name.
     *
     * A field the actor cannot read is ABSENT from the result, never
     * present as null: "you may not see this" and "this is empty" are
     * different facts and must not be confused by the consumer (docs/03).
     *
     * @param array<string, mixed> $row Raw row keyed by column
     * @param array<int, string> $readableFields Logical names from FieldSecurity
     * @return array<string, mixed>
     */
    public function toPayload(EntityMeta $meta, array $row, array $readableFields): array
    {
        $readable = array_flip($readableFields);
        $payload = [];

        foreach ($meta->fields as $field) {
            // Allow-list rather than a chain of exclusions: a field is in
            // the payload only for a positive reason. Written as
            // "skip Internal, skip masked", a fourth visibility - Deprecated -
            // would have fallen through into the payload unnoticed, which is
            // exactly what happened while adding it.
            $included = match ($field->visibility) {
                FieldVisibility::System => true,
                FieldVisibility::Standard => isset($readable[$field->logicalName]),
                // Retired: the column and its data survive, nothing reads
                // them through the engine (docs/10).
                FieldVisibility::Deprecated => false,
                // Never leaves the access layer, whatever the role says.
                FieldVisibility::Internal => false,
            };

            if (!$included) {
                continue;
            }

            if (!array_key_exists($field->column, $row)) {
                continue;
            }

            $payload[$field->logicalName] = $this->cast($field, $row[$field->column]);
        }

        return $payload;
    }

    /**
     * Incoming payload (logical names) -> columns, validating every key
     * against what this actor may edit. All or nothing: one field outside
     * the allowance rejects the whole operation rather than silently
     * dropping it, because a silent drop looks like success to the caller
     * and loses data (docs/03).
     *
     * @param array<string, mixed> $payload
     * @param array<int, string> $editableFields Logical names from FieldSecurity
     * @return array<string, mixed> Columns => values
     */
    public function toColumns(EntityMeta $meta, array $payload, array $editableFields): array
    {
        $editable = array_flip($editableFields);
        $columns = [];

        foreach ($payload as $logicalName => $value) {
            $field = $meta->fieldByLogicalName((string) $logicalName);

            // Unknown, system-managed and internal fields are all refused
            // the same way: the client does not get to set them, and
            // saying which of the three it was would only help someone
            // enumerate the schema.
            if ($field === null || !$this->isSecurable($field)) {
                throw new FieldNotAllowedException($meta->name, (string) $logicalName);
            }

            if (!isset($editable[$field->logicalName])) {
                throw new FieldNotAllowedException($meta->name, $field->logicalName);
            }

            $columns[$field->column] = $value;
        }

        return $columns;
    }

    /**
     * Logical name -> column for a filter or sort key. Separate from
     * toColumns() because reading a field and writing it are different
     * permissions, and because an unknown sort key is a caller bug rather
     * than a permission problem.
     */
    public function columnForReadableField(EntityMeta $meta, string $logicalName, array $readableFields): string
    {
        $field = $meta->fieldByLogicalName($logicalName);

        if ($field === null || $field->visibility === FieldVisibility::Internal) {
            throw new FieldNotAllowedException($meta->name, $logicalName);
        }

        if ($this->isSecurable($field) && !in_array($logicalName, $readableFields, true)) {
            // Filtering or sorting by a field you cannot read is a side
            // channel: the result set would tell you about its values.
            throw new FieldNotAllowedException($meta->name, $logicalName);
        }

        return $field->column;
    }

    /**
     * Only Standard fields are governed by role_permission_field. System
     * and Internal never were; Deprecated no longer is - a retired field
     * cannot be granted back by a role, it has to be un-deprecated first.
     */
    private function isSecurable(FieldDefinition $field): bool
    {
        return $field->visibility === FieldVisibility::Standard;
    }

    private function cast(FieldDefinition $field, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($field->type) {
            FieldType::Bool => (bool) $value,
            FieldType::Int => (int) $value,
            // Decimal stays a string on purpose: creditLimit is money, and
            // a float would quietly lose cents on the way out.
            default => $value,
        };
    }
}
