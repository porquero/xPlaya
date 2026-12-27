<?php

declare(strict_types=1);

namespace Xplaya\Core\Schema\Definition;

use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\Layout;
use Xplaya\Core\Access\Meta\RelationDefinition;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Schema\EntityDefinition;

final class TaskDefinition extends EntityDefinition
{
    public function name(): string
    {
        return 'Task';
    }

    public function table(): string
    {
        return 'task';
    }

    public function fields(): array
    {
        return [
            new FieldDefinition('id', 'id', FieldType::Id, FieldVisibility::System, nullable: false),
            new FieldDefinition('name', 'name', FieldType::String, FieldVisibility::Standard, nullable: false, required: true),
            new FieldDefinition('description', 'description', FieldType::Text, FieldVisibility::Standard),
            new FieldDefinition('status', 'status', FieldType::Enum, FieldVisibility::Standard, nullable: false),
            new FieldDefinition('dateEnd', 'date_end', FieldType::DateTime, FieldVisibility::Standard),
            // The ONLY relation mechanism a Task uses to attach to an Account or a Contact - see RelationType::LinkParent.
            new FieldDefinition('parentType', 'parent_type', FieldType::String, FieldVisibility::Standard),
            new FieldDefinition('parentId', 'parent_id', FieldType::Id, FieldVisibility::Standard),
            new FieldDefinition('createdAt', 'created_at', FieldType::DateTime, FieldVisibility::System, nullable: false),
            new FieldDefinition('modifiedAt', 'modified_at', FieldType::DateTime, FieldVisibility::System, nullable: false),
            new FieldDefinition('createdById', 'created_by_id', FieldType::Id, FieldVisibility::System),
            new FieldDefinition('modifiedById', 'modified_by_id', FieldType::Id, FieldVisibility::System),
            new FieldDefinition('assignedUserId', 'assigned_user_id', FieldType::Id, FieldVisibility::Standard),
            new FieldDefinition('deleted', 'deleted', FieldType::Bool, FieldVisibility::System, nullable: false),
        ];
    }

    public function relations(): array
    {
        return [
            new RelationDefinition('parent', RelationType::LinkParent, '*'),
            new RelationDefinition('teams', RelationType::ManyToMany, 'Team', viaTable: 'entity_team'),
        ];
    }

    public function supportsOwnScope(): bool
    {
        return true;
    }

    public function supportsTeamScope(): bool
    {
        return true;
    }

    public function layout(): Layout
    {
        return new Layout(
            listFields: ['name', 'status', 'dateEnd', 'assignedUserId'],
            // createdAt/modifiedAt no van acá - la franja fija de
            // auditoría ya los muestra arriba del detalle,
            // repetirlos acá era un duplicado literal.
            detailFields: ['name', 'description', 'status', 'dateEnd', 'parentType', 'parentId', 'assignedUserId'],
        );
    }
}
