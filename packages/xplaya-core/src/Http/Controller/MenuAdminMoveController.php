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
 * POST /admin/menu/{id}/move (B010) - mueve un item 'entity'/
 * 'route' hacia un grupo puntual, o de vuelta al nivel superior
 * (group_id vacío). Lo dispara el <select> de cada fila en
 * admin/menu/list.html.twig al cambiar de valor (onchange, mismo patrón
 * que el interruptor de mostrar/ocultar) - un solo POST, sin
 * fetch propio. Un grupo nunca puede moverse (dos niveles nada
 * más) - MenuAdministrator lo rechaza, aunque la plantilla ni siquiera le
 * ofrece el <select> a una fila de tipo grupo.
 */
#[AsController]
final class MenuAdminMoveController
{
    public function __construct(
        private readonly MenuAdministrator $menu,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/menu/{id}/move', name: 'xplaya_admin_menu_move', methods: ['POST'])]
    #[IsGranted('xplaya.menuManage')]
    public function __invoke(string $id, Request $request): Response
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_menu_move', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $groupId = (string) $request->request->get('group_id', '');

        try {
            $this->menu->moveToGroup($id, $groupId === '' ? null : $groupId);
            $request->getSession()->getFlashBag()->add('success', 'Item movido.');
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        } catch (\InvalidArgumentException $e) {
            $request->getSession()->getFlashBag()->add('error', $e->getMessage());
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_menu_list'));
    }
}
