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
use Xplaya\Core\Admin\PermissionAdministrator;

/**
 * GET/POST /admin/permissions/roles/{role}/entities/{entity}/fields
 * (B002) - las excepciones de campo: por defecto
 * un campo se hereda del permiso de su entidad, y esta pantalla es donde
 * se declara la excepción puntual (el ejemplo del prototipo,
 * account.creditLimit oculto a Sales Representative, seguía siendo SQL a
 * mano hasta ahora).
 *
 * Cada campo es un radio de 4 estados en vez de dos checkboxes sueltos,
 * a propósito: "editar sin leer" no es un estado válido
 * (database/schema.sql, CHECK can_edit=0 OR can_read=1) y "hereda" no es
 * lo mismo que "sin acceso" - un <select> o un par de
 * checkboxes independientes podría representar las cuatro combinaciones
 * reales, pero dejaría que el navegador arme la inválida (editar
 * marcado, leer no) antes de que el servidor la rechace.
 */
#[AsController]
final class PermissionFieldExceptionsPageController
{
    private const STATE_INHERIT = 'inherit';
    private const STATE_DENY = 'deny';
    private const STATE_READ = 'read';
    private const STATE_READ_WRITE = 'readwrite';

    public function __construct(
        private readonly PermissionAdministrator $permissions,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/permissions/roles/{role}/entities/{entity}/fields', name: 'xplaya_admin_permissions_role_fields', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $role, string $entity, Request $request): Response
    {
        try {
            $roleRow = $this->permissions->findRole($role);
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        if (!$request->isMethod('POST')) {
            return $this->render($roleRow, $entity);
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_permissions_role_fields', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        /** @var array<string, string> $states */
        $states = $request->request->all('field');
        $error = null;

        foreach ($states as $field => $state) {
            try {
                match ($state) {
                    self::STATE_INHERIT => $this->permissions->removeFieldException($role, $entity, $field),
                    self::STATE_DENY => $this->permissions->setFieldException($role, $entity, $field, canRead: false, canEdit: false),
                    self::STATE_READ => $this->permissions->setFieldException($role, $entity, $field, canRead: true, canEdit: false),
                    self::STATE_READ_WRITE => $this->permissions->setFieldException($role, $entity, $field, canRead: true, canEdit: true),
                    default => throw new \InvalidArgumentException(sprintf('Estado desconocido "%s" para el campo "%s".', $state, $field)),
                };
            } catch (\LogicException|\InvalidArgumentException $e) {
                $error = $e->getMessage();
                break;
            }
        }

        $request->getSession()->getFlashBag()->add(
            $error === null ? 'success' : 'error',
            $error ?? sprintf('Excepciones de campo de "%s" guardadas.', $entity),
        );

        return new RedirectResponse($this->router->generate('xplaya_admin_permissions_role_fields', ['role' => $role, 'entity' => $entity]));
    }

    private function render(array $roleRow, string $entity): Response
    {
        try {
            $rows = $this->permissions->fieldExceptionRows($roleRow['id'], $entity);
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        return new Response($this->twig->render('@XplayaCore/admin/permissions/fields.html.twig', [
            'role' => $roleRow,
            'entity' => $entity,
            'rows' => $rows,
            'states' => [
                'inherit' => self::STATE_INHERIT,
                'deny' => self::STATE_DENY,
                'read' => self::STATE_READ,
                'readWrite' => self::STATE_READ_WRITE,
            ],
        ]));
    }
}
