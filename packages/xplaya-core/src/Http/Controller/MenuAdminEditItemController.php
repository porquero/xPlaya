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
use Twig\Environment;
use Xplaya\Core\Admin\MenuAdministrator;

/**
 * GET/POST /admin/menu/{id}/edit (B010) - lo único que
 * un item de menú ya creado puede seguir cambiando sin afectar su
 * identidad (mismo criterio que regla 11 aplica a un campo de entidad):
 * etiqueta (label_default, el fallback que ya se usa
 * cuando no hay traducción cargada para labelKey), ícono, requiresAdmin
 * y, solo para kind='link', la URL - la única identidad que
 * SÍ es editable en ese kind (ver el docblock de MenuAdministrator). kind,
 * entityType/routeName y labelKey se muestran de solo lectura arriba del
 * formulario, nunca en un <input> - regla 11 en la propia UI.
 */
#[AsController]
final class MenuAdminEditItemController
{
    public function __construct(
        private readonly MenuAdministrator $menu,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/menu/{id}/edit', name: 'xplaya_admin_menu_item_edit', methods: ['GET', 'POST'])]
    #[IsGranted('xplaya.menuManage')]
    public function __invoke(string $id, Request $request): Response
    {
        try {
            $item = $this->menu->findItem($id);
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        if (!$request->isMethod('POST')) {
            return new Response($this->twig->render('@XplayaCore/admin/menu/item_edit.html.twig', [
                'item' => $item,
                'values' => [
                    'labelDefault' => $item['labelDefault'],
                    'icon' => $item['icon'],
                    'requiresAdmin' => $item['requiresAdmin'],
                    'url' => $item['url'],
                ],
                'error' => null,
            ]));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_menu_item_edit', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $values = [
            'labelDefault' => (string) $request->request->get('label_default', ''),
            'icon' => (string) $request->request->get('icon', ''),
            'requiresAdmin' => $request->request->has('requires_admin'),
            'url' => (string) $request->request->get('url', ''),
        ];

        try {
            $this->menu->updateItem(
                $id,
                $values['labelDefault'],
                $values['icon'],
                $values['requiresAdmin'],
                $item['kind'] === 'link' ? $values['url'] : null,
            );

            return new RedirectResponse($this->router->generate('xplaya_admin_menu_list'));
        } catch (\InvalidArgumentException $e) {
            return new Response($this->twig->render('@XplayaCore/admin/menu/item_edit.html.twig', [
                'item' => $item,
                'values' => $values,
                'error' => $e->getMessage(),
            ]));
        }
    }
}
