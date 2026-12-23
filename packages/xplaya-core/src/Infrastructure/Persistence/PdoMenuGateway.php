<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\MenuGatewayInterface;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO sobre xplaya_menu_item, mismo
 * patron que PdoLabelGateway: tabla chica, de forma fija, sin necesidad
 * de Doctrine DBAL. Memoiza todas las filas por instancia - misma
 * garantia de vida que el resto de estos gateways (dura un request), asi
 * que nunca queda desactualizado respecto de una escritura hecha en OTRO
 * request; una escritura en la MISMA instancia (setVisible/reorder/
 * appendEntityItem/createGroup/createLink/updateItem/delete/
 * moveToGroup) limpia el cache a mano, por las dudas de que algo mas en
 * el mismo request vuelva a leer despues de escribir.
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
        // An entity removed by hand can leave its item behind: one is enough.
        $existing = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$this->naming->physical('menu_item')}
             WHERE kind = 'entity' AND entity_type = :entityType AND deleted = 0"
        );
        $existing->execute(['entityType' => $entityType]);
        if ((int) $existing->fetchColumn() > 0) {
            return;
        }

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
            'sortOrder' => $this->nextSortOrder(null),
        ]);

        $this->rowCache = null;
    }

    public function createGroup(string $labelDefault, string $icon, bool $requiresAdmin): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('menu_item')}
                (id, parent_id, kind, entity_type, route_name, active_route_prefix,
                 label_key, label_default, icon, requires_admin, visible, sort_order,
                 created_at, modified_at, deleted)
             VALUES
                (:id, NULL, 'group', NULL, NULL, NULL,
                 :labelKey, :labelDefault, :icon, :requiresAdmin, 1, :sortOrder,
                 NOW(), NOW(), 0)"
        );

        $id = $this->ids->generate();
        $stmt->execute([
            'id' => $id,
            'labelKey' => 'MenuGroup.' . $id,
            'labelDefault' => $labelDefault,
            'icon' => $icon,
            'requiresAdmin' => $requiresAdmin ? 1 : 0,
            'sortOrder' => $this->nextSortOrder(null),
        ]);

        $this->rowCache = null;
    }

    public function createLink(string $labelDefault, string $icon, bool $requiresAdmin, string $url): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->naming->physical('menu_item')}
                (id, parent_id, kind, entity_type, route_name, active_route_prefix, url,
                 label_key, label_default, icon, requires_admin, visible, sort_order,
                 created_at, modified_at, deleted)
             VALUES
                (:id, NULL, 'link', NULL, NULL, NULL, :url,
                 :labelKey, :labelDefault, :icon, :requiresAdmin, 1, :sortOrder,
                 NOW(), NOW(), 0)"
        );

        $id = $this->ids->generate();
        $stmt->execute([
            'id' => $id,
            'url' => $url,
            'labelKey' => 'MenuLink.' . $id,
            'labelDefault' => $labelDefault,
            'icon' => $icon,
            'requiresAdmin' => $requiresAdmin ? 1 : 0,
            'sortOrder' => $this->nextSortOrder(null),
        ]);

        $this->rowCache = null;
    }

    public function updateItem(string $id, string $labelDefault, string $icon, bool $requiresAdmin, ?string $url = null): void
    {
        $setUrl = $url !== null ? ', url = :url' : '';
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('menu_item')}
             SET label_default = :labelDefault, icon = :icon, requires_admin = :requiresAdmin, modified_at = NOW(){$setUrl}
             WHERE id = :id AND deleted = 0"
        );

        $params = [
            'labelDefault' => $labelDefault,
            'icon' => $icon,
            'requiresAdmin' => $requiresAdmin ? 1 : 0,
            'id' => $id,
        ];
        if ($url !== null) {
            $params['url'] = $url;
        }
        $stmt->execute($params);

        $this->rowCache = null;
    }

    public function delete(string $id): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('menu_item')}
             SET deleted = 1, modified_at = NOW()
             WHERE id = :id AND deleted = 0"
        );
        $stmt->execute(['id' => $id]);

        $this->rowCache = null;
    }

    public function moveToGroup(string $id, ?string $groupId): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->naming->physical('menu_item')}
             SET parent_id = :parentId, sort_order = :sortOrder, modified_at = NOW()
             WHERE id = :id AND deleted = 0"
        );
        $stmt->execute([
            'parentId' => $groupId,
            'sortOrder' => $this->nextSortOrder($groupId),
            'id' => $id,
        ]);

        $this->rowCache = null;
    }

    /**
     * Proximo sort_order libre para los hijos directos de $parentId (null
     * = nivel superior) - agregar/mover siempre va al final de esa lista.
     * Comparten esta cuenta appendEntityItem(), createGroup(),
     * createLink() y moveToGroup(): a diferencia de
     * otros pares de metodos de este motor que duplican a proposito por
     * ser dos calculos independientes, aca es
     * literalmente el mismo calculo repetido - antes,
     * appendEntityItem() lo tenia inline, ahora lo comparten los otros
     * tres.
     */
    private function nextSortOrder(?string $parentId): int
    {
        $where = $parentId === null ? 'parent_id IS NULL' : 'parent_id = :parentId';
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(MAX(sort_order), -1) + 1
             FROM {$this->naming->physical('menu_item')}
             WHERE deleted = 0 AND {$where}"
        );
        $stmt->execute($parentId === null ? [] : ['parentId' => $parentId]);

        return (int) $stmt->fetchColumn();
    }

    /** @return list<array<string, mixed>> */
    private function allRows(): array
    {
        if ($this->rowCache !== null) {
            return $this->rowCache;
        }

        $stmt = $this->pdo->query(
            "SELECT id, parent_id, kind, entity_type, route_name, active_route_prefix, url,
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
                'url' => $row['url'] !== null ? (string) $row['url'] : null,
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
