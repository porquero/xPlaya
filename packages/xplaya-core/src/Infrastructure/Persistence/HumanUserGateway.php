<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use Xplaya\Core\Access\Exception\ProtectedRecordException;
use Xplaya\Core\Access\SystemRecords;
use PDO;
use Xplaya\Core\Access\Contract\HumanUserGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO, like ServiceCredentialGateway and for the same reason:
 * small, fixed-shape queries. This is the ONLY place that reads
 * or writes the human half (user_type = 'regular') of xplaya_user's login
 * fields - ServiceCredentialGateway keeps the machine half.
 */
final class HumanUserGateway implements HumanUserGatewayInterface
{
    /** The Sistema user is what every automation acts as: nobody changes its password, teams or roles. */
    private function assertNotSystemUser(string $userId): void
    {
        if ($userId === SystemRecords::USER_ID) {
            throw new ProtectedRecordException('User', $userId);
        }
    }

    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function findActiveByEmail(string $email): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, name, email, password_hash, is_admin, session_version
             FROM {$this->naming->physical('user')}
             WHERE email = :email
               AND user_type = 'regular'
               AND is_active = 1
               AND deleted = 0"
        );
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false || $row['password_hash'] === null) {
            return null;
        }

        return [
            'id' => $row['id'],
            'name' => $row['name'],
            'email' => $row['email'],
            'passwordHash' => $row['password_hash'],
            'isAdmin' => (bool) $row['is_admin'],
            'sessionVersion' => (int) $row['session_version'],
        ];
    }

    public function findIdByEmail(string $email): ?string
    {
        $stmt = $this->pdo->prepare(
            "SELECT id
             FROM {$this->naming->physical('user')}
             WHERE email = :email
               AND user_type = 'regular'
               AND deleted = 0"
        );
        $stmt->execute(['email' => $email]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (string) $id;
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

    public function updatePasswordHash(string $userId, string $passwordHash): void
    {
        $this->assertNotSystemUser($userId);
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('user')}
             SET password_hash = :passwordHash
             WHERE id = :userId"
        );
        $stmt->execute(['userId' => $userId, 'passwordHash' => $passwordHash]);
    }

    public function setAdmin(string $userId, bool $isAdmin): void
    {
        $this->assertNotSystemUser($userId);
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('user')}
             SET is_admin = :isAdmin
             WHERE id = :userId"
        );
        $stmt->execute(['userId' => $userId, 'isAdmin' => $isAdmin ? 1 : 0]);
    }

    public function closeSessions(string $userId): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('user')}
             SET session_version = session_version + 1
             WHERE id = :userId
               AND user_type = 'regular'
               AND deleted = 0"
        );
        $stmt->execute(['userId' => $userId]);

        return $stmt->rowCount() > 0;
    }

    public function isAdmin(string $userId): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT is_admin
             FROM {$this->naming->physical('user')}
             WHERE id = :userId
               AND user_type = 'regular'
               AND deleted = 0"
        );
        $stmt->execute(['userId' => $userId]);

        return (bool) $stmt->fetchColumn();
    }

    public function countAdmins(): int
    {
        $stmt = $this->pdo->query(
            "SELECT COUNT(*)
             FROM {$this->naming->physical('user')}
             WHERE is_admin = 1
               AND user_type = 'regular'
               AND is_active = 1
               AND deleted = 0"
        );

        return (int) $stmt->fetchColumn();
    }

    /**
     * Same delete-then-selective-upsert shape as
     * DbalEntityGateway::replaceTeams() - plain PDO here instead of DBAL's
     * QueryBuilder, since this whole gateway already is (see class
     * docblock), and UPDATE-before-INSERT for the same reason that one
     * documents: the unique key on (user_id, team_id) does not include
     * `deleted`, so a blind insert would collide with the tombstone of a
     * previous removal. Both statements run in one transaction - a partial
     * write here (some teams unlinked, the loop failing halfway through
     * re-linking the rest) would leave membership in a state nobody asked
     * for.
     *
     * @param array<int, string> $teamIds
     */
    public function replaceUserTeams(string $userId, array $teamIds): void
    {
        $this->assertNotSystemUser($userId);
        $this->pdo->beginTransaction();

        try {
            $table = $this->naming->physical('user_team');

            $sql = "UPDATE {$table} SET deleted = 1 WHERE user_id = :userId AND deleted = 0";
            $params = ['userId' => $userId];

            if ($teamIds !== []) {
                $placeholders = [];
                foreach ($teamIds as $i => $teamId) {
                    $placeholders[] = ":keep{$i}";
                    $params["keep{$i}"] = $teamId;
                }
                $sql .= ' AND team_id NOT IN (' . implode(', ', $placeholders) . ')';
            }

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            foreach ($teamIds as $teamId) {
                $existsStmt = $this->pdo->prepare(
                    "SELECT COUNT(*) FROM {$table} WHERE user_id = :userId AND team_id = :teamId"
                );
                $existsStmt->execute(['userId' => $userId, 'teamId' => $teamId]);

                if ((int) $existsStmt->fetchColumn() > 0) {
                    $updateStmt = $this->pdo->prepare(
                        "UPDATE {$table} SET deleted = 0 WHERE user_id = :userId AND team_id = :teamId"
                    );
                    $updateStmt->execute(['userId' => $userId, 'teamId' => $teamId]);
                    continue;
                }

                $insertStmt = $this->pdo->prepare(
                    "INSERT INTO {$table} (user_id, team_id, deleted) VALUES (:userId, :teamId, 0)"
                );
                $insertStmt->execute(['userId' => $userId, 'teamId' => $teamId]);
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Mismo delete-then-selective-upsert que replaceUserTeams() arriba,
     * calcada a `xplaya_user_role` en vez de `xplaya_user_team` - la
     * clave unica de (user_id, role_id) tampoco incluye `deleted`, mismo
     * motivo para el UPDATE-antes-que-INSERT, misma transaccion unica
     * para que una escritura parcial no deje la membresia de roles a
     * medio actualizar.
     *
     * @param array<int, string> $roleIds
     */
    public function replaceUserRoles(string $userId, array $roleIds): void
    {
        $this->assertNotSystemUser($userId);
        if (in_array(SystemRecords::ROLE_ID, $roleIds, true)) {
            throw new ProtectedRecordException('Role', SystemRecords::ROLE_ID);
        }

        $this->pdo->beginTransaction();

        try {
            $table = $this->naming->physical('user_role');

            $sql = "UPDATE {$table} SET deleted = 1 WHERE user_id = :userId AND deleted = 0";
            $params = ['userId' => $userId];

            if ($roleIds !== []) {
                $placeholders = [];
                foreach ($roleIds as $i => $roleId) {
                    $placeholders[] = ":keep{$i}";
                    $params["keep{$i}"] = $roleId;
                }
                $sql .= ' AND role_id NOT IN (' . implode(', ', $placeholders) . ')';
            }

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            foreach ($roleIds as $roleId) {
                $existsStmt = $this->pdo->prepare(
                    "SELECT COUNT(*) FROM {$table} WHERE user_id = :userId AND role_id = :roleId"
                );
                $existsStmt->execute(['userId' => $userId, 'roleId' => $roleId]);

                if ((int) $existsStmt->fetchColumn() > 0) {
                    $updateStmt = $this->pdo->prepare(
                        "UPDATE {$table} SET deleted = 0 WHERE user_id = :userId AND role_id = :roleId"
                    );
                    $updateStmt->execute(['userId' => $userId, 'roleId' => $roleId]);
                    continue;
                }

                $insertStmt = $this->pdo->prepare(
                    "INSERT INTO {$table} (user_id, role_id, deleted) VALUES (:userId, :roleId, 0)"
                );
                $insertStmt->execute(['userId' => $userId, 'roleId' => $roleId]);
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
}
