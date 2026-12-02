<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\SearchLayoutGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * PDO plano sobre xplaya_entity_search_layout, mismo criterio que
 * PdoListLayoutGateway: tabla chica y de forma fija.
 */
final class PdoSearchLayoutGateway implements SearchLayoutGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function findAll(): array
    {
        $stmt = $this->pdo->query(
            "SELECT entity_name, fields
             FROM {$this->naming->physical('entity_search_layout')}"
        );

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $decoded = json_decode((string) $row['fields'], true);
            $rows[$row['entity_name']] = is_array($decoded)
                ? array_values(array_filter($decoded, 'is_string'))
                : [];
        }

        return $rows;
    }

    public function save(string $entityName, array $fields): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('entity_search_layout')}
                (entity_name, fields, created_at, modified_at)
             VALUES (:entityName, :fields, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                fields = VALUES(fields),
                modified_at = NOW()"
        );
        $stmt->execute([
            'entityName' => $entityName,
            'fields' => json_encode(array_values($fields), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }
}
