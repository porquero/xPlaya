<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\SmallDetailLayoutGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO sobre xplaya_entity_small_detail_layout (B041), misma razón
 * que PdoLayoutGateway: tabla chica, de forma fija, sin necesidad de
 * Doctrine DBAL.
 */
final class PdoSmallDetailLayoutGateway implements SmallDetailLayoutGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function findAll(): array
    {
        $stmt = $this->pdo->query(
            "SELECT entity_name, layout
             FROM {$this->naming->physical('entity_small_detail_layout')}"
        );

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $decoded = json_decode((string) $row['layout'], true);
            $rows[$row['entity_name']] = is_array($decoded) ? $decoded : [];
        }

        return $rows;
    }

    public function save(string $entityName, array $rows): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('entity_small_detail_layout')}
                (entity_name, layout, created_at, modified_at)
             VALUES (:entityName, :layout, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                layout = VALUES(layout),
                modified_at = NOW()"
        );
        $stmt->execute([
            'entityName' => $entityName,
            'layout' => json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }
}
