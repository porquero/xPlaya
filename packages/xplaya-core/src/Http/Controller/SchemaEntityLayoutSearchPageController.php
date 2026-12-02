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
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * GET/POST /admin/schema/entities/{entity}/layout/search - qué campos
 * recorre el cuadro de búsqueda del listado de esta entidad. Un solo
 * controlador con formulario plano: una lista de casillas, sin orden.
 * La validación vive en SchemaSynchronizer::setSearchFields().
 */
#[AsController]
final class SchemaEntityLayoutSearchPageController
{
    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/layout/search', name: 'xplaya_admin_schema_entity_layout_search', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, Request $request): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        $meta = $this->entities->get($entity);

        $candidates = [];
        foreach ($meta->fields as $field) {
            if ($field->visibility !== FieldVisibility::Internal && $field->visibility !== FieldVisibility::Deprecated) {
                $candidates[] = $field->logicalName;
            }
        }

        if (!$request->isMethod('POST')) {
            return $this->render($entity, $candidates, array_values(array_intersect($meta->searchFields, $candidates)), null);
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_entity_layout_search', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $selected = array_values(array_filter(
            $request->request->all('fields'),
            static fn ($name): bool => is_string($name) && $name !== '',
        ));

        try {
            $this->synchronizer->setSearchFields($entity, $selected);

            return new RedirectResponse($this->router->generate('xplaya_admin_schema_entity_detail', ['entity' => $entity]));
        } catch (\LogicException $e) {
            return $this->render($entity, $candidates, $selected, $e->getMessage());
        }
    }

    /**
     * @param array<int, string> $candidates
     * @param array<int, string> $selected
     */
    private function render(string $entity, array $candidates, array $selected, ?string $error): Response
    {
        return new Response($this->twig->render('@XplayaCore/admin/schema/entity_layout_search.html.twig', [
            'meta' => $this->entities->get($entity),
            'candidates' => $candidates,
            'selected' => $selected,
            'error' => $error,
        ]));
    }
}
