<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\RelationButtonLayoutGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO sobre xplaya_relation_button_layout (B048), misma razón que
 * PdoSmallListLayoutGateway: tabla chica, de forma fija, sin necesidad de
 * Doctrine DBAL.
 */
final class PdoRelationButtonLayoutGateway implements RelationButtonLayoutGatewayInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function findAll(): array
    {
        $stmt = $this->pdo->query(
            "SELECT parent_entity, relation_name, show_create_button, show_attach_button, visible, sort_position, grid_edit
             FROM {$this->naming->physical('relation_button_layout')}"
        );

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[$row['parent_entity']][$row['relation_name']] = [
                'showCreateButton' => $this->toNullableBool($row['show_create_button']),
                'showAttachButton' => $this->toNullableBool($row['show_attach_button']),
                'visible' => (bool) ((int) $row['visible']),
                'position' => $row['sort_position'] === null ? null : (int) $row['sort_position'],
                'gridEdit' => (bool) ((int) $row['grid_edit']),
            ];
        }

        return $rows;
    }

    public function saveAll(string $parentEntity, array $settingsByRelationName): void
    {
        $delete = $this->pdo->prepare(
            "DELETE FROM {$this->naming->physical('relation_button_layout')}
             WHERE parent_entity = :parentEntity AND relation_name = :relationName"
        );
        $upsert = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('relation_button_layout')}
                (parent_entity, relation_name, show_create_button, show_attach_button, visible, sort_position, grid_edit, created_at, modified_at)
             VALUES (:parentEntity, :relationName, :showCreateButton, :showAttachButton, :visible, :position, :gridEdit, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                show_create_button = VALUES(show_create_button),
                show_attach_button = VALUES(show_attach_button),
                visible = VALUES(visible),
                sort_position = VALUES(sort_position),
                grid_edit = VALUES(grid_edit),
                modified_at = NOW()"
        );

        foreach ($settingsByRelationName as $relationName => $flags) {
            $showCreateButton = $flags['showCreateButton'];
            $showAttachButton = $flags['showAttachButton'];
            $visible = $flags['visible'] ?? true;
            $position = $flags['position'] ?? null;
            $gridEdit = $flags['gridEdit'] ?? false;

            // "Heredar" en los dos botones no tiene nada que pisar - borrar
            // la fila en vez de guardar (null, null) evita acumular filas
            // que, leídas de vuelta (findAll()), no cambiarían nada
            // respecto al default de la entidad hija (ver el docblock de
            // RelationButtonLayoutGatewayInterface).
            if ($showCreateButton === null && $showAttachButton === null && $visible && $position === null && !$gridEdit) {
                $delete->execute(['parentEntity' => $parentEntity, 'relationName' => $relationName]);

                continue;
            }

            $upsert->execute([
                'parentEntity' => $parentEntity,
                'relationName' => $relationName,
                'showCreateButton' => $showCreateButton === null ? null : (int) $showCreateButton,
                'showAttachButton' => $showAttachButton === null ? null : (int) $showAttachButton,
                'visible' => (int) $visible,
                'position' => $position,
                'gridEdit' => (int) $gridEdit,
            ]);
        }
    }

    private function toNullableBool(mixed $value): ?bool
    {
        return $value === null ? null : (bool) ((int) $value);
    }
}
