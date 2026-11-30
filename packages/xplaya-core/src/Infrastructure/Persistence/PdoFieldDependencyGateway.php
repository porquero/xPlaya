<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\FieldDependencyGatewayInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * PDO plano sobre xplaya_field_dependency, mismo molde que PdoLayoutGateway.
 * Borrado lógico: reemplazar las reglas de una entidad marca las anteriores
 * como borradas y inserta las nuevas.
 */
final class PdoFieldDependencyGateway implements FieldDependencyGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly IdGeneratorInterface $ids,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function findAll(): array
    {
        $stmt = $this->pdo->query(
            "SELECT entity_name, target_field, effect, controller_field, operator, `values`
             FROM {$this->naming->physical('field_dependency')}
             WHERE deleted = 0
             ORDER BY created_at ASC, id ASC"
        );

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $decoded = $row['values'] !== null ? json_decode((string) $row['values'], true) : [];
            $rows[$row['entity_name']][] = [
                'targetField' => (string) $row['target_field'],
                'effect' => (string) $row['effect'],
                'controllerField' => (string) $row['controller_field'],
                'operator' => (string) $row['operator'],
                'values' => is_array($decoded) ? array_values(array_map('strval', $decoded)) : [],
            ];
        }

        return $rows;
    }

    public function replaceForEntity(string $entityName, array $rules): void
    {
        $table = $this->naming->physical('field_dependency');

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare("UPDATE {$table} SET deleted = 1, modified_at = NOW() WHERE entity_name = :entity AND deleted = 0")
                ->execute(['entity' => $entityName]);

            $insert = $this->pdo->prepare(
                "INSERT INTO {$table}
                    (id, entity_name, target_field, effect, controller_field, operator, `values`, created_at, modified_at, deleted)
                 VALUES (:id, :entity, :target, :effect, :controller, :operator, :values, NOW(), NOW(), 0)"
            );
            foreach ($rules as $rule) {
                $insert->execute([
                    'id' => $this->ids->generate(),
                    'entity' => $entityName,
                    'target' => $rule['targetField'],
                    'effect' => $rule['effect'],
                    'controller' => $rule['controllerField'],
                    'operator' => $rule['operator'],
                    'values' => $rule['values'] === [] ? null : json_encode($rule['values'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();

            throw $e;
        }
    }
}
