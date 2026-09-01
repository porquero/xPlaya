<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Meta\TableNaming;
use Xplaya\Core\Access\Contract\PermissionGatewayInterface;

/**
 * Plain PDO implementation - the permission engine's own tables are read
 * with fixed, simply-keyed queries, so there is no need to bring in
 * Doctrine DBAL here even before it is installed (see docs/05). This class
 * is the only place in `core/` that talks SQL for the permission engine.
 */
final class PdoPermissionGateway implements PermissionGatewayInterface
{
    /**
     * Per-request memoisation. The permission tables are read repeatedly
     * while masking a list of rows - once per row, by design - so without
     * this the correct algorithm would produce an N+1. Scoped to one
     * instance, which lives for one request, so it can never go stale
     * relative to a write made in a later request.
     *
     * @var array<string, array<int, array<string, mixed>>>
     */
    private array $rolePermissionCache = [];

    /** @var array<string, array<int, string>> */
    private array $recordTeamCache = [];

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $globalPermissionCache = [];

    /** @var array<string, array<int, string>> */
    private array $userTeamCache = [];

    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    )
    {
    }

    public function findRolePermissions(array $roleIds, string $entityType): array
    {
        if ($roleIds === []) {
            return [];
        }

        $cacheKey = $entityType . '|' . implode(',', $roleIds);
        if (isset($this->rolePermissionCache[$cacheKey])) {
            return $this->rolePermissionCache[$cacheKey];
        }

        $placeholders = $this->placeholders($roleIds);
        $stmt = $this->pdo->prepare(
            "SELECT role_id, action, access_level
             FROM {$this->naming->physical('role_permission')}
             WHERE entity_type = :entityType
               AND deleted = 0
               AND role_id IN ({$placeholders})"
        );
        $stmt->bindValue('entityType', $entityType);
        $this->bindList($stmt, $roleIds);
        $stmt->execute();

        return $this->rolePermissionCache[$cacheKey] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findRolePermissionFields(array $roleIds, string $entityType): array
    {
        if ($roleIds === []) {
            return [];
        }

        $placeholders = $this->placeholders($roleIds);
        $stmt = $this->pdo->prepare(
            "SELECT role_id, field, can_read, can_edit
             FROM {$this->naming->physical('role_permission_field')}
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
        $cacheKey = $entityType . '|' . $entityId;
        if (isset($this->recordTeamCache[$cacheKey])) {
            return $this->recordTeamCache[$cacheKey];
        }

        $stmt = $this->pdo->prepare(
            "SELECT team_id
             FROM {$this->naming->physical('entity_team')}
             WHERE entity_type = :entityType
               AND entity_id = :entityId
               AND deleted = 0"
        );
        $stmt->execute(['entityType' => $entityType, 'entityId' => $entityId]);

        return $this->recordTeamCache[$cacheKey] = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'team_id');
    }

    public function warmRecordTeamIds(string $entityType, array $entityIds): void
    {
        $missing = [];
        foreach ($entityIds as $entityId) {
            if (!isset($this->recordTeamCache[$entityType . '|' . $entityId])) {
                $missing[] = (string) $entityId;
            }
        }

        if ($missing === []) {
            return;
        }

        $placeholders = implode(', ', array_map(static fn (int $i) => ":e{$i}", array_keys($missing)));
        $stmt = $this->pdo->prepare(
            "SELECT entity_id, team_id
             FROM {$this->naming->physical('entity_team')}
             WHERE entity_type = :entityType
               AND deleted = 0
               AND entity_id IN ({$placeholders})"
        );
        $stmt->bindValue('entityType', $entityType);
        foreach ($missing as $i => $entityId) {
            $stmt->bindValue("e{$i}", $entityId);
        }
        $stmt->execute();

        // Seed every requested id, including those with no teams at all -
        // otherwise a record with no team assignment would be looked up
        // again, one query at a time, which is exactly what this avoids.
        foreach ($missing as $entityId) {
            $this->recordTeamCache[$entityType . '|' . $entityId] = [];
        }

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $this->recordTeamCache[$entityType . '|' . $row['entity_id']][] = $row['team_id'];
        }
    }

    public function findGlobalPermissions(array $roleIds): array
    {
        if ($roleIds === []) {
            return [];
        }

        $cacheKey = implode(',', $roleIds);
        if (isset($this->globalPermissionCache[$cacheKey])) {
            return $this->globalPermissionCache[$cacheKey];
        }

        $placeholders = $this->placeholders($roleIds);
        $stmt = $this->pdo->prepare(
            "SELECT role_id, permission, value
             FROM {$this->naming->physical('role_permission_global')}
             WHERE deleted = 0
               AND role_id IN ({$placeholders})"
        );
        $this->bindList($stmt, $roleIds);
        $stmt->execute();

        return $this->globalPermissionCache[$cacheKey] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findUserTeamIds(string $userId): array
    {
        if (isset($this->userTeamCache[$userId])) {
            return $this->userTeamCache[$userId];
        }

        $stmt = $this->pdo->prepare(
            "SELECT team_id FROM {$this->naming->physical('user_team')} WHERE user_id = :userId AND deleted = 0"
        );
        $stmt->execute(['userId' => $userId]);

        return $this->userTeamCache[$userId] = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'team_id');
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
