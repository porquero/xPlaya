<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Persistence;

use PDO;
use Xplaya\Core\Access\Contract\DashboardGatewayInterface;
use Xplaya\Core\Access\Dashboard\Dashboard;
use Xplaya\Core\Access\Dashboard\DashboardPanel;
use Xplaya\Core\Access\Meta\TableNaming;

/**
 * Plain PDO over xplaya_dashboard, xplaya_dashboard_role and
 * xplaya_dashboard_panel: small fixed-shape tables with no row ACL, written
 * only through DashboardAdministrator.
 */
final class PdoDashboardGateway implements DashboardGatewayInterface
{
    private const PANEL_COLUMNS = 'id, dashboard_id, kind, config, sort_order, width, height, grid_x, grid_y';

    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNaming $naming = new TableNaming(),
    ) {
    }

    public function insert(Dashboard $dashboard): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->table('dashboard')} (id, name, sort_order, created_at, modified_at, deleted)
             VALUES (:id, :name, :sortOrder, NOW(), NOW(), 0)"
        );
        $stmt->execute(['id' => $dashboard->id, 'name' => $dashboard->name, 'sortOrder' => $dashboard->sortOrder]);

        $this->replaceRoles($dashboard->id, $dashboard->roleIds);
    }

    public function update(Dashboard $dashboard): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table('dashboard')} SET name = :name, sort_order = :sortOrder, modified_at = NOW() WHERE id = :id AND deleted = 0"
        );
        $stmt->execute(['id' => $dashboard->id, 'name' => $dashboard->name, 'sortOrder' => $dashboard->sortOrder]);

        $this->replaceRoles($dashboard->id, $dashboard->roleIds);
    }

    public function delete(string $id): void
    {
        $this->pdo->prepare("UPDATE {$this->table('dashboard')} SET deleted = 1, modified_at = NOW() WHERE id = :id")->execute(['id' => $id]);
        $this->pdo->prepare("UPDATE {$this->table('dashboard_panel')} SET deleted = 1, modified_at = NOW() WHERE dashboard_id = :id")->execute(['id' => $id]);
        $this->pdo->prepare("UPDATE {$this->table('dashboard_role')} SET deleted = 1 WHERE dashboard_id = :id")->execute(['id' => $id]);
    }

    public function find(string $id): ?Dashboard
    {
        $stmt = $this->pdo->prepare("SELECT id, name, sort_order FROM {$this->table('dashboard')} WHERE id = :id AND deleted = 0");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydrate($row, $this->rolesOf([$id]));
    }

    public function findAll(): array
    {
        $rows = $this->pdo->query("SELECT id, name, sort_order FROM {$this->table('dashboard')} WHERE deleted = 0 ORDER BY sort_order ASC, name ASC, id ASC")
            ->fetchAll(PDO::FETCH_ASSOC);
        $roles = $this->rolesOf(array_map(static fn (array $row): string => (string) $row['id'], $rows));

        return array_map(fn (array $row): Dashboard => $this->hydrate($row, $roles), $rows);
    }

    public function insertPanel(DashboardPanel $panel): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->table('dashboard_panel')} (id, dashboard_id, kind, config, sort_order, width, height, grid_x, grid_y, created_at, modified_at, deleted)
             VALUES (:id, :dashboardId, :kind, :config, :sortOrder, :width, :height, :x, :y, NOW(), NOW(), 0)"
        );
        $stmt->execute([
            'id' => $panel->id,
            'dashboardId' => $panel->dashboardId,
            'kind' => $panel->kind,
            'config' => $this->encode($panel->config),
            'sortOrder' => $panel->sortOrder,
            'width' => $panel->width,
            'height' => $panel->height,
            'x' => $panel->x,
            'y' => $panel->y,
        ]);
    }

    public function updatePanel(DashboardPanel $panel): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table('dashboard_panel')} SET config = :config, width = :width, height = :height, modified_at = NOW() WHERE id = :id AND deleted = 0"
        );
        $stmt->execute(['id' => $panel->id, 'config' => $this->encode($panel->config), 'width' => $panel->width, 'height' => $panel->height]);
    }

    public function deletePanel(string $id): void
    {
        $this->pdo->prepare("UPDATE {$this->table('dashboard_panel')} SET deleted = 1, modified_at = NOW() WHERE id = :id")->execute(['id' => $id]);
    }

    public function findPanel(string $id): ?DashboardPanel
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::PANEL_COLUMNS . " FROM {$this->table('dashboard_panel')} WHERE id = :id AND deleted = 0");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->hydratePanel($row);
    }

    public function findPanels(string $dashboardId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::PANEL_COLUMNS . " FROM {$this->table('dashboard_panel')} WHERE dashboard_id = :dashboardId AND deleted = 0 ORDER BY sort_order ASC, id ASC"
        );
        $stmt->execute(['dashboardId' => $dashboardId]);

        return array_map($this->hydratePanel(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function savePanelLayout(string $dashboardId, array $cells): void
    {
        usort($cells, static fn (array $a, array $b): int => [$a['y'], $a['x']] <=> [$b['y'], $b['x']]);
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table('dashboard_panel')} SET grid_x = :x, grid_y = :y, width = :w, height = :h, sort_order = :sortOrder, modified_at = NOW()
             WHERE id = :id AND dashboard_id = :dashboardId AND deleted = 0"
        );
        foreach ($cells as $index => $cell) {
            $stmt->execute(['x' => $cell['x'], 'y' => $cell['y'], 'w' => $cell['w'], 'h' => $cell['h'], 'sortOrder' => $index + 1, 'id' => $cell['id'], 'dashboardId' => $dashboardId]);
        }
    }

    public function reorderPanels(string $dashboardId, array $orderedPanelIds): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table('dashboard_panel')} SET sort_order = :sortOrder, modified_at = NOW() WHERE id = :id AND dashboard_id = :dashboardId AND deleted = 0"
        );
        foreach (array_values($orderedPanelIds) as $index => $id) {
            $stmt->execute(['sortOrder' => $index + 1, 'id' => $id, 'dashboardId' => $dashboardId]);
        }
    }

    /**
     * The link table has no `deleted` in its key, so a role that was removed and
     * is added again revives its row instead of colliding with it.
     *
     * @param list<string> $roleIds
     */
    private function replaceRoles(string $dashboardId, array $roleIds): void
    {
        $this->pdo->prepare("UPDATE {$this->table('dashboard_role')} SET deleted = 1 WHERE dashboard_id = :id")->execute(['id' => $dashboardId]);

        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->table('dashboard_role')} (dashboard_id, role_id, deleted) VALUES (:dashboardId, :roleId, 0)
             ON DUPLICATE KEY UPDATE deleted = 0"
        );
        foreach ($roleIds as $roleId) {
            $stmt->execute(['dashboardId' => $dashboardId, 'roleId' => $roleId]);
        }
    }

    /**
     * @param list<string> $dashboardIds
     * @return array<string, list<string>> Dashboard id => role ids.
     */
    private function rolesOf(array $dashboardIds): array
    {
        if ($dashboardIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($dashboardIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT dashboard_id, role_id FROM {$this->table('dashboard_role')} WHERE deleted = 0 AND dashboard_id IN ({$placeholders}) ORDER BY role_id ASC"
        );
        $stmt->execute($dashboardIds);

        $roles = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $roles[(string) $row['dashboard_id']][] = (string) $row['role_id'];
        }

        return $roles;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, list<string>> $roles
     */
    private function hydrate(array $row, array $roles): Dashboard
    {
        return new Dashboard((string) $row['id'], (string) $row['name'], (int) $row['sort_order'], $roles[(string) $row['id']] ?? []);
    }

    /** @param array<string, mixed> $row */
    private function hydratePanel(array $row): DashboardPanel
    {
        return new DashboardPanel(
            (string) $row['id'],
            (string) $row['dashboard_id'],
            (string) $row['kind'],
            (array) json_decode((string) $row['config'], true, 512, JSON_THROW_ON_ERROR),
            (int) $row['sort_order'],
            (int) $row['width'],
            (int) $row['height'],
            $row['grid_x'] === null ? null : (int) $row['grid_x'],
            $row['grid_y'] === null ? null : (int) $row['grid_y'],
        );
    }

    /** @param array<string, mixed> $config */
    private function encode(array $config): string
    {
        return json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function table(string $logical): string
    {
        return $this->naming->physical($logical);
    }
}
