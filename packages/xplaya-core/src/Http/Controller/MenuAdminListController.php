<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\MenuGatewayInterface;

/**
 * GET /admin/menu (docs/28) - la pantalla de administracion del menu:
 * mostrar/ocultar cada item y arrastrar para reordenar (dentro de su
 * misma lista - nivel superior, o los hijos de un grupo puntual, nunca
 * cruzando de una a otra). A diferencia de /entities/{type}, esto no es
 * CRUD generico sobre una entidad de negocio - es una pantalla de
 * administracion de esquema mas, mismo eje que /admin/schema/entities
 * (docs/17): gateada por ROLE_ADMIN, no por el motor de permisos por
 * fila/campo.
 *
 * $includeHidden=true a proposito: a diferencia de Http\MenuBuilder (el
 * sidebar real, que nunca muestra un item oculto), el administrador
 * necesita ver TODO para poder mostrarlo de nuevo.
 */
#[AsController]
final class MenuAdminListController
{
    public function __construct(
        private readonly MenuGatewayInterface $menu,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/admin/menu', name: 'xplaya_admin_menu_list', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(): Response
    {
        return new Response($this->twig->render('@XplayaCore/admin/menu/list.html.twig', [
            'items' => $this->menu->findTree(includeHidden: true),
        ]));
    }
}
