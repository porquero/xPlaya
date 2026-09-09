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
 * POST /admin/schema/entities/{entity}/relations/{relation}/delete -
 * borrado lógico de una relación
 * (SchemaSynchronizer::deleteRelation(), regla 9). {entity} es la página
 * desde la que se pidió el borrado - puede ser el lado "muchos" o el lado
 * "uno", da lo mismo: se resuelve {relation} contra el EntityMeta de
 * {entity} para encontrar la entidad del otro lado antes de llamar a
 * deleteRelation(), que ya acepta el par en cualquier orden.
 *
 * El campo FK que la relación había provisionado NO se toca
 * (decisión de Cristian) - sigue existiendo como campo normal en la
 * entidad "muchos", visible y editable/borrable por su cuenta desde ahí.
 */
#[AsController]
final class SchemaDeleteRelationController
{
    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/relations/{relation}/delete', name: 'xplaya_admin_schema_relation_delete', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, string $relation, Request $request): Response
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_relation_delete', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $relationDefinition = $this->entities->get($entity)->relation($relation);
        if ($relationDefinition === null) {
            throw new NotFoundHttpException(sprintf('Unknown relation "%s" on "%s".', $relation, $entity));
        }

        try {
            $this->synchronizer->deleteRelation($entity, $relationDefinition->targetEntity);
            $request->getSession()->getFlashBag()->add('success', sprintf('Relación "%s" borrada.', $relation));
        } catch (\LogicException $e) {
            $request->getSession()->getFlashBag()->add('error', $e->getMessage());
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_schema_entity_detail', ['entity' => $entity]));
    }
}
