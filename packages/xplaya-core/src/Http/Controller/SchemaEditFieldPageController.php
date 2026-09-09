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
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * GET/POST /admin/schema/entities/{entity}/fields/{field}/edit -
 * lo único que un administrador puede seguir cambiando de un campo ya
 * creado (regla 11: nombre lógico y tipo, congelados para siempre): valor
 * por defecto, dato personal, y relajar NOT NULL a anulable (nunca al
 * revés - ver SchemaSynchronizer::editField()). Un campo deprecated
 * no se puede editar - se muestra la página igual, sin
 * formulario, con el mismo criterio que SchemaAddFieldPageController usa
 * para una entidad sin personalización habilitada.
 */
#[AsController]
final class SchemaEditFieldPageController
{
    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/fields/{field}/edit', name: 'xplaya_admin_schema_field_edit', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, string $field, Request $request): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        try {
            $current = $this->synchronizer->findFieldForEdit($entity, $field);
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        if ($current['deprecated']) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/field_edit.html.twig', [
                'entity' => $entity,
                'field' => $field,
                'current' => $current,
                'values' => ['default' => (string) $current['defaultValue'], 'personalData' => $current['isPersonalData'], 'relaxNullable' => false],
                'error' => null,
                'deprecated' => true,
            ]), 422);
        }

        if (!$request->isMethod('POST')) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/field_edit.html.twig', [
                'entity' => $entity,
                'field' => $field,
                'current' => $current,
                'values' => ['default' => (string) $current['defaultValue'], 'personalData' => $current['isPersonalData'], 'relaxNullable' => false],
                'error' => null,
                'deprecated' => false,
            ]));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_field_edit', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $values = [
            'default' => (string) $request->request->get('default', ''),
            'personalData' => $request->request->has('personalData'),
            'relaxNullable' => $request->request->has('relaxNullable'),
        ];

        try {
            $this->synchronizer->editField(
                $entity,
                $field,
                $values['default'] === '' ? null : $values['default'],
                $values['personalData'],
                $values['relaxNullable'],
            );

            return new RedirectResponse($this->router->generate('xplaya_admin_schema_entity_detail', ['entity' => $entity]));
        } catch (\LogicException|\InvalidArgumentException $e) {
            return new Response($this->twig->render('@XplayaCore/admin/schema/field_edit.html.twig', [
                'entity' => $entity,
                'field' => $field,
                'current' => $current,
                'values' => $values,
                'error' => $e->getMessage(),
                'deprecated' => false,
            ]));
        }
    }
}
