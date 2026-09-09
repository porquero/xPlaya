<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\RolePermissionAdminGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO over xplaya_role (read-only here) and the three permission
 * catalog tables (B002) - same reasoning as
 * RelationGateway/EntityFormulaGateway/SchemaGateway/DefaultRolePermissionGateway:
 * fixed, simply-keyed queries over catalog tables, no need for Doctrine
 * DBAL.
 *
 * None of the three write tables have `deleted` in their UNIQUE key
 * (same shape as the junction tables) - so every upsert here is
 * `INSERT ... ON DUPLICATE KEY UPDATE`, which correctly revives a
 * previously soft-deleted row instead of colliding with it.
 */
final class RolePermissionAdminGateway implements RolePermissionAdminGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function listRoles(): array
    {
        $stmt = $this->pdo->query(
            "SELECT id, name, description, grants_full_entity_access, is_synthetic
             FROM {$this->naming->physical('role')}
             WHERE deleted = 0
             ORDER BY name ASC"
        );

        return array_map(self::mapRoleRow(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function findRole(string $roleId): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, name, description, grants_full_entity_access, is_synthetic
             FROM {$this->naming->physical('role')}
             WHERE id = :id AND deleted = 0"
        );
        $stmt->execute(['id' => $roleId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::mapRoleRow($row);
    }

    /** @param array<string, mixed> $row */
    private static function mapRoleRow(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'description' => $row['description'] !== null ? (string) $row['description'] : null,
            'grantsFullEntityAccess' => (bool) $row['grants_full_entity_access'],
            'isSynthetic' => (bool) $row['is_synthetic'],
        ];
    }

    public function findEntityPermissions(string $roleId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT entity_type, action, access_level
             FROM {$this->naming->physical('role_permission')}
             WHERE role_id = :roleId AND deleted = 0"
        );
        $stmt->execute(['roleId' => $roleId]);

        return array_map(
            static fn (array $r): array => [
                'entityType' => (string) $r['entity_type'],
                'action' => (string) $r['action'],
                'accessLevel' => (string) $r['access_level'],
            ],
            $stmt->fetchAll(PDO::FETCH_ASSOC),
        );
    }

    public function setEntityPermission(string $roleId, string $entityType, string $action, string $accessLevel): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('role_permission')}
                (role_id, entity_type, action, access_level, created_at, modified_at, deleted)
             VALUES (:roleId, :entityType, :action, :accessLevel, NOW(), NOW(), 0)
             ON DUPLICATE KEY UPDATE access_level = VALUES(access_level), deleted = 0, modified_at = NOW()"
        );
        $stmt->execute([
            'roleId' => $roleId,
            'entityType' => $entityType,
            'action' => $action,
            'accessLevel' => $accessLevel,
        ]);
    }

    public function findFieldExceptions(string $roleId, string $entityType): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT field, can_read, can_edit
             FROM {$this->naming->physical('role_permission_field')}
             WHERE role_id = :roleId AND entity_type = :entityType AND deleted = 0"
        );
        $stmt->execute(['roleId' => $roleId, 'entityType' => $entityType]);

        return array_map(
            static fn (array $r): array => [
                'field' => (string) $r['field'],
                'canRead' => (bool) $r['can_read'],
                'canEdit' => (bool) $r['can_edit'],
            ],
            $stmt->fetchAll(PDO::FETCH_ASSOC),
        );
    }

    public function setFieldException(string $roleId, string $entityType, string $field, bool $canRead, bool $canEdit): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('role_permission_field')}
                (role_id, entity_type, field, can_read, can_edit, created_at, modified_at, deleted)
             VALUES (:roleId, :entityType, :field, :canRead, :canEdit, NOW(), NOW(), 0)
             ON DUPLICATE KEY UPDATE can_read = VALUES(can_read), can_edit = VALUES(can_edit), deleted = 0, modified_at = NOW()"
        );
        $stmt->execute([
            'roleId' => $roleId,
            'entityType' => $entityType,
            'field' => $field,
            'canRead' => $canRead ? 1 : 0,
            'canEdit' => $canEdit ? 1 : 0,
        ]);
    }

    public function removeFieldException(string $roleId, string $entityType, string $field): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('role_permission_field')}
             SET deleted = 1, modified_at = NOW()
             WHERE role_id = :roleId AND entity_type = :entityType AND field = :field"
        );
        $stmt->execute(['roleId' => $roleId, 'entityType' => $entityType, 'field' => $field]);
    }

    public function findGlobalPermissions(string $roleId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT permission, value
             FROM {$this->naming->physical('role_permission_global')}
             WHERE role_id = :roleId AND deleted = 0"
        );
        $stmt->execute(['roleId' => $roleId]);

        return array_map(
            static fn (array $r): array => ['permission' => (string) $r['permission'], 'value' => (string) $r['value']],
            $stmt->fetchAll(PDO::FETCH_ASSOC),
        );
    }

    public function setGlobalPermission(string $roleId, string $permission, string $value): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('role_permission_global')}
                (role_id, permission, value, created_at, modified_at, deleted)
             VALUES (:roleId, :permission, :value, NOW(), NOW(), 0)
             ON DUPLICATE KEY UPDATE value = VALUES(value), deleted = 0, modified_at = NOW()"
        );
        $stmt->execute(['roleId' => $roleId, 'permission' => $permission, 'value' => $value]);
    }

    public function removeGlobalPermission(string $roleId, string $permission): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('role_permission_global')}
             SET deleted = 1, modified_at = NOW()
             WHERE role_id = :roleId AND permission = :permission"
        );
        $stmt->execute(['roleId' => $roleId, 'permission' => $permission]);
    }
}
