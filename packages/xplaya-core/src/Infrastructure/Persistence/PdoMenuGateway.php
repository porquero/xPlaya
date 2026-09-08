<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\MenuGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO sobre xplaya_menu_item (docs/28), mismo patron que
 * PdoLabelGateway: tabla chica, de forma fija, sin necesidad de Doctrine
 * DBAL. Memoiza todas las filas por instancia - misma garantia de vida
 * que el resto de estos gateways (dura un request), asi que nunca queda
 * desactualizado respecto de una escritura hecha en OTRO request; una
 * escritura en la MISMA instancia (setVisible/reorder/appendEntityItem)
 * limpia el cache a mano, por las dudas de que algo mas en el mismo
 * request vuelva a leer despues de escribir.
 */
final class PdoMenuGateway implements MenuGatewayInterface
{
    /** @var list<array<string, mixed>>|null */
    private ?array $rowCache = null;

    public function __construct(
        private readonly PDO $pdo,
        private readonly IdGeneratorInterface $ids,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function findTree(bool $includeHidden): array
    {
        $rows = $this->allRows();
        if (!$includeHidden) {
            $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['visible']));
        }

        return $this->nest($rows, null);
    }

    public function findById(string $id): ?array
    {
        foreach ($this->allRows() as $row) {
            if ($row['id'] === $id) {
                return $row + ['children' => []];
            }
        }

        return null;
    }

    public function setVisible(string $id, bool $visible): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('menu_item')}
             SET visible = :visible, modified_at = NOW()
             WHERE id = :id AND deleted = 0"
        );
        $stmt->execute(['visible' => $visible ? 1 : 0, 'id' => $id]);

        $this->rowCache = null;
    }

    public function reorder(?string $parentId, array $orderedIds): void
    {
        $where = $parentId === null ? 'parent_id IS NULL' : 'parent_id = :parentId';
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('menu_item')}
             SET sort_order = :sortOrder, modified_at = NOW()
             WHERE id = :id AND deleted = 0 AND {$where}"
        );

        foreach (array_values($orderedIds) as $index => $id) {
            $params = ['sortOrder' => $index, 'id' => $id];
            if ($parentId !== null) {
                $params['parentId'] = $parentId;
            }
            $stmt->execute($params);
        }

        $this->rowCache = null;
    }

    public function appendEntityItem(string $entityType): void
    {
        $nextOrder = (int) $this->pdo->query(
            "SELECT COALESCE(MAX(sort_order), -1) + 1
             FROM {$this->naming->physical('menu_item')}
             WHERE parent_id IS NULL AND deleted = 0"
        )->fetchColumn();

        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('menu_item')}
                (id, parent_id, kind, entity_type, route_name, active_route_prefix,
                 label_key, label_default, icon, requires_admin, visible, sort_order,
                 created_at, modified_at, deleted)
             VALUES
                (:id, NULL, 'entity', :entityType, NULL, NULL,
                 :labelKey, :labelDefault, 'article', 0, 1, :sortOrder,
                 NOW(), NOW(), 0)"
        );
        $stmt->execute([
            'id' => $this->ids->generate(),
            'entityType' => $entityType,
            'labelKey' => $entityType . '.plural',
            'labelDefault' => $entityType . 's',
            'sortOrder' => $nextOrder,
        ]);

        $this->rowCache = null;
    }

    /** @return list<array<string, mixed>> */
    private function allRows(): array
    {
        if ($this->rowCache !== null) {
            return $this->rowCache;
        }

        $stmt = $this->pdo->query(
            "SELECT id, parent_id, kind, entity_type, route_name, active_route_prefix,
                    label_key, label_default, icon, requires_admin, visible, sort_order
             FROM {$this->naming->physical('menu_item')}
             WHERE deleted = 0
             ORDER BY sort_order ASC, id ASC"
        );

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (string) $row['id'],
                'parentId' => $row['parent_id'] !== null ? (string) $row['parent_id'] : null,
                'kind' => (string) $row['kind'],
                'entityType' => $row['entity_type'] !== null ? (string) $row['entity_type'] : null,
                'routeName' => $row['route_name'] !== null ? (string) $row['route_name'] : null,
                'activeRoutePrefix' => $row['active_route_prefix'] !== null ? (string) $row['active_route_prefix'] : null,
                'labelKey' => (string) $row['label_key'],
                'labelDefault' => (string) $row['label_default'],
                'icon' => (string) $row['icon'],
                'requiresAdmin' => (bool) $row['requires_admin'],
                'visible' => (bool) $row['visible'],
                'sortOrder' => (int) $row['sort_order'],
            ];
        }

        return $this->rowCache = $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function nest(array $rows, ?string $parentId): array
    {
        $result = [];
        foreach ($rows as $row) {
            if ($row['parentId'] !== $parentId) {
                continue;
            }

            $row['children'] = $row['kind'] === 'group' ? $this->nest($rows, $row['id']) : [];
            $result[] = $row;
        }

        return $result;
    }
}
