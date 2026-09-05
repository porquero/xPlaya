<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\HumanUserGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO, like ServiceCredentialGateway and for the same reason
 * (docs/05): small, fixed-shape queries. This is the ONLY place that reads
 * or writes the human half (user_type = 'regular') of xplaya_user's login
 * fields - ServiceCredentialGateway keeps the machine half.
 */
final class HumanUserGateway implements HumanUserGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function findActiveByEmail(string $email): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, name, email, password_hash, is_admin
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
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('user')}
             SET password_hash = :passwordHash
             WHERE id = :userId"
        );
        $stmt->execute(['userId' => $userId, 'passwordHash' => $passwordHash]);
    }

    public function setAdmin(string $userId, bool $isAdmin): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('user')}
             SET is_admin = :isAdmin
             WHERE id = :userId"
        );
        $stmt->execute(['userId' => $userId, 'isAdmin' => $isAdmin ? 1 : 0]);
    }
}
