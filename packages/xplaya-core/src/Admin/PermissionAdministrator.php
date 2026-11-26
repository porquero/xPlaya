<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\RolePermissionAdminGatewayInterface;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Exception\ProtectedRecordException;
use Xplaya\Core\Access\Permission\AccessLevel;
use Xplaya\Core\Access\Permission\Action;
use Xplaya\Core\Access\Permission\GlobalPermission;
use Xplaya\Core\Access\Permission\GlobalPermissionValue;
use Xplaya\Core\Access\SystemRecords;

/**
 * The business logic behind `/admin/permissions` (B002): the
 * matrix of entity x action x scope per role, field-level exceptions, and
 * the role-level ("global") permissions - the frontend left
 * for a later round, over the same three tables that round's
 * `DefaultRolePermissionGateway` already writes to for a narrower purpose
 * (automatic full access on a new entity).
 *
 * Same shape as `SchemaSynchronizer`: no Symfony import (regla 13), only
 * its own `Access/Contract` interfaces. Every validation that would
 * otherwise surface as a raw SQL error (an unsupported scope for an
 * entity, a value outside a GlobalPermission's domain, can_edit without
 * can_read) happens here, in PHP, before the gateway ever runs - the
 * gateway itself trusts its caller completely, exactly like
 * `SchemaGateway` does for `SchemaSynchronizer`.
 */
final class PermissionAdministrator
{
    public function __construct(
        private readonly RolePermissionAdminGatewayInterface $gateway,
        private readonly EntityMetaProviderInterface $entities,
    ) {
    }

    /** @return list<array{id: string, name: string, description: ?string, grantsFullEntityAccess: bool, isSynthetic: bool}> */
    public function listRoles(): array
    {
        return $this->gateway->listRoles();
    }

    /** @return array{id: string, name: string, description: ?string, grantsFullEntityAccess: bool, isSynthetic: bool} */
    public function findRole(string $roleId): array
    {
        return $this->gateway->findRole($roleId)
            ?? throw new \LogicException(sprintf('No role "%s" exists.', $roleId));
    }

    /**
     * Every registered entity (CompositeEntityMetaProvider: code
     * AND admin-created, ksorted like SchemaOverviewPageController already
     * lists them), each with its full 4-action row - missing rows in
     * xplaya_role_permission default to AccessLevel::No, which behaves
     * identically to "not set", so the matrix is always
     * complete even for a role that has never been touched.
     *
     * A stale row for an entity_type that no longer exists (a custom
     * entity someone deleted) is silently ignored here rather
     * than crashing this screen - the same defensive posture
     * relatedSections() already takes for a dangling relation.
     *
     * @return array<string, array{meta: EntityMeta, levels: array<string, AccessLevel>}>
     */
    public function entityPermissionMatrix(string $roleId): array
    {
        $entities = $this->entities->all();
        ksort($entities);

        $matrix = [];
        foreach ($entities as $name => $meta) {
            $levels = [];
            foreach (Action::cases() as $action) {
                $levels[$action->value] = AccessLevel::No;
            }
            $matrix[$name] = ['meta' => $meta, 'levels' => $levels];
        }

        foreach ($this->gateway->findEntityPermissions($roleId) as $row) {
            if (!isset($matrix[$row['entityType']])) {
                continue;
            }

            $matrix[$row['entityType']]['levels'][$row['action']] = AccessLevel::from($row['accessLevel']);
        }

        return $matrix;
    }

    /**
     * Validates the WHOLE submitted matrix before writing anything - a bad
     * cell (unknown action/level, or 'own'/'team' on an entity that does
     * not support that scope) throws before a single row is upserted,
     * instead of leaving a partially-saved matrix behind. There is no
     * database transaction under this (this codebase does not use PDO
     * transactions anywhere) - this two-pass validate-then-write is what
     * stands in for one here.
     *
     * @param array<string, array<string, string>> $submitted entityType => action value => access level value
     */
    public function saveEntityPermissionMatrix(string $roleId, array $submitted): void
    {
        $this->assertNotSystemRole($roleId);
        $writes = [];

        foreach ($submitted as $entityType => $actions) {
            if (!$this->entities->has($entityType)) {
                throw new \InvalidArgumentException(sprintf('Unknown entity "%s".', $entityType));
            }

            $meta = $this->entities->get($entityType);

            foreach ($actions as $actionValue => $levelValue) {
                $action = Action::tryFrom($actionValue)
                    ?? throw new \InvalidArgumentException(sprintf('Unknown action "%s".', $actionValue));
                $level = AccessLevel::tryFrom($levelValue)
                    ?? throw new \InvalidArgumentException(sprintf('Unknown access level "%s".', $levelValue));

                if ($level === AccessLevel::Own && !$meta->supportsOwnScope) {
                    throw new \InvalidArgumentException(sprintf(
                        '"%s" no admite alcance "own" - no tiene assignedUserId.',
                        $entityType,
                    ));
                }

                if ($level === AccessLevel::Team && !$meta->supportsTeamScope) {
                    throw new \InvalidArgumentException(sprintf(
                        '"%s" no admite alcance "team".',
                        $entityType,
                    ));
                }

                $writes[] = [$entityType, $action->value, $level->value];
            }
        }

        foreach ($writes as [$entityType, $actionValue, $levelValue]) {
            $this->gateway->setEntityPermission($roleId, $entityType, $actionValue, $levelValue);
        }
    }

    /**
     * One row per securable field of the entity (System/
     * Internal/Deprecated fields are never role-configurable), each
     * carrying its declared exception if there is one - `exception: null`
     * means the field is inherited from the entity's own permission, not
     * denied.
     *
     * @return list<array{field: string, exception: ?array{canRead: bool, canEdit: bool}}>
     */
    public function fieldExceptionRows(string $roleId, string $entityType): array
    {
        if (!$this->entities->has($entityType)) {
            throw new \LogicException(sprintf('Unknown entity "%s".', $entityType));
        }

        $meta = $this->entities->get($entityType);
        $exceptionsByField = [];
        foreach ($this->gateway->findFieldExceptions($roleId, $entityType) as $row) {
            $exceptionsByField[$row['field']] = ['canRead' => $row['canRead'], 'canEdit' => $row['canEdit']];
        }

        $rows = [];
        foreach ($meta->securableFields() as $field) {
            $rows[] = [
                'field' => $field->logicalName,
                'exception' => $exceptionsByField[$field->logicalName] ?? null,
            ];
        }

        return $rows;
    }

    public function setFieldException(string $roleId, string $entityType, string $field, bool $canRead, bool $canEdit): void
    {
        $this->assertNotSystemRole($roleId);
        if (!$this->entities->has($entityType)) {
            throw new \LogicException(sprintf('Unknown entity "%s".', $entityType));
        }

        $meta = $this->entities->get($entityType);
        if (!in_array($field, $meta->securableFieldNames(), true)) {
            throw new \InvalidArgumentException(sprintf('"%s" no es un campo asegurable de "%s".', $field, $entityType));
        }

        if ($canEdit && !$canRead) {
            throw new \InvalidArgumentException(
                'Editar sin leer no es un estado válido (database/schema.sql: CHECK can_edit=0 OR can_read=1).',
            );
        }

        $this->gateway->setFieldException($roleId, $entityType, $field, $canRead, $canEdit);
    }

    public function removeFieldException(string $roleId, string $entityType, string $field): void
    {
        $this->assertNotSystemRole($roleId);
        if (!$this->entities->has($entityType)) {
            throw new \LogicException(sprintf('Unknown entity "%s".', $entityType));
        }

        $this->gateway->removeFieldException($roleId, $entityType, $field);
    }

    /**
     * Every GlobalPermission case, with the value this role has
     * SET where it has one - a permission absent from the return array
     * means "not set", which grants nothing (no enclosing scope to
     * inherit from, unlike a field). A stale/unknown permission key in the
     * table (e.g. a typo written directly to the database) is ignored
     * rather than crashing this screen.
     *
     * @return array<string, GlobalPermissionValue>
     */
    public function globalPermissions(string $roleId): array
    {
        $values = [];
        foreach ($this->gateway->findGlobalPermissions($roleId) as $row) {
            $permission = GlobalPermission::tryFrom($row['permission']);
            if ($permission === null) {
                continue;
            }

            $values[$permission->value] = GlobalPermissionValue::from($row['value']);
        }

        return $values;
    }

    public function setGlobalPermission(string $roleId, GlobalPermission $permission, GlobalPermissionValue $value): void
    {
        $this->assertNotSystemRole($roleId);
        if (!in_array($value, $permission->allowedValues(), true)) {
            throw new \InvalidArgumentException(sprintf(
                '"%s" no es un valor válido para "%s".',
                $value->value,
                $permission->value,
            ));
        }

        $this->gateway->setGlobalPermission($roleId, $permission->value, $value->value);
    }

    public function removeGlobalPermission(string $roleId, GlobalPermission $permission): void
    {
        $this->assertNotSystemRole($roleId);
        $this->gateway->removeGlobalPermission($roleId, $permission->value);
    }

    /** The permissions of the Sistema role are what every automation can do: nobody edits them from a screen. */
    private function assertNotSystemRole(string $roleId): void
    {
        if ($roleId === SystemRecords::ROLE_ID) {
            throw new ProtectedRecordException('Role', $roleId);
        }
    }
}
