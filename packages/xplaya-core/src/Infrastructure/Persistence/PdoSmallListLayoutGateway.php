<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\SmallListLayoutGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO sobre xplaya_entity_small_list_layout (B041), misma razon que
 * PdoListLayoutGateway: tabla chica, de forma fija, sin necesidad de
 * Doctrine DBAL.
 *
 * No distingue las dos formas de elemento que la columna JSON puede tener
 * (string vs. array{field,width} - ver SmallListLayoutGatewayInterface) -
 * mismo criterio que PdoListLayoutGateway.
 */
final class PdoSmallListLayoutGateway implements SmallListLayoutGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function findAll(): array
    {
        $stmt = $this->pdo->query(
            "SELECT entity_name, columns
             FROM {$this->naming->physical('entity_small_list_layout')}"
        );

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $decoded = json_decode((string) $row['columns'], true);
            $rows[$row['entity_name']] = is_array($decoded) ? $decoded : [];
        }

        return $rows;
    }

    public function save(string $entityName, array $columns): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('entity_small_list_layout')}
                (entity_name, columns, created_at, modified_at)
             VALUES (:entityName, :columns, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                columns = VALUES(columns),
                modified_at = NOW()"
        );
        $stmt->execute([
            'entityName' => $entityName,
            'columns' => json_encode($columns, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }
}
