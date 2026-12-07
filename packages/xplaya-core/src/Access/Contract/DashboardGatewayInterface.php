<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Dashboard\Dashboard;
use Xplaya\Core\Access\Dashboard\DashboardPanel;

/**
 * Storage of dashboards, the roles that see them and their panels
 * (xplaya_dashboard, xplaya_dashboard_role, xplaya_dashboard_panel).
 * Configuration written only through DashboardAdministrator: small tables with
 * no row ACL.
 */
interface DashboardGatewayInterface
{
    public function insert(Dashboard $dashboard): void;

    /** Rewrites the name, the order and the whole set of roles. */
    public function update(Dashboard $dashboard): void;

    /** Soft delete of the dashboard and of its panels. */
    public function delete(string $id): void;

    public function find(string $id): ?Dashboard;

    /** @return list<Dashboard> Every dashboard in order, each with its roles. */
    public function findAll(): array;

    public function insertPanel(DashboardPanel $panel): void;

    /** Rewrites the configuration and the width; a panel keeps its kind and its dashboard. */
    public function updatePanel(DashboardPanel $panel): void;

    /** Soft delete. */
    public function deletePanel(string $id): void;

    public function findPanel(string $id): ?DashboardPanel;

    /** @return list<DashboardPanel> The panels of one dashboard, in order. */
    public function findPanels(string $dashboardId): array;

    /**
     * Saves where each panel sits (column, row, width, height) and, with it, their order:
     * top to bottom, left to right. Ids that are not panels of that dashboard are ignored.
     *
     * @param list<array{id: string, x: int, y: int, w: int, h: int}> $cells
     */
    public function savePanelLayout(string $dashboardId, array $cells): void;

    /**
     * Sets the order of the panels of a dashboard: the first id gets 1, the
     * next 2, and so on. Ids that are not panels of that dashboard are ignored.
     *
     * @param list<string> $orderedPanelIds
     */
    public function reorderPanels(string $dashboardId, array $orderedPanelIds): void;
}
