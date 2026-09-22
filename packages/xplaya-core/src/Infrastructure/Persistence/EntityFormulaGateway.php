<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\EntityFormulaGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO over xplaya_entity_formula, same reasoning as
 * SchemaGateway/PdoPermissionGateway: fixed, simply-keyed queries over the
 * schema catalog's own tables, no need for Doctrine DBAL.
 */
final class EntityFormulaGateway implements EntityFormulaGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function findAll(): array
    {
        $stmt = $this->pdo->query(
            "SELECT entity_name, formula
             FROM {$this->naming->physical('entity_formula')}"
        );

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[$row['entity_name']] = $row['formula'];
        }

        return $rows;
    }

    public function setFormula(string $entityName, ?string $formula): void
    {
        // Upsert: la primera vez que se configura una entidad no hay fila
        // que actualizar - a diferencia de entity_definition/field_definition,
        // acá no existe un paso previo de "crear" (la tabla es
        // independiente de is_customizable/is_ready a propósito).
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('entity_formula')}
                (entity_name, formula, created_at, modified_at)
             VALUES (:entityName, :formula, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                formula = VALUES(formula),
                modified_at = NOW()"
        );
        $stmt->execute([
            'entityName' => $entityName,
            'formula' => $formula,
        ]);
    }
}
