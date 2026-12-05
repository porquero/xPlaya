<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Csrf\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Admin\MenuAdministrator;

/**
 * POST /admin/menu/{id}/delete (B010) - borrado lógico (regla 9)
 * de un item de menú, sea grupo, entidad o ruta. MenuAdministrator
 * rechaza de entrada un grupo que todavía tiene hijos (ver su docblock) -
 * ese rechazo llega acá como flash de error en vez de un 500, mismo
 * patrón que SchemaDeleteEntityController.
 */
#[AsController]
final class MenuAdminDeleteController
{
    public function __construct(
        private readonly MenuAdministrator $menu,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/menu/{id}/delete', name: 'xplaya_admin_menu_delete', methods: ['POST'])]
    #[IsGranted('xplaya.menuManage')]
    public function __invoke(string $id, Request $request): Response
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_menu_delete', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        try {
            $this->menu->delete($id);
            $request->getSession()->getFlashBag()->add('success', 'Item de menú borrado.');
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        } catch (\InvalidArgumentException $e) {
            $request->getSession()->getFlashBag()->add('error', $e->getMessage());
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_menu_list'));
    }
}
