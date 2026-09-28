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
            "SELECT entity_name, columns, show_create_button, show_attach_button
             FROM {$this->naming->physical('entity_small_list_layout')}"
        );

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $decoded = json_decode((string) $row['columns'], true);
            $rows[$row['entity_name']] = [
                'columns' => is_array($decoded) ? $decoded : [],
                'showCreateButton' => $this->toNullableBool($row['show_create_button']),
                'showAttachButton' => $this->toNullableBool($row['show_attach_button']),
            ];
        }

        return $rows;
    }

    public function save(string $entityName, array $columns, ?bool $showCreateButton = null, ?bool $showAttachButton = null): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('entity_small_list_layout')}
                (entity_name, columns, show_create_button, show_attach_button, created_at, modified_at)
             VALUES (:entityName, :columns, :showCreateButton, :showAttachButton, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                columns = VALUES(columns),
                show_create_button = VALUES(show_create_button),
                show_attach_button = VALUES(show_attach_button),
                modified_at = NOW()"
        );
        $stmt->execute([
            'entityName' => $entityName,
            'columns' => json_encode($columns, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'showCreateButton' => $showCreateButton === null ? null : (int) $showCreateButton,
            'showAttachButton' => $showAttachButton === null ? null : (int) $showAttachButton,
        ]);
    }

    /**
     * PDO::FETCH_ASSOC sobre un TINYINT(1) NULL devuelve el string "0"/"1",
     * o null tal cual - nunca lo trae ya como bool, a diferencia de
     * columnas resueltas por Doctrine DBAL en otras partes del motor
     * (PdoSmallListLayoutGateway es PDO plano, ver el docblock de la
     * clase).
     */
    private function toNullableBool(mixed $value): ?bool
    {
        return $value === null ? null : (bool) ((int) $value);
    }
}
