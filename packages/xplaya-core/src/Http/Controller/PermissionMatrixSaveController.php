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
use Xplaya\Core\Admin\PermissionAdministrator;

/**
 * POST /admin/permissions/roles/{role}/matrix (B002) - guarda de
 * una sola vez la matriz entidad x acción del rol
 * (PermissionRolePageController la muestra). Post/redirect/get: siempre
 * vuelve a la página GET, con un flash de éxito o de error - la misma
 * matriz que se ve después de guardar es una relectura real de la base,
 * nunca el estado que se acaba de enviar.
 */
#[AsController]
final class PermissionMatrixSaveController
{
    public function __construct(
        private readonly PermissionAdministrator $permissions,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/permissions/roles/{role}/matrix', name: 'xplaya_admin_permissions_role_matrix_save', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $role, Request $request): Response
    {
        try {
            $this->permissions->findRole($role);
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_permissions_role_matrix', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        /** @var array<string, array<string, string>> $access */
        $access = $request->request->all('access');

        try {
            $this->permissions->saveEntityPermissionMatrix($role, $access);
            $request->getSession()->getFlashBag()->add('success', 'Matriz de permisos guardada.');
        } catch (\InvalidArgumentException $e) {
            $request->getSession()->getFlashBag()->add('error', $e->getMessage());
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_permissions_role', ['role' => $role]));
    }
}
