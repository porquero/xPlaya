<?php

declare(strict_types=1);

namespace Xplaya\Core\Schema\Definition;

use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\FieldEnumOption;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\Layout;
use Xplaya\Core\Access\Meta\RelationDefinition;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Schema\EntityDefinition;

/**
 * User does not support own/team scope in Phase 1 (a regular user cannot
 * be assigned to a business team via entity_team semantics, and "own"
 * would mean "a user's own user record", which is not a scope this phase
 * models) - only 'no'/'all' access levels are meaningful for it. This
 * simplification carried over from v1.
 */
final class UserDefinition extends EntityDefinition
{
    public function name(): string
    {
        return 'User';
    }

    public function table(): string
    {
        return 'user';
    }

    public function fields(): array
    {
        return [
            new FieldDefinition('id', 'id', FieldType::Id, FieldVisibility::System, nullable: false),
            new FieldDefinition('name', 'name', FieldType::String, FieldVisibility::Standard, nullable: false, isPersonalData: true, required: true),
            new FieldDefinition('email', 'email', FieldType::String, FieldVisibility::Standard, nullable: false, isPersonalData: true, format: FieldFormat::Email, required: true),
            // Never leaves the access layer through the generic CRUD path - see FieldVisibility::Internal.
            new FieldDefinition('passwordHash', 'password_hash', FieldType::String, FieldVisibility::Internal),
            new FieldDefinition('userType', 'user_type', FieldType::Enum, FieldVisibility::Standard, nullable: false, enumOptions: [
                new FieldEnumOption('regular', 'Regular'),
                new FieldEnumOption('service', 'Servicio'),
            ]),
            // Privilegio de administrador - eje aparte de userType
            // (humano vs credencial de servicio). Internal, igual que
            // passwordHash: nunca sale por el CRUD generico pase lo que pase
            // con los permisos de Rol sobre User. Solo lo toca
            // xplaya:user:set-admin, nunca un formulario.
            new FieldDefinition('isAdmin', 'is_admin', FieldType::Bool, FieldVisibility::Internal, nullable: false),
            new FieldDefinition('isActive', 'is_active', FieldType::Bool, FieldVisibility::Standard, nullable: false),
            new FieldDefinition('createdAt', 'created_at', FieldType::DateTime, FieldVisibility::System, nullable: false),
            new FieldDefinition('modifiedAt', 'modified_at', FieldType::DateTime, FieldVisibility::System, nullable: false),
            new FieldDefinition('deleted', 'deleted', FieldType::Bool, FieldVisibility::System, nullable: false),
        ];
    }

    public function relations(): array
    {
        return [
            new RelationDefinition('roles', RelationType::ManyToMany, 'Role', viaTable: 'user_role'),
            new RelationDefinition('teams', RelationType::ManyToMany, 'Team', viaTable: 'user_team'),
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
            listFields: ['name', 'email', 'userType', 'isActive'],
            // createdAt/modifiedAt no van acá - la franja fija de
            // auditoría ya los muestra arriba del detalle,
            // repetirlos acá era un duplicado literal.
            detailFields: ['name', 'email', 'userType', 'isActive'],
        );
    }
}
