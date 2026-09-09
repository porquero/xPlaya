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
 * POST /admin/schema/entities/{entity}/delete - borrado lógico
 * de una entidad creada por el Entity Manager
 * (SchemaSynchronizer::deleteEntity(), CLAUDE.md regla 9). Rechaza de
 * entrada una entidad de EntityRegistry (Account, Contact, Task, User,
 * Team, Role) con el mismo mensaje que deleteEntity() ya tira, mostrado
 * como flash en vez de un 500 - esa entidad sigue estando en su página de
 * detalle después de esto (nunca se borró nada), así que ahí vuelve el
 * usuario.
 *
 * Sin cascada a propósito: una relación que todavía apunte a
 * esta entidad queda huérfana, no se toca. El botón que llama a esto ni
 * siquiera se muestra en la plantilla para una entidad de código -
 * SchemaEntityDetailPageController pasa `deletable` para eso - pero el
 * rechazo de acá es lo que protege de verdad, no la plantilla.
 */
#[AsController]
final class SchemaDeleteEntityController
{
    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/delete', name: 'xplaya_admin_schema_entity_delete', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, Request $request): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_entity_delete', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        try {
            $this->synchronizer->deleteEntity($entity);
        } catch (\LogicException $e) {
            $request->getSession()->getFlashBag()->add('error', $e->getMessage());

            return new RedirectResponse($this->router->generate('xplaya_admin_schema_entity_detail', ['entity' => $entity]));
        }

        $request->getSession()->getFlashBag()->add('success', sprintf('"%s" borrada.', $entity));

        return new RedirectResponse($this->router->generate('xplaya_admin_schema_list'));
    }
}
