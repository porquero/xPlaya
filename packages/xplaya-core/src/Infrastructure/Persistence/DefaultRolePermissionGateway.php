<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\DefaultRolePermissionGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO over xplaya_role and xplaya_role_permission, same
 * reasoning as RelationGateway/EntityFormulaGateway/SchemaGateway: fixed,
 * simply-keyed queries over the schema/permission catalog, no need for
 * Doctrine DBAL.
 */
final class DefaultRolePermissionGateway implements DefaultRolePermissionGatewayInterface
{
    private const ACTIONS = ['create', 'read', 'edit', 'delete'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function findRoleIdsGrantingFullAccessByDefault(): array
    {
        $stmt = $this->pdo->query(
            "SELECT id
             FROM {$this->naming->physical('role')}
             WHERE deleted = 0 AND grants_full_entity_access = 1"
        );

        return array_map(strval(...), $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function grantFullEntityAccess(string $roleId, string $entityType): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('role_permission')}
                (role_id, entity_type, action, access_level, created_at, modified_at, deleted)
             VALUES (:roleId, :entityType, :action, 'all', NOW(), NOW(), 0)
             ON DUPLICATE KEY UPDATE access_level = 'all', deleted = 0, modified_at = NOW()"
        );

        foreach (self::ACTIONS as $action) {
            $stmt->execute([
                'roleId' => $roleId,
                'entityType' => $entityType,
                'action' => $action,
            ]);
        }
    }
}
