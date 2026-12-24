<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\RelationType;

/**
 * The fields and relations of every entity, as the rule editor offers them to
 * build actions from. A relation names its target; the target's fields are
 * read from that entity's own entry.
 */
final class AutomationFieldPalette
{
    /**
     * @param array<string, EntityMeta> $entities
     * @return array<string, array<string, mixed>>
     */
    public static function build(array $entities, Labels $labels): array
    {
        $palette = [];
        foreach ($entities as $name => $meta) {
            $fields = [];
            $system = [];
            foreach ($meta->fields as $field) {
                if ($field->visibility === FieldVisibility::Internal || $field->visibility === FieldVisibility::Deprecated) {
                    continue;
                }
                $row = [
                    'name' => $field->logicalName,
                    'label' => $labels->field($name, $field->logicalName),
                    'type' => $field->type->value,
                    // The same rule the validator applies to what a rule writes.
                    'writable' => $field->visibility === FieldVisibility::Standard,
                    'numeric' => $field->type === FieldType::Int || $field->type === FieldType::Decimal,
                    'buttons' => $field->actionsTarget !== null || $field->matrixActions,
                    // Only a matrix field takes who may answer in the rule.
                    'matrix' => $field->matrixActions,
                ];
                if ($row['writable']) {
                    $fields[] = $row;
                } else {
                    $system[] = $row;
                }
            }

            $relations = [];
            foreach ($meta->relations as $relation) {
                // A polymorphic parent needs the rule to say which entity it
                // means, and teams are not something a rule fills field by field.
                if (in_array($relation->type, [RelationType::LinkParent, RelationType::PolymorphicChildren], true)
                    || $relation->name === 'teams' || !isset($entities[$relation->targetEntity])) {
                    continue;
                }
                $relations[] = [
                    'name' => $relation->name,
                    'label' => $labels->field($name, $relation->name),
                    'target' => $relation->targetEntity,
                    'many' => in_array($relation->type, [RelationType::HasMany, RelationType::ManyToMany], true),
                    'parent' => $relation->type === RelationType::BelongsTo,
                ];
            }

            $palette[$name] = ['label' => $labels->entity($name), 'history' => $meta->recordsHistory, 'fields' => [...$fields, ...$system], 'relations' => $relations];
        }

        return $palette;
    }
}
