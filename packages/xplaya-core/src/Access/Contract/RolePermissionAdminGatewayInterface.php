<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Read/write port onto the permission engine's own administration tables
 * (B002): `xplaya_role`, `xplaya_role_permission`,
 * `xplaya_role_permission_field`, `xplaya_role_permission_global`. Values
 * travel as plain strings here (entity_type, action, access_level,
 * permission, value) - exactly like `PermissionGatewayInterface` already
 * does for its own read side - so `Admin\PermissionAdministrator`
 * is the only place that works with the `Action`/`AccessLevel`/
 * `GlobalPermission`/`GlobalPermissionValue` enums directly.
 *
 * Deliberately separate from `PermissionGatewayInterface`: that one is a
 * read-only port for `ScopeResolver`/`FieldSecurity` at REQUEST time; this
 * one is a read/write port for the `/admin/permissions` screens at
 * ADMINISTRATION time - the same split `DefaultRolePermissionGatewayInterface`
 * already draws for entity-creation-time grants, and the same
 * reason `SchemaGatewayInterface`/`RelationGatewayInterface` are their own
 * ports rather than going through `DataAccess`: these
 * four tables have no `EntityDefinition` behind them, so nothing else can
 * write them.
 *
 * `xplaya_role` itself DOES have a working `EntityDefinition` (`Role`,
 * generic CRUD) - it is read here anyway, never through
 * `DataAccess`, for the same reason schema/menu/label administration
 * bypass the row ACL entirely: gating "who can administer every
 * role's permissions" by the ACTOR'S OWN role's ACL on the `Role` entity
 * would make it possible to lock every administrator out of the one
 * screen that could fix that exact misconfiguration. `#[IsGranted('ROLE_ADMIN')]`
 * on the controllers is the only gate, same as the rest of `/admin/`.
 */
interface RolePermissionAdminGatewayInterface
{
    /**
     * Every non-deleted role, ordered by name.
     *
     * @return list<array{id: string, name: string, description: ?string, grantsFullEntityAccess: bool, isSynthetic: bool}>
     */
    public function listRoles(): array;

    /**
     * @return array{id: string, name: string, description: ?string, grantsFullEntityAccess: bool, isSynthetic: bool}|null
     */
    public function findRole(string $roleId): ?array;

    /**
     * Every entity/action permission row this role has (deleted = 0). An
     * absent (entityType, action) pair means "not set", which behaves
     * identically to an explicit access_level='no' row -
     * this gateway never has to delete one of these, only ever upsert.
     *
     * @return array<int, array{entityType: string, action: string, accessLevel: string}>
     */
    public function findEntityPermissions(string $roleId): array;

    /** Upserts one (role, entity, action) row - never deleted, 'no' means the same as absent. */
    public function setEntityPermission(string $roleId, string $entityType, string $action, string $accessLevel): void;

    /**
     * Declared field EXCEPTIONS only (deleted = 0) - a field absent here is
     * inherited from the entity's permission, not denied.
     *
     * @return array<int, array{field: string, canRead: bool, canEdit: bool}>
     */
    public function findFieldExceptions(string $roleId, string $entityType): array;

    /** Upserts a field exception. Caller validates can_edit implies can_read BEFORE calling (CHECK constraint). */
    public function setFieldException(string $roleId, string $entityType, string $field, bool $canRead, bool $canEdit): void;

    /** Soft-deletes a field exception (regla 9) - the field goes back to inheriting from the entity permission. */
    public function removeFieldException(string $roleId, string $entityType, string $field): void;

    /**
     * Global (role-level) permission rows this role has SET (deleted = 0).
     * An absent permission means "not set", which grants nothing - there
     * is no enclosing scope for a global permission to inherit from.
     *
     * @return array<int, array{permission: string, value: string}>
     */
    public function findGlobalPermissions(string $roleId): array;

    /** Upserts a global permission. Caller validates $value against GlobalPermission::allowedValues() BEFORE calling. */
    public function setGlobalPermission(string $roleId, string $permission, string $value): void;

    /** Soft-deletes a global permission row (regla 9) - reverts to "not set". */
    public function removeGlobalPermission(string $roleId, string $permission): void;
}
