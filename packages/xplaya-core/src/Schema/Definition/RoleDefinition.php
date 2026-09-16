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

final class RoleDefinition extends EntityDefinition
{
    public function name(): string
    {
        return 'Role';
    }

    public function table(): string
    {
        return 'role';
    }

    public function fields(): array
    {
        return [
            new FieldDefinition('id', 'id', FieldType::Id, FieldVisibility::System, nullable: false),
            new FieldDefinition('name', 'name', FieldType::String, FieldVisibility::Standard, nullable: false),
            new FieldDefinition('description', 'description', FieldType::String, FieldVisibility::Standard),
            new FieldDefinition('isSynthetic', 'is_synthetic', FieldType::Bool, FieldVisibility::Standard, nullable: false),
            new FieldDefinition('grantsFullEntityAccess', 'grants_full_entity_access', FieldType::Bool, FieldVisibility::Standard, nullable: false),
            new FieldDefinition('createdAt', 'created_at', FieldType::DateTime, FieldVisibility::System, nullable: false),
            new FieldDefinition('modifiedAt', 'modified_at', FieldType::DateTime, FieldVisibility::System, nullable: false),
            new FieldDefinition('deleted', 'deleted', FieldType::Bool, FieldVisibility::System, nullable: false),
        ];
    }

    public function relations(): array
    {
        return [
            new RelationDefinition('users', RelationType::ManyToMany, 'User', viaTable: 'user_role'),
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
            listFields: ['name', 'isSynthetic', 'grantsFullEntityAccess'],
            // createdAt/modifiedAt no van acá - la franja fija de
            // auditoría ya los muestra arriba del detalle,
            // repetirlos acá era un duplicado literal.
            detailFields: ['name', 'description', 'isSynthetic', 'grantsFullEntityAccess'],
        );
    }
}
