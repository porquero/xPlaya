<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Contract\PermissionGatewayInterface;

/**
 * Plain PDO implementation - the permission engine's own tables are read
 * with fixed, simply-keyed queries, so there is no need to bring in
 * Doctrine DBAL here even before it is installed (see docs/05). This class
 * is the only place in `core/` that talks SQL for the permission engine.
 */
final class PdoPermissionGateway implements PermissionGatewayInterface
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function findRolePermissions(array $roleIds, string $entityType): array
    {
        if ($roleIds === []) {
            return [];
        }

        $placeholders = $this->placeholders($roleIds);
        $stmt = $this->pdo->prepare(
            "SELECT role_id, action, access_level
             FROM role_permission
             WHERE entity_type = :entityType
               AND deleted = 0
               AND role_id IN ({$placeholders})"
        );
        $stmt->bindValue('entityType', $entityType);
        $this->bindList($stmt, $roleIds);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findRolePermissionFields(array $roleIds, string $entityType): array
    {
        if ($roleIds === []) {
            return [];
        }

        $placeholders = $this->placeholders($roleIds);
        $stmt = $this->pdo->prepare(
            "SELECT role_id, field, can_read, can_edit
             FROM role_permission_field
             WHERE entity_type = :entityType
               AND deleted = 0
               AND role_id IN ({$placeholders})"
        );
        $stmt->bindValue('entityType', $entityType);
        $this->bindList($stmt, $roleIds);
        $stmt->execute();

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'role_id' => $row['role_id'],
                'field' => $row['field'],
                'can_read' => (bool) $row['can_read'],
                'can_edit' => (bool) $row['can_edit'],
            ];
        }

        return $rows;
    }

    public function findRecordTeamIds(string $entityType, string $entityId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT team_id
             FROM entity_team
             WHERE entity_type = :entityType
               AND entity_id = :entityId
               AND deleted = 0'
        );
        $stmt->execute(['entityType' => $entityType, 'entityId' => $entityId]);

        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'team_id');
    }

    /** @param array<int, string> $values */
    private function placeholders(array $values): string
    {
        return implode(', ', array_map(static fn (int $i) => ":r{$i}", array_keys($values)));
    }

    /** @param array<int, string> $values */
    private function bindList(\PDOStatement $stmt, array $values): void
    {
        foreach (array_values($values) as $i => $value) {
            $stmt->bindValue("r{$i}", $value);
        }
    }
}
