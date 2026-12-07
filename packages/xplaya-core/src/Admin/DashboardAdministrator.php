<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Contract\DashboardGatewayInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\RolePermissionAdminGatewayInterface;
use Xplaya\Core\Access\Dashboard\Dashboard;
use Xplaya\Core\Access\Dashboard\DashboardPanel;
use Xplaya\Core\Access\Dashboard\InvalidReportingConfigException;
use Xplaya\Core\Access\Dashboard\PanelKindRegistry;

/**
 * The only way a dashboard, its roles and its panels get saved. A panel is
 * checked by its own kind: the dashboard only checks what is common to every
 * panel (a known kind, a width out of 12).
 *
 * No Symfony imports.
 */
final class DashboardAdministrator
{
    public const MAX_NAME_LENGTH = 150;

    public function __construct(
        private readonly DashboardGatewayInterface $dashboards,
        private readonly RolePermissionAdminGatewayInterface $roles,
        private readonly PanelKindRegistry $kinds,
        private readonly IdGeneratorInterface $ids,
    ) {
    }

    /**
     * @param list<string> $roleIds Roles that see the dashboard; none means administrators only.
     * @return string The id of the new dashboard.
     * @throws InvalidReportingConfigException
     */
    public function create(string $name, array $roleIds): string
    {
        $dashboard = new Dashboard($this->ids->generate(), trim($name), $this->nextSortOrder(), $this->cleanRoles($roleIds));
        $this->assertValid($dashboard);
        $this->dashboards->insert($dashboard);

        return $dashboard->id;
    }

    /**
     * @param list<string> $roleIds
     * @throws \LogicException When there is no such dashboard.
     * @throws InvalidReportingConfigException
     */
    public function update(string $id, string $name, array $roleIds): void
    {
        $existing = $this->find($id);
        $dashboard = new Dashboard($id, trim($name), $existing->sortOrder, $this->cleanRoles($roleIds));
        $this->assertValid($dashboard);
        $this->dashboards->update($dashboard);
    }

    /** @throws \LogicException */
    public function delete(string $id): void
    {
        $this->find($id);
        $this->dashboards->delete($id);
    }

    /** @throws \LogicException */
    public function find(string $id): Dashboard
    {
        return $this->dashboards->find($id) ?? throw new \LogicException(sprintf('No existe el tablero "%s".', $id));
    }

    /** @return list<Dashboard> */
    public function all(): array
    {
        return $this->dashboards->findAll();
    }

    /** @return list<DashboardPanel> */
    public function panels(string $dashboardId): array
    {
        return $this->dashboards->findPanels($dashboardId);
    }

    /**
     * @param array<string, mixed> $config Whatever the kind of panel needs.
     * @return string The id of the new panel.
     * @throws \LogicException When the dashboard does not exist.
     * @throws InvalidReportingConfigException
     */
    public function addPanel(string $dashboardId, string $kind, array $config, int $width): string
    {
        $this->find($dashboardId);

        $panels = $this->dashboards->findPanels($dashboardId);
        $order = $panels === [] ? 1 : max(array_map(static fn (DashboardPanel $p): int => $p->sortOrder, $panels)) + 1;
        $panel = new DashboardPanel($this->ids->generate(), $dashboardId, $kind, $config, $order, $width);
        $this->assertPanelValid($panel);
        $this->dashboards->insertPanel($panel);

        return $panel->id;
    }

    /**
     * Changes the configuration and the width; the kind of a panel never changes.
     *
     * @param array<string, mixed> $config
     * @throws \LogicException When there is no such panel.
     * @throws InvalidReportingConfigException
     */
    public function updatePanel(string $panelId, array $config, int $width): void
    {
        $existing = $this->findPanel($panelId);
        $panel = new DashboardPanel($panelId, $existing->dashboardId, $existing->kind, $config, $existing->sortOrder, $width);
        $this->assertPanelValid($panel);
        $this->dashboards->updatePanel($panel);
    }

    /** @throws \LogicException */
    public function deletePanel(string $panelId): void
    {
        $this->findPanel($panelId);
        $this->dashboards->deletePanel($panelId);
    }

    /**
     * Moves a panel one place up or down among its dashboard's panels.
     *
     * @throws \LogicException When there is no such panel.
     */
    public function movePanel(string $panelId, bool $up): void
    {
        $panel = $this->findPanel($panelId);
        $ids = array_map(static fn (DashboardPanel $p): string => $p->id, $this->dashboards->findPanels($panel->dashboardId));

        $position = array_search($panelId, $ids, true);
        if ($position === false) {
            return;
        }

        $target = $up ? $position - 1 : $position + 1;
        if ($target < 0 || $target >= count($ids)) {
            return;
        }

        [$ids[$position], $ids[$target]] = [$ids[$target], $ids[$position]];
        $this->dashboards->reorderPanels($panel->dashboardId, $ids);
    }

    /** @throws \LogicException */
    public function findPanel(string $panelId): DashboardPanel
    {
        return $this->dashboards->findPanel($panelId) ?? throw new \LogicException(sprintf('No existe el panel "%s".', $panelId));
    }

    private function assertValid(Dashboard $dashboard): void
    {
        $issues = [];

        if ($dashboard->name === '') {
            $issues[] = 'Nombre: es obligatorio.';
        } elseif (mb_strlen($dashboard->name) > self::MAX_NAME_LENGTH) {
            $issues[] = sprintf('Nombre: máximo %d caracteres.', self::MAX_NAME_LENGTH);
        } else {
            foreach ($this->dashboards->findAll() as $other) {
                if ($other->id !== $dashboard->id && mb_strtolower($other->name) === mb_strtolower($dashboard->name)) {
                    $issues[] = sprintf('Nombre: ya hay otro tablero "%s".', $other->name);
                    break;
                }
            }
        }

        foreach ($dashboard->roleIds as $roleId) {
            if ($this->roles->findRole($roleId) === null) {
                $issues[] = sprintf('Roles: el rol "%s" no existe.', $roleId);
            }
        }

        if ($issues !== []) {
            throw new InvalidReportingConfigException($issues);
        }
    }

    private function assertPanelValid(DashboardPanel $panel): void
    {
        if (!$this->kinds->has($panel->kind)) {
            throw new InvalidReportingConfigException([sprintf('Tipo: "%s" no es un tipo de panel conocido.', $panel->kind)]);
        }

        $issues = [];
        if ($panel->width < DashboardPanel::MIN_WIDTH || $panel->width > DashboardPanel::MAX_WIDTH) {
            $issues[] = sprintf('Ancho: debe estar entre %d y %d.', DashboardPanel::MIN_WIDTH, DashboardPanel::MAX_WIDTH);
        }
        array_push($issues, ...$this->kinds->get($panel->kind)->validate($panel->config));

        if ($issues !== []) {
            throw new InvalidReportingConfigException($issues);
        }
    }

    /**
     * @param list<string> $roleIds
     * @return list<string>
     */
    private function cleanRoles(array $roleIds): array
    {
        return array_values(array_unique(array_filter(array_map('trim', $roleIds), static fn (string $id): bool => $id !== '')));
    }

    private function nextSortOrder(): int
    {
        $max = 0;
        foreach ($this->dashboards->findAll() as $dashboard) {
            $max = max($max, $dashboard->sortOrder);
        }

        return $max + 1;
    }
}
