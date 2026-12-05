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
 * POST /admin/menu/links - crea un link personalizado de nivel
 * superior nuevo (kind='link'), visible, al final: una URL cualquiera
 * (interna, empezando con "/", o externa, "http(s)://...") que no
 * corresponde a ninguna entidad ni ruta de Symfony. Mismo patrón
 * post/redirect/get que MenuAdminCreateGroupController - tres
 * campos de texto y un checkbox no justifican una página propia.
 */
#[AsController]
final class MenuAdminCreateLinkController
{
    public function __construct(
        private readonly MenuAdministrator $menu,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/menu/links', name: 'xplaya_admin_menu_link_create', methods: ['POST'])]
    #[IsGranted('xplaya.menuManage')]
    public function __invoke(Request $request): Response
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_menu_link_create', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        try {
            $this->menu->createLink(
                (string) $request->request->get('label_default', ''),
                (string) $request->request->get('icon', ''),
                $request->request->has('requires_admin'),
                (string) $request->request->get('url', ''),
            );
            $request->getSession()->getFlashBag()->add('success', 'Link creado.');
        } catch (\InvalidArgumentException $e) {
            $request->getSession()->getFlashBag()->add('error', $e->getMessage());
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_menu_list'));
    }
}
