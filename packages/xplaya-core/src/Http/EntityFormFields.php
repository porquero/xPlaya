<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\RelationType;

/**
 * Turns an entity's detailFields into the list of inputs the create/edit
 * templates render (docs/14).
 *
 * Deliberately optimistic about who may edit what: it does not ask
 * FieldSecurity whether the actor can actually EDIT each field - the write
 * path (DataAccess::create()/update(), via RowMapper::toColumns()) is the
 * real enforcement and rejects the whole submission with
 * FieldNotAllowedException if a field turns out not to be editable for this
 * actor. This is not a security gap: nothing rendered here is more than
 * what detailFields (and, for an edit, DataAccess::find()'s own masking)
 * already exposed - it only means a field this actor can read but not edit
 * shows an input that will be refused on submit, same as EspoCRM's own
 * generic UI. See docs/12's CreateEntityController docblock for the same
 * "the write path validates, the read side does not pre-guess" choice.
 *
 * System/Internal/Deprecated fields are always skipped: RowMapper's
 * isSecurable() only ever treats Standard fields as editable, so id,
 * createdAt, passwordHash and friends have no business in a form.
 */
final class EntityFormFields
{
    /**
     * @param array<string, mixed> $currentValues Logical name => value, as returned by DataAccess::find(), or [] for a new record
     * @param array<int, array{id: string, name: string}> $assignableUsers Candidates for the assignedUserId select; empty falls back to a plain text input
     * @param array<string, string> $relationLabels FK field logical name => pre-resolved display text for its current value (docs/21) - see EntityFormField's docblock
     * @return array<int, EntityFormField>
     */
    public function build(EntityMeta $meta, array $currentValues, array $assignableUsers, array $relationLabels = []): array
    {
        $fields = [];
        $belongsToTargetsByFkField = $this->belongsToTargetsByFkField($meta);

        foreach ($meta->layout->detailFields as $logicalName) {
            $field = $meta->fieldByLogicalName($logicalName);

            if ($field === null || $field->visibility !== FieldVisibility::Standard) {
                continue;
            }

            $value = $currentValues[$logicalName] ?? null;
            $label = $this->humanize($logicalName);

            // assignedUserId gets the same special treatment here as in
            // DataAccess (own-scope inheritance, assertMayAssign): it is
            // the one Standard field the UI knows the meaning of well
            // enough to offer a real picker for, rather than a raw id box.
            if ($logicalName === 'assignedUserId' && $assignableUsers !== []) {
                $options = array_map(
                    static fn (array $user): array => ['value' => $user['id'], 'label' => $user['name']],
                    $assignableUsers,
                );
                $fields[] = new EntityFormField($logicalName, $label, 'select', $value, $options);
                continue;
            }

            // A field named "{relation}Id" for a BelongsTo relation
            // (docs/20 - admin-created, or one of EntityRegistry's own
            // hardcoded ones, e.g. Contact.account) gets the search-modal
            // picker instead of a raw id text box (docs/21). Checked
            // before the generic FieldType::Id => 'text' fallback below,
            // which stays exactly as-is for a plain FK-shaped field that
            // is not actually tied to a declared relation.
            if (isset($belongsToTargetsByFkField[$logicalName])) {
                $fields[] = new EntityFormField(
                    $logicalName,
                    $label,
                    'relation',
                    $value,
                    relationTarget: $belongsToTargetsByFkField[$logicalName],
                    relationLabel: $relationLabels[$logicalName] ?? null,
                );
                continue;
            }

            $widget = match ($field->type) {
                FieldType::Text => 'textarea',
                FieldType::Int => 'number',
                // Decimal stays a string end to end (RowMapper::cast()) -
                // a number input would let the browser coerce it to a
                // float and quietly round money.
                FieldType::Decimal => 'decimal',
                FieldType::Bool => 'checkbox',
                FieldType::DateTime => 'datetime',
                // Enum has no value-set storage anywhere in the engine yet
                // (Admin\SchemaSynchronizer::UNSUPPORTED_FIELD_TYPES) - a
                // real <select> needs that catalogue to exist first, so
                // this falls back to plain text until Enum is finished.
                FieldType::Enum, FieldType::String, FieldType::Id => 'text',
            };

            $fields[] = new EntityFormField($logicalName, $label, $widget, $value);
        }

        return $fields;
    }

    /** @return array<string, string> FK field logical name ("{relation}Id") => target entity, for every BelongsTo relation on $meta. */
    private function belongsToTargetsByFkField(EntityMeta $meta): array
    {
        $map = [];
        foreach ($meta->relations as $relation) {
            if ($relation->type === RelationType::BelongsTo) {
                $map[$relation->name . 'Id'] = $relation->targetEntity;
            }
        }

        return $map;
    }

    /** 'creditLimit' -> 'Credit limit'. No i18n dictionary yet (docs/04 §7 notes one is still pending) - this is a placeholder, not that system. */
    private function humanize(string $logicalName): string
    {
        $withSpaces = (string) preg_replace('/(?<!^)[A-Z]/', ' $0', $logicalName);

        return ucfirst(strtolower($withSpaces));
    }
}
