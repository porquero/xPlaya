<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\RolePermissionAdminGatewayInterface;
use Xplaya\Core\Admin\DashboardAdministrator;

/** GET /admin/dashboards - the dashboards in the order they appear on the home screen, with how many panels and which roles each has. */
#[AsController]
final class DashboardListPageController
{
    public function __construct(
        private readonly DashboardAdministrator $dashboards,
        private readonly RolePermissionAdminGatewayInterface $roles,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/admin/dashboards', name: 'xplaya_admin_dashboards', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(): Response
    {
        $roleNames = [];
        foreach ($this->roles->listRoles() as $role) {
            $roleNames[$role['id']] = $role['name'];
        }

        $rows = [];
        foreach ($this->dashboards->all() as $dashboard) {
            $rows[] = [
                'dashboard' => $dashboard,
                'panelCount' => count($this->dashboards->panels($dashboard->id)),
                'roleNames' => array_map(static fn (string $id): string => $roleNames[$id] ?? $id, $dashboard->roleIds),
            ];
        }

        return new Response($this->twig->render('@XplayaCore/admin/dashboards/list.html.twig', ['rows' => $rows]));
    }
}
