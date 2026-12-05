<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Csrf\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Admin\MenuAdministrator;

/**
 * POST /admin/menu/groups (B010) - crea un grupo de nivel
 * superior nuevo (kind='group'), visible, al final. Post/redirect/get
 * hacia la misma /admin/menu con un flash de éxito o de error - mismo
 * patrón que PermissionMatrixSaveController, elegido en vez de
 * re-renderizar el formulario con los valores enviados porque son solo
 * dos campos de texto y un checkbox: no vale la pena una página propia
 * para este formulario, que vive embebido arriba de la lista.
 */
#[AsController]
final class MenuAdminCreateGroupController
{
    public function __construct(
        private readonly MenuAdministrator $menu,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/menu/groups', name: 'xplaya_admin_menu_group_create', methods: ['POST'])]
    #[IsGranted('xplaya.menuManage')]
    public function __invoke(Request $request): Response
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_menu_group_create', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        try {
            $this->menu->createGroup(
                (string) $request->request->get('label_default', ''),
                (string) $request->request->get('icon', ''),
                $request->request->has('requires_admin'),
            );
            $request->getSession()->getFlashBag()->add('success', 'Grupo creado.');
        } catch (\InvalidArgumentException $e) {
            $request->getSession()->getFlashBag()->add('error', $e->getMessage());
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_menu_list'));
    }
}
