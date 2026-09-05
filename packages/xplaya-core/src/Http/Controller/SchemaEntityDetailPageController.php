<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * GET /admin/schema/entities/{entity} - todos los campos de una entidad,
 * incluidos los que el CRUD de registros (docs/14) nunca muestra:
 * System (id, timestamps), Internal (User.passwordHash, User.isAdmin -
 * docs/17) y Deprecated (docs/10 §10, cambio de tipo - fuera de alcance
 * de esta ronda, pero ya pueden existir campos así en datos reales). Este
 * es precisamente el lugar donde eso debe ser visible: un administrador
 * necesita ver el esquema completo, no la vista recortada que ve
 * DataAccess al servir un registro.
 *
 * `managed` (SchemaSynchronizer::isManaged()) le dice a la plantilla si
 * "Agregar campo" va a funcionar - Account/Contact/Task/User/Team/Role son
 * EntityRegistry (código, docs/04), nunca tuvieron fila en
 * xplaya_entity_definition, así que SchemaSynchronizer los rechaza (docs/17
 * §5). Mejor avisarlo acá que dejar que se entere recién al enviar el
 * formulario de agregar campo.
 */
#[AsController]
final class SchemaEntityDetailPageController
{
    public function __construct(
        private readonly EntityMetaProviderInterface $entities,
        private readonly SchemaSynchronizer $synchronizer,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}', name: 'xplaya_admin_schema_entity_detail', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        return new Response($this->twig->render('@XplayaCore/admin/schema/entity_detail.html.twig', [
            'meta' => $this->entities->get($entity),
            'managed' => $this->synchronizer->isManaged($entity),
            'isCustomizable' => $this->synchronizer->isCustomizable($entity),
            'error' => null,
        ]));
    }
}
