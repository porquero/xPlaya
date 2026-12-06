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
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * POST /admin/schema/entities/{entity}/fields/{field}/actions-target - turns a
 * list field into a palette of action buttons whose answer is written to
 * another text field of the same entity, or back into a plain list field
 * (SchemaSynchronizer::setFieldActionsTarget()). An empty selection means
 * "plain list"; the catalogue of values is never touched, those values are
 * the actions the buttons offer.
 */
#[AsController]
final class SchemaFieldActionsTargetController
{
    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/fields/{field}/actions-target', name: 'xplaya_admin_schema_field_actions_target', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, string $field, Request $request): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_field_actions_target', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $target = trim((string) $request->request->get('responseField', ''));

        try {
            $this->synchronizer->setFieldActionsTarget($entity, $field, $target === '' ? null : $target);
            $request->getSession()->getFlashBag()->add('success', $target === ''
                ? 'El campo volvió a ser una lista común.'
                : 'Los valores de la lista ahora se muestran como botones de acción.');
        } catch (\LogicException $e) {
            $request->getSession()->getFlashBag()->add('error', $e->getMessage());
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_schema_field_enum_values', ['entity' => $entity, 'field' => $field]));
    }
}
