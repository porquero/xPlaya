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
use Xplaya\Core\Access\Permission\GlobalPermission;
use Xplaya\Core\Access\Permission\GlobalPermissionValue;
use Xplaya\Core\Admin\PermissionAdministrator;

/**
 * POST /admin/permissions/roles/{role}/global (B002) - guarda
 * los 8 permisos globales del rol de una sola vez. Un
 * <select> puesto en "" (opción "Sin establecer") borra la fila en vez de
 * escribir un valor - es la única forma de volver un permiso global a
 * "no establecido" desde la UI, porque a diferencia de la matriz de
 * entidad x acción (donde 'no' y "sin fila" son indistinguibles en su
 * efecto), acá SÍ hace falta poder decir "nada", ya que
 * eso es justamente lo que test_one_silent_role... documenta
 * como el comportamiento correcto para un rol que calla.
 */
#[AsController]
final class PermissionGlobalSaveController
{
    public function __construct(
        private readonly PermissionAdministrator $permissions,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/permissions/roles/{role}/global', name: 'xplaya_admin_permissions_role_global_save', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $role, Request $request): Response
    {
        try {
            $this->permissions->findRole($role);
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_permissions_role_global', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        /** @var array<string, string> $submitted */
        $submitted = $request->request->all('global');
        $error = null;

        foreach (GlobalPermission::cases() as $permission) {
            // A permission the screen does not offer (nothing consults it yet)
            // is left exactly as stored.
            if (!$permission->isEnforced()) {
                continue;
            }

            $value = $submitted[$permission->value] ?? '';

            if ($value === '') {
                $this->permissions->removeGlobalPermission($role, $permission);
                continue;
            }

            $parsedValue = GlobalPermissionValue::tryFrom($value);
            if ($parsedValue === null) {
                $error = sprintf('Valor desconocido "%s" para "%s".', $value, $permission->value);
                break;
            }

            try {
                $this->permissions->setGlobalPermission($role, $permission, $parsedValue);
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
                break;
            }
        }

        $request->getSession()->getFlashBag()->add(
            $error === null ? 'success' : 'error',
            $error ?? 'Permisos globales guardados.',
        );

        return new RedirectResponse($this->router->generate('xplaya_admin_permissions_role', ['role' => $role]));
    }
}
