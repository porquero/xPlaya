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

final class AccountDefinition extends EntityDefinition
{
    public function name(): string
    {
        return 'Account';
    }

    public function table(): string
    {
        return 'account';
    }

    public function fields(): array
    {
        return [
            new FieldDefinition('id', 'id', FieldType::Id, FieldVisibility::System, nullable: false),
            new FieldDefinition('name', 'name', FieldType::String, FieldVisibility::Standard, nullable: false),
            new FieldDefinition('industry', 'industry', FieldType::String, FieldVisibility::Standard),
            new FieldDefinition('website', 'website', FieldType::String, FieldVisibility::Standard),
            // Like every other field: visible only to a role that was
            // explicitly granted it in role_permission_field.
            new FieldDefinition('creditLimit', 'credit_limit', FieldType::Decimal, FieldVisibility::Standard),
            new FieldDefinition('description', 'description', FieldType::Text, FieldVisibility::Standard),
            new FieldDefinition('createdAt', 'created_at', FieldType::DateTime, FieldVisibility::System, nullable: false),
            new FieldDefinition('modifiedAt', 'modified_at', FieldType::DateTime, FieldVisibility::System, nullable: false),
            new FieldDefinition('createdById', 'created_by_id', FieldType::Id, FieldVisibility::System),
            new FieldDefinition('modifiedById', 'modified_by_id', FieldType::Id, FieldVisibility::System),
            // Subject to FieldSecurity like any other field.
            new FieldDefinition('assignedUserId', 'assigned_user_id', FieldType::Id, FieldVisibility::Standard),
            new FieldDefinition('deleted', 'deleted', FieldType::Bool, FieldVisibility::System, nullable: false),
        ];
    }

    public function relations(): array
    {
        return [
            new RelationDefinition('teams', RelationType::ManyToMany, 'Team', viaTable: 'entity_team'),
            new RelationDefinition('contacts', RelationType::ManyToMany, 'Contact', viaTable: 'account_contact'),
            new RelationDefinition('tasks', RelationType::PolymorphicChildren, 'Task'),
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
            listFields: ['name', 'industry', 'assignedUserId'],
            // createdAt/modifiedAt no van acá - la franja fija de
            // auditoría ya los muestra arriba del detalle,
            // repetirlos acá era un duplicado literal.
            detailFields: ['name', 'industry', 'website', 'creditLimit', 'description', 'assignedUserId'],
        );
    }
}
