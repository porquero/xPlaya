<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Csrf\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Security\UserContextFactory;

/**
 * POST /entities/{type}/{id}/relations/{relationName}/detach - the
 * "Quitar" button per row of a related-records table, the natural
 * complement of EntityRelationAttachController - same two relation shapes,
 * same dispatch. For a HasMany relation with no junction table, nulls the
 * FK field a single target record's own edit form would otherwise show as
 * empty (the FK column is always nullable, Admin\SchemaSynchronizer::
 * createRelation() -> provisionField() always creates it that way, so this
 * can never fail on a NOT NULL constraint). For an admin-declared
 * ManyToMany relation (B004, RelationDefinition::$isManaged), soft-deletes
 * the pair's row in the dedicated junction table via
 * DataAccess::detachManyToMany() instead.
 *
 * $id (the source record) is read-checked first for the same reason
 * EntityRelationAttachController does.
 */
#[AsController]
final class EntityRelationDetachController
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/entities/{type}/{id}/relations/{relationName}/detach', name: 'xplaya_entity_relation_detach', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(string $type, string $id, string $relationName, Request $request): RedirectResponse
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_entity_relation_detach', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        $meta = $this->entities->get($type);
        $back = new RedirectResponse($this->router->generate('xplaya_entity_detail', ['type' => $type, 'id' => $id]));

        $relation = $meta->relation($relationName);
        $isForeignKeyHasMany = $relation !== null && $relation->type === RelationType::HasMany && $relation->viaTable === null;
        $isManagedManyToMany = $relation !== null && $relation->type === RelationType::ManyToMany && $relation->viaTable !== null && $relation->isManaged;

        if (!$isForeignKeyHasMany && !$isManagedManyToMany) {
            throw new NotFoundHttpException(sprintf('"%s" has no detachable relation "%s".', $type, $relationName));
        }

        if ($this->dataAccess->find($type, $id, $actor) === null) {
            $request->getSession()->getFlashBag()->add('error', sprintf('%s#%s no encontrado.', $type, $id));

            return $back;
        }

        $targetId = (string) $request->request->get('targetId', '');
        if ($targetId === '') {
            $request->getSession()->getFlashBag()->add('error', 'No se indicó qué registro quitar.');

            return $back;
        }

        try {
            if ($isManagedManyToMany) {
                $this->dataAccess->detachManyToMany($type, $id, $relationName, $targetId, $actor);
            } else {
                $fkField = $this->reciprocalFkField($this->entities->get($relation->targetEntity), $type);
                $this->dataAccess->update($relation->targetEntity, $targetId, [$fkField => null], $actor);
            }
            $request->getSession()->getFlashBag()->add('success', 'Relación quitada.');
        } catch (AccessException $e) {
            $request->getSession()->getFlashBag()->add('error', $e->getMessage());
        }

        return $back;
    }

    /** Same as EntityRelationAttachController::reciprocalFkField() - see there for why it stays a small duplicated helper. */
    private function reciprocalFkField(EntityMeta $targetMeta, string $sourceEntityType): string
    {
        foreach ($targetMeta->relations as $candidate) {
            if ($candidate->type === RelationType::BelongsTo && $candidate->targetEntity === $sourceEntityType) {
                return $candidate->name . 'Id';
            }
        }

        throw new \LogicException(sprintf(
            '"%s" has no BelongsTo relation pointing back at "%s".',
            $targetMeta->name,
            $sourceEntityType,
        ));
    }
}
