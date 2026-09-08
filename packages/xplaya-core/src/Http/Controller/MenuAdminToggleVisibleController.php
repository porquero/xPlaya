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
use Xplaya\Core\Access\Contract\MenuGatewayInterface;

/**
 * POST /admin/menu/{id}/toggle-visible (docs/28) - el interruptor
 * mostrar/ocultar de una fila puntual, mismo patron POST+CSRF+redirect que
 * SchemaToggleCustomizableController (docs/18). Nunca borra el item, solo
 * lo saca (o lo vuelve a meter) del sidebar - MenuGatewayInterface::
 * findTree(includeHidden: true) lo sigue trayendo para esta misma pantalla.
 */
#[AsController]
final class MenuAdminToggleVisibleController
{
    public function __construct(
        private readonly MenuGatewayInterface $menu,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/menu/{id}/toggle-visible', name: 'xplaya_admin_menu_toggle_visible', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $id, Request $request): Response
    {
        if ($this->menu->findById($id) === null) {
            throw new NotFoundHttpException(sprintf('Unknown menu item "%s".', $id));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_menu_toggle_visible', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $this->menu->setVisible($id, $request->request->has('visible'));

        return new RedirectResponse($this->router->generate('xplaya_admin_menu_list'));
    }
}
