<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\RelationType;

/**
 * Which list columns carry a link. A column the administrator has decided
 * about uses that choice; one without a saved choice keeps the historical
 * behaviour: the first column and every relation column (a polymorphic parent
 * included) are linked.
 */
final class ColumnLinks
{
    private const USER_FIELDS = ['assignedUserId', 'createdById', 'modifiedById'];

    /**
     * @param array<int, string> $columns
     * @param array<string, bool> $saved
     * @return array<string, bool>
     */
    public static function resolve(EntityMeta $meta, array $columns, array $saved): array
    {
        $relationFields = self::relationFields($meta) + self::parentFields($meta);
        $links = [];
        foreach ($columns as $i => $name) {
            $links[$name] = $saved[$name] ?? ($i === 0 || isset($relationFields[$name]));
        }

        return $links;
    }

    /** @return array<string, string> foreign-key field => target entity */
    public static function relationFields(EntityMeta $meta): array
    {
        // The user columns every record can have point at a user even where the
        // entity declares no relation for them.
        $fields = [];
        foreach (self::USER_FIELDS as $name) {
            if ($meta->fieldByLogicalName($name) !== null) {
                $fields[$name] = 'User';
            }
        }
        foreach ($meta->relations as $relation) {
            if ($relation->type === RelationType::BelongsTo) {
                $fields[$relation->name . 'Id'] = $relation->targetEntity;
            }
        }

        return $fields;
    }

    /**
     * A polymorphic parent points at a different entity on each record, so its
     * target comes from the type column of the row.
     *
     * @return array<string, string> parent id field => parent type field
     */
    public static function parentFields(EntityMeta $meta): array
    {
        $fields = [];
        foreach (ParentLinkOptions::relationNames($meta) as $name) {
            $fields[$name . 'Id'] = $name . 'Type';
        }

        return $fields;
    }
}
