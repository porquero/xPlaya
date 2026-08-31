<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Access\Exception\FieldNotAllowedException;
use Xplaya\Core\Domain\Entity\EntityDefinition;
use Xplaya\Core\Domain\Entity\FieldDefinition;
use Xplaya\Core\Domain\Entity\FieldType;
use Xplaya\Core\Domain\Entity\FieldVisibility;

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
    public function toPayload(EntityDefinition $definition, array $row, array $readableFields): array
    {
        $readable = array_flip($readableFields);
        $payload = [];

        foreach ($definition->fields() as $field) {
            if ($field->visibility === FieldVisibility::Internal) {
                continue; // never leaves the access layer, whatever the role says
            }

            if ($this->isSecurable($field) && !isset($readable[$field->logicalName])) {
                continue; // masked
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
    public function toColumns(EntityDefinition $definition, array $payload, array $editableFields): array
    {
        $editable = array_flip($editableFields);
        $columns = [];

        foreach ($payload as $logicalName => $value) {
            $field = $definition->fieldByLogicalName((string) $logicalName);

            // Unknown, system-managed and internal fields are all refused
            // the same way: the client does not get to set them, and
            // saying which of the three it was would only help someone
            // enumerate the schema.
            if ($field === null || !$this->isSecurable($field)) {
                throw new FieldNotAllowedException($definition->name(), (string) $logicalName);
            }

            if (!isset($editable[$field->logicalName])) {
                throw new FieldNotAllowedException($definition->name(), $field->logicalName);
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
    public function columnForReadableField(EntityDefinition $definition, string $logicalName, array $readableFields): string
    {
        $field = $definition->fieldByLogicalName($logicalName);

        if ($field === null || $field->visibility === FieldVisibility::Internal) {
            throw new FieldNotAllowedException($definition->name(), $logicalName);
        }

        if ($this->isSecurable($field) && !in_array($logicalName, $readableFields, true)) {
            // Filtering or sorting by a field you cannot read is a side
            // channel: the result set would tell you about its values.
            throw new FieldNotAllowedException($definition->name(), $logicalName);
        }

        return $field->column;
    }

    /** Standard and Sensitive are both governed by role_permission_field; System and Internal are not. */
    private function isSecurable(FieldDefinition $field): bool
    {
        return $field->visibility === FieldVisibility::Standard
            || $field->visibility === FieldVisibility::Sensitive;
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
