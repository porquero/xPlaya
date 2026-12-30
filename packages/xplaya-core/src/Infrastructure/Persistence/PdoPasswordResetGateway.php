<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\PasswordResetGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

final class PdoPasswordResetGateway implements PasswordResetGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function issuedSince(string $userId, int $seconds): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM {$this->table()} WHERE user_id = :userId AND created_at > :since LIMIT 1"
        );
        $stmt->execute(['userId' => $userId, 'since' => $this->at(-$seconds)]);

        return $stmt->fetchColumn() !== false;
    }

    public function issue(string $userId, string $tokenHash, int $lifetimeSeconds): void
    {
        $this->pdo->prepare("UPDATE {$this->table()} SET used_at = :now WHERE user_id = :userId AND used_at IS NULL")
            ->execute(['now' => $this->at(0), 'userId' => $userId]);
        $this->pdo->prepare(
            "INSERT INTO {$this->table()} (token_hash, user_id, expires_at, created_at) VALUES (:hash, :userId, :expires, :now)"
        )->execute(['hash' => $tokenHash, 'userId' => $userId, 'expires' => $this->at($lifetimeSeconds), 'now' => $this->at(0)]);
    }

    public function userFor(string $tokenHash): ?string
    {
        $stmt = $this->pdo->prepare(
            "SELECT user_id FROM {$this->table()} WHERE token_hash = :hash AND used_at IS NULL AND expires_at > :now"
        );
        $stmt->execute(['hash' => $tokenHash, 'now' => $this->at(0)]);
        $userId = $stmt->fetchColumn();

        return $userId === false ? null : (string) $userId;
    }

    public function consume(string $tokenHash): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table()} SET used_at = :now WHERE token_hash = :hash AND used_at IS NULL"
        );
        $stmt->execute(['now' => $this->at(0), 'hash' => $tokenHash]);

        return $stmt->rowCount() === 1;
    }

    private function table(): string
    {
        return $this->naming->physical('password_reset');
    }

    /** One clock (PHP's) for writing and comparing. */
    private function at(int $offset): string
    {
        return date('Y-m-d H:i:s', time() + $offset);
    }
}
