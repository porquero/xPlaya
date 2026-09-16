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

final class ContactDefinition extends EntityDefinition
{
    public function name(): string
    {
        return 'Contact';
    }

    public function table(): string
    {
        return 'contact';
    }

    public function fields(): array
    {
        return [
            new FieldDefinition('id', 'id', FieldType::Id, FieldVisibility::System, nullable: false),
            new FieldDefinition('firstName', 'first_name', FieldType::String, FieldVisibility::Standard, nullable: false, isPersonalData: true),
            new FieldDefinition('lastName', 'last_name', FieldType::String, FieldVisibility::Standard, nullable: false, isPersonalData: true),
            new FieldDefinition('email', 'email', FieldType::String, FieldVisibility::Standard, isPersonalData: true),
            new FieldDefinition('phone', 'phone', FieldType::String, FieldVisibility::Standard, isPersonalData: true),
            new FieldDefinition('title', 'title', FieldType::String, FieldVisibility::Standard),
            // Primary employer, single-valued (no FK) - distinct from the full history in the 'accounts' relation below.
            new FieldDefinition('accountId', 'account_id', FieldType::Id, FieldVisibility::Standard),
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
            new RelationDefinition('account', RelationType::BelongsTo, 'Account'),
            new RelationDefinition('accounts', RelationType::ManyToMany, 'Account', viaTable: 'account_contact'),
            new RelationDefinition('teams', RelationType::ManyToMany, 'Team', viaTable: 'entity_team'),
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
            listFields: ['firstName', 'lastName', 'accountId', 'assignedUserId'],
            // createdAt/modifiedAt no van acá - la franja fija de
            // auditoría ya los muestra arriba del detalle,
            // repetirlos acá era un duplicado literal.
            detailFields: ['firstName', 'lastName', 'email', 'phone', 'title', 'accountId', 'assignedUserId'],
        );
    }
}
