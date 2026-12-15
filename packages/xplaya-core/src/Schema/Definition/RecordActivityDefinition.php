<?php

declare(strict_types=1);

namespace Xplaya\Core\Schema\Definition;

use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldEnumOption;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\Layout;
use Xplaya\Core\Access\Meta\RelationDefinition;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Schema\EntityDefinition;

/**
 * The activity history of every record, exposed as an entity so a report (and
 * through it a dashboard panel) can count and group it like any other data:
 * movements per person, per entity, per kind or per day.
 *
 * It is read-only (see ReadOnlyEntities): the history is written by the engine
 * itself and nobody, not even a platform administrator, edits or deletes it
 * through the generic screens or the API.
 */
final class RecordActivityDefinition extends EntityDefinition
{
    public function name(): string
    {
        return 'RecordActivity';
    }

    public function table(): string
    {
        return 'record_activity';
    }

    public function fields(): array
    {
        return [
            new FieldDefinition('id', 'id', FieldType::Id, FieldVisibility::System, nullable: false),
            new FieldDefinition('parentType', 'parent_type', FieldType::String, FieldVisibility::Standard, nullable: false),
            new FieldDefinition('parentId', 'parent_id', FieldType::Id, FieldVisibility::Standard, nullable: false),
            new FieldDefinition('kind', 'kind', FieldType::Enum, FieldVisibility::Standard, nullable: false, enumOptions: [
                new FieldEnumOption('created', 'Creó'),
                new FieldEnumOption('updated', 'Actualizó'),
                new FieldEnumOption('deleted', 'Eliminó'),
                new FieldEnumOption('comment', 'Comentó'),
                new FieldEnumOption('automation_comment', 'Comentario de una regla'),
            ]),
            new FieldDefinition('actorUserId', 'actor_user_id', FieldType::Id, FieldVisibility::Standard, nullable: false),
            new FieldDefinition('body', 'body', FieldType::Text, FieldVisibility::Standard),
            new FieldDefinition('createdAt', 'created_at', FieldType::DateTime, FieldVisibility::System, nullable: false),
            new FieldDefinition('deleted', 'deleted', FieldType::Bool, FieldVisibility::System, nullable: false),
        ];
    }

    public function relations(): array
    {
        return [
            new RelationDefinition('actorUser', RelationType::BelongsTo, 'User'),
        ];
    }

    public function supportsOwnScope(): bool
    {
        return false;
    }

    public function supportsTeamScope(): bool
    {
        return false;
    }

    public function layout(): Layout
    {
        return new Layout(
            listFields: ['createdAt', 'actorUserId', 'kind', 'parentType', 'parentId'],
            detailFields: ['createdAt', 'actorUserId', 'kind', 'parentType', 'parentId', 'body'],
        );
    }

    public function searchFields(): array
    {
        return ['parentType', 'body'];
    }

    /** The history of the history would be noise. */
    public function recordsHistory(): bool
    {
        return false;
    }
}
