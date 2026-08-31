<?php

declare(strict_types=1);

namespace Xplaya\Core\Domain\Entity;

final class TeamDefinition extends EntityDefinition
{
    public function name(): string
    {
        return 'Team';
    }

    public function table(): string
    {
        return 'team';
    }

    public function fields(): array
    {
        return [
            new FieldDefinition('id', 'id', FieldType::Id, FieldVisibility::System, nullable: false),
            new FieldDefinition('name', 'name', FieldType::String, FieldVisibility::Standard, nullable: false),
            new FieldDefinition('description', 'description', FieldType::String, FieldVisibility::Standard),
            new FieldDefinition('createdAt', 'created_at', FieldType::DateTime, FieldVisibility::System, nullable: false),
            new FieldDefinition('modifiedAt', 'modified_at', FieldType::DateTime, FieldVisibility::System, nullable: false),
            new FieldDefinition('deleted', 'deleted', FieldType::Bool, FieldVisibility::System, nullable: false),
        ];
    }

    public function relations(): array
    {
        return [
            new RelationDefinition('users', RelationType::ManyToMany, 'User', viaTable: 'user_team'),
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
            listFields: ['name', 'description'],
            detailFields: ['name', 'description', 'createdAt', 'modifiedAt'],
        );
    }
}
