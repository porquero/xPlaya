<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\RelationGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO over xplaya_relation_definition, same reasoning as
 * EntityFormulaGateway/SchemaGateway: fixed, simply-keyed queries over the
 * schema catalog's own tables, no need for Doctrine DBAL.
 */
final class RelationGateway implements RelationGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function findAll(): array
    {
        $stmt = $this->pdo->query(
            "SELECT many_entity, one_entity, belongs_to_name, has_many_name, fk_column, relation_type, via_table
             FROM {$this->naming->physical('relation_definition')}
             WHERE deleted = 0"
        );

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'manyEntity' => $row['many_entity'],
                'oneEntity' => $row['one_entity'],
                'belongsToName' => $row['belongs_to_name'],
                'hasManyName' => $row['has_many_name'],
                'fkColumn' => $row['fk_column'],
                'relationType' => $row['relation_type'],
                'viaTable' => $row['via_table'],
            ];
        }

        return $rows;
    }

    public function existsBetween(string $entityA, string $entityB): bool
    {
        // Placeholders unicos para cada aparicion, no reutilizados - PDO
        // con emulacion de prepares desactivada no admite un mismo
        // ":nombre" dos veces en la misma sentencia.
        $stmt = $this->pdo->prepare(
            "SELECT 1
             FROM {$this->naming->physical('relation_definition')}
             WHERE deleted = 0
               AND (
                   (many_entity = :m1 AND one_entity = :o1)
                   OR (many_entity = :m2 AND one_entity = :o2)
               )
             LIMIT 1"
        );
        $stmt->execute([
            'm1' => $entityA,
            'o1' => $entityB,
            'm2' => $entityB,
            'o2' => $entityA,
        ]);

        return (bool) $stmt->fetchColumn();
    }

    public function insert(
        string $id,
        string $manyEntity,
        string $oneEntity,
        string $belongsToName,
        string $hasManyName,
        string $fkColumn,
    ): void {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('relation_definition')}
                (id, many_entity, one_entity, belongs_to_name, has_many_name, fk_column, relation_type, via_table, created_at, modified_at, deleted)
             VALUES (:id, :manyEntity, :oneEntity, :belongsToName, :hasManyName, :fkColumn, 'ManyToOne', NULL, NOW(), NOW(), 0)"
        );
        $stmt->execute([
            'id' => $id,
            'manyEntity' => $manyEntity,
            'oneEntity' => $oneEntity,
            'belongsToName' => $belongsToName,
            'hasManyName' => $hasManyName,
            'fkColumn' => $fkColumn,
        ]);
    }

    public function insertManyToMany(
        string $id,
        string $entityA,
        string $relationNameOnA,
        string $entityB,
        string $relationNameOnB,
        string $viaTable,
    ): void {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('relation_definition')}
                (id, many_entity, one_entity, belongs_to_name, has_many_name, fk_column, relation_type, via_table, created_at, modified_at, deleted)
             VALUES (:id, :entityA, :entityB, :relationNameOnA, :relationNameOnB, NULL, 'ManyToMany', :viaTable, NOW(), NOW(), 0)"
        );
        $stmt->execute([
            'id' => $id,
            'entityA' => $entityA,
            'entityB' => $entityB,
            'relationNameOnA' => $relationNameOnA,
            'relationNameOnB' => $relationNameOnB,
            'viaTable' => $viaTable,
        ]);
    }

    public function findBetween(string $entityA, string $entityB): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, many_entity, one_entity, belongs_to_name, has_many_name, fk_column
             FROM {$this->naming->physical('relation_definition')}
             WHERE deleted = 0
               AND (
                   (many_entity = :m1 AND one_entity = :o1)
                   OR (many_entity = :m2 AND one_entity = :o2)
               )
             LIMIT 1"
        );
        $stmt->execute([
            'm1' => $entityA,
            'o1' => $entityB,
            'm2' => $entityB,
            'o2' => $entityA,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        return [
            'id' => $row['id'],
            'manyEntity' => $row['many_entity'],
            'oneEntity' => $row['one_entity'],
            'belongsToName' => $row['belongs_to_name'],
            'hasManyName' => $row['has_many_name'],
            'fkColumn' => $row['fk_column'],
        ];
    }

    public function delete(string $id): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('relation_definition')}
             SET deleted = 1, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute(['id' => $id]);
    }
}
