<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\FieldEnumValueGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO sobre xplaya_field_enum_value, misma razón que
 * PdoLayoutGateway/EntityFormulaGateway: tabla chica, de forma fija, sin
 * necesidad de Doctrine DBAL.
 */
final class PdoFieldEnumValueGateway implements FieldEnumValueGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function findAllActive(): array
    {
        $stmt = $this->pdo->query(
            "SELECT fd.entity_definition_id AS entity_definition_id,
                    fd.logical_name         AS logical_name,
                    fev.value               AS value,
                    fev.label               AS label,
                    fev.color               AS color
             FROM {$this->naming->physical('field_enum_value')} fev
             INNER JOIN {$this->naming->physical('field_definition')} fd ON fd.id = fev.field_definition_id
             WHERE fev.deleted = 0 AND fd.deleted = 0
             ORDER BY fd.entity_definition_id ASC, fd.logical_name ASC, fev.sort_order ASC, fev.id ASC"
        );

        $byEntity = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byEntity[$row['entity_definition_id']][$row['logical_name']][] = [
                'value' => $row['value'],
                'label' => $row['label'],
                'color' => $row['color'],
            ];
        }

        return $byEntity;
    }

    public function valuesForField(string $fieldDefinitionId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, value, label, color
             FROM {$this->naming->physical('field_enum_value')}
             WHERE field_definition_id = :fieldDefinitionId AND deleted = 0
             ORDER BY sort_order ASC, id ASC"
        );
        $stmt->execute(['fieldDefinitionId' => $fieldDefinitionId]);

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => $row['id'],
                'value' => $row['value'],
                'label' => $row['label'],
                'color' => $row['color'],
            ];
        }

        return $rows;
    }

    public function valueExistsForField(string $fieldDefinitionId, string $value): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1
             FROM {$this->naming->physical('field_enum_value')}
             WHERE field_definition_id = :fieldDefinitionId AND value = :value AND deleted = 0
             LIMIT 1"
        );
        $stmt->execute(['fieldDefinitionId' => $fieldDefinitionId, 'value' => $value]);

        return $stmt->fetchColumn() !== false;
    }

    public function insertValue(string $id, string $fieldDefinitionId, string $value, string $label, int $sortOrder, ?string $color = null): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('field_enum_value')}
                (id, field_definition_id, value, label, color, sort_order, created_at, modified_at)
             VALUES (:id, :fieldDefinitionId, :value, :label, :color, :sortOrder, NOW(), NOW())"
        );
        $stmt->execute([
            'id' => $id,
            'fieldDefinitionId' => $fieldDefinitionId,
            'value' => $value,
            'label' => $label,
            'color' => $color,
            'sortOrder' => $sortOrder,
        ]);
    }

    public function updateValueLabel(string $id, string $label): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('field_enum_value')}
             SET label = :label, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute(['id' => $id, 'label' => $label]);
    }

    public function updateValueColor(string $id, ?string $color): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('field_enum_value')}
             SET color = :color, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute(['id' => $id, 'color' => $color]);
    }

    public function deleteValue(string $id): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('field_enum_value')}
             SET deleted = 1, modified_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute(['id' => $id]);
    }
}
