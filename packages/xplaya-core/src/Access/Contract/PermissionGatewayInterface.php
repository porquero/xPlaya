<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Narrow read-only port onto the permission engine's own tables
 * (role_permission, role_permission_field, entity_team) - the only thing
 * ScopeResolver/FieldSecurity need. Deliberately NOT expressed in terms of
 * Doctrine DBAL: this reads a handful of small, simply-keyed tables, not
 * the varied filter/pagination queries DataAccess needs for the business
 * entities - a query builder buys nothing here, so this can be (and, in
 * Phase 1, is) implemented directly on PDO. See docs/05.
 */
interface PermissionGatewayInterface
{
    /**
     * One row per (role, action) the given roles hold for $entityType, with
     * deleted=0 already filtered out.
     *
     * @param array<int, string> $roleIds
     * @return array<int, array{role_id: string, action: string, access_level: string}>
     */
    public function findRolePermissions(array $roleIds, string $entityType): array;

    /**
     * One row per (role, field) declared for $entityType among the given
     * roles, with deleted=0 already filtered out. $field is the LOGICAL
     * (camelCase) name, per role_permission_field.field - see docs/04.
     *
     * @param array<int, string> $roleIds
     * @return array<int, array{role_id: string, field: string, can_read: bool, can_edit: bool}>
     */
    public function findRolePermissionFields(array $roleIds, string $entityType): array;

    /**
     * Team ids a given business record is assigned to, via entity_team
     * (deleted=0 only).
     *
     * @return array<int, string>
     */
    public function findRecordTeamIds(string $entityType, string $entityId): array;

    /**
     * Loads the team assignments of many records at once, so that masking a
     * list of rows does not turn into one query per row. Purely an
     * optimisation: findRecordTeamIds() must return the same answer whether
     * or not this was called first.
     *
     * @param array<int, string> $entityIds
     */
    public function warmRecordTeamIds(string $entityType, array $entityIds): void;

    /**
     * Role-level permission rows for the given roles (deleted = 0). An
     * absent row means "not set" and is simply not returned - the resolver
     * decides what that means, not this gateway.
     *
     * @param array<int, string> $roleIds
     * @return array<int, array{role_id: string, permission: string, value: string}>
     */
    public function findGlobalPermissions(array $roleIds): array;

    /**
     * Teams a USER belongs to (user_team), as opposed to the teams a RECORD
     * is assigned to (entity_team). Needed to answer whether an actor may
     * assign a record to somebody: with 'team' assignment permission, the
     * target has to be a teammate.
     *
     * @return array<int, string>
     */
    public function findUserTeamIds(string $userId): array;
}
