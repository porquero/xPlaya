<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\MigrationGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO over the migration control table, and the execution of the
 * statements of a migration file (DDL and one-off backfills that no entity
 * metadata describes, so they cannot go through DataAccess).
 */
final class PdoMigrationGateway implements MigrationGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function allowLongIdle(): void
    {
        // Session only. Shared servers often cut an idle connection after a
        // minute or less; eight hours is MariaDB's own default.
        $this->pdo->exec('SET SESSION wait_timeout = 28800');
    }

    public function ensureTable(): void
    {
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS {$this->table()} (
                name       VARCHAR(190) NOT NULL,
                checksum   CHAR(64)     NOT NULL,
                applied_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (name)
            ) ENGINE = InnoDB"
        );
    }

    public function applied(): array
    {
        $rows = $this->pdo->query("SELECT name, checksum FROM {$this->table()}");
        $applied = [];
        foreach ($rows === false ? [] : $rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $applied[(string) $row['name']] = (string) $row['checksum'];
        }

        return $applied;
    }

    public function execute(string $statement): void
    {
        if ($this->pdo->exec($statement) === false) {
            $info = $this->pdo->errorInfo();
            throw new \RuntimeException((string) ($info[2] ?? 'La base de datos rechazó la sentencia.'));
        }
    }

    public function record(string $name, string $checksum): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->table()} (name, checksum, applied_at) VALUES (:name, :checksum, NOW())"
        );
        $stmt->execute(['name' => $name, 'checksum' => $checksum]);
    }

    public function tableExists(string $table): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = LOWER(:t)'
        );
        $stmt->execute(['t' => $table]);

        return (int) $stmt->fetchColumn() > 0;
    }

    public function columnExists(string $table, string $column): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() '
            . 'AND LOWER(TABLE_NAME) = LOWER(:t) AND LOWER(COLUMN_NAME) = LOWER(:c)'
        );
        $stmt->execute(['t' => $table, 'c' => $column]);

        return (int) $stmt->fetchColumn() > 0;
    }

    private function table(): string
    {
        return $this->naming->physical('migration');
    }
}
