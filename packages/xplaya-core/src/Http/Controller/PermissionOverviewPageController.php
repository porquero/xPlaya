<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Admin\PermissionAdministrator;

/**
 * GET /admin/permissions (B002) - el picker de roles: la puerta
 * de entrada a la administración completa de permisos que quedaba
 * pendiente (matriz entidad x acción x alcance, excepciones de
 * campo, permisos globales). Alta/edición del rol en sí (nombre,
 * descripción, `grantsFullEntityAccess`) sigue siendo el CRUD genérico de
 * `/entities/Role` - esta pantalla no lo duplica, solo
 * enlaza a él.
 */
#[AsController]
final class PermissionOverviewPageController
{
    public function __construct(
        private readonly PermissionAdministrator $permissions,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/admin/permissions', name: 'xplaya_admin_permissions_list', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(): Response
    {
        return new Response($this->twig->render('@XplayaCore/admin/permissions/list.html.twig', [
            'roles' => $this->permissions->listRoles(),
        ]));
    }
}
