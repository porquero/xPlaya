<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Grants a Role automatic access to a newly created entity (docs/22) - the
 * fix for the exact failure mode that hit "pqr": SchemaSynchronizer::
 * createEntity() used to leave a brand-new entity with zero rows in
 * xplaya_role_permission, so no Role - not even one flagged as an
 * administrator anywhere else in the system - had any access to it until
 * someone inserted permission rows by hand.
 *
 * Deliberately narrow and separate from PermissionGatewayInterface: that
 * one is a read-only port for ScopeResolver/FieldSecurity at REQUEST time
 * (docs/05); this one is a write-only port for SchemaSynchronizer at ENTITY
 * CREATION time, the same split RelationGatewayInterface/
 * EntityFormulaGatewayInterface already draw between the request-time
 * engine and the Admin layer that provisions what it later reads.
 *
 * "Full access" here means exactly what Administrator gets on every
 * business entity in database/seed_demo.sql: create/read/edit/delete, all
 * at access_level='all'. It never touches xplaya_role_permission_field or
 * xplaya_role_permission_global - a fresh entity has no fields to except
 * (docs/08 §1: an entity permission reaches every field of that entity by
 * inheritance, with nothing to declare), and global permissions have
 * nothing to do with a specific entity at all.
 */
interface DefaultRolePermissionGatewayInterface
{
    /**
     * Roles marked to receive automatic full access to every entity created
     * from now on (Role.grantsFullEntityAccess, docs/22) - deleted=0 only.
     * Can be more than one, or none.
     *
     * @return list<string>
     */
    public function findRoleIdsGrantingFullAccessByDefault(): array;

    /**
     * Inserts one xplaya_role_permission row per action (create, read,
     * edit, delete) for $roleId on $entityType, all at access_level='all'.
     * Never an upsert: SchemaSynchronizer::createEntity() only ever calls
     * this for an entity_type it just confirmed does not exist yet
     * (docs/10 §7), so a prior row for this exact (role, entity) pair would
     * mean a bug elsewhere, not a case to silently tolerate.
     */
    public function grantFullEntityAccess(string $roleId, string $entityType): void;
}
