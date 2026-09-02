<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\ServiceCredentialGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO, like PdoPermissionGateway and for the same reason (docs/05):
 * every query here is small and fixed-shape, a query builder buys nothing.
 * This is the ONLY place that reads or writes api_token_selector and the
 * service-credential half of xplaya_user - see ServiceCredentialGatewayInterface
 * for why it lives on the Access layer rather than Security.
 */
final class ServiceCredentialGateway implements ServiceCredentialGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function findActiveBySelector(string $selector): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, password_hash
             FROM {$this->naming->physical('user')}
             WHERE api_token_selector = :selector
               AND user_type = 'service'
               AND is_active = 1
               AND deleted = 0"
        );
        $stmt->execute(['selector' => $selector]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false || $row['password_hash'] === null) {
            return null;
        }

        return ['id' => $row['id'], 'verifierHash' => $row['password_hash']];
    }

    public function findRoleIds(string $userId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT role_id
             FROM {$this->naming->physical('user_role')}
             WHERE user_id = :userId
               AND deleted = 0"
        );
        $stmt->execute(['userId' => $userId]);

        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'role_id');
    }

    public function insertServiceCredential(
        string $id,
        string $name,
        string $selector,
        string $verifierHash,
    ): void {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('user')}
                 (id, name, email, password_hash, api_token_selector, user_type)
             VALUES
                 (:id, :name, :email, :verifierHash, :selector, 'service')"
        );

        // A service credential has no real mailbox, but the column is
        // NOT NULL and unique - a deterministic, self-describing synthetic
        // address is more useful in an admin listing than a random one,
        // and just as collision-free since it is keyed off the id.
        $stmt->execute([
            'id' => $id,
            'name' => $name,
            'email' => $id . '@service.xplaya.local',
            'verifierHash' => $verifierHash,
            'selector' => $selector,
        ]);
    }

    public function findRoleByName(string $name): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, is_synthetic
             FROM {$this->naming->physical('role')}
             WHERE name = :name
               AND deleted = 0"
        );
        $stmt->execute(['name' => $name]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        return ['id' => $row['id'], 'isSynthetic' => (bool) $row['is_synthetic']];
    }

    public function assignRole(string $userId, string $roleId): void
    {
        $exists = $this->pdo->prepare(
            "SELECT COUNT(*)
             FROM {$this->naming->physical('user_role')}
             WHERE user_id = :userId
               AND role_id = :roleId"
        );
        $exists->execute(['userId' => $userId, 'roleId' => $roleId]);

        if ((int) $exists->fetchColumn() > 0) {
            $reactivate = $this->pdo->prepare(
                "UPDATE {$this->naming->physical('user_role')}
                 SET deleted = 0
                 WHERE user_id = :userId
                   AND role_id = :roleId"
            );
            $reactivate->execute(['userId' => $userId, 'roleId' => $roleId]);

            return;
        }

        $insert = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('user_role')} (user_id, role_id)
             VALUES (:userId, :roleId)"
        );
        $insert->execute(['userId' => $userId, 'roleId' => $roleId]);
    }
}
