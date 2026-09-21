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
 * POST /entities/{type}/{id}/relations/{relationName}/attach - the
 * "Seleccionar registros relacionados" button on a related-records table.
 * Two relation shapes reach here: a HasMany relation with no junction table
 * (what createRelation() always produces - "attaching" is really just
 * editing the target record's own FK field, exactly what an admin filling
 * that field by hand on the target's own edit form would do), and, since
 * B004, an admin-declared ManyToMany relation with a dedicated junction
 * table (RelationDefinition::$isManaged - see its docblock for why a
 * hardcoded ManyToMany like Task.teams or User.roles never reaches this
 * path). The two dispatch to different DataAccess methods - update() for
 * the first, attachManyToMany() for the second - under different
 * permission models (Action::Edit on the target for the FK case;
 * Action::Edit on the SOURCE plus Action::Read on the target for the
 * junction case, Q2's approved model).
 *
 * Each selected id is a separate DataAccess call - attaching a record you
 * cannot edit/read fails for that one id and leaves the others alone,
 * reported back as a flash message rather than aborting the whole batch
 * (create/update is already treated per-record everywhere else; there is
 * no transaction spanning multiple different records anywhere else in
 * this engine either).
 */
#[AsController]
final class EntityRelationAttachController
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

    #[Route(path: '/entities/{type}/{id}/relations/{relationName}/attach', name: 'xplaya_entity_relation_attach', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(string $type, string $id, string $relationName, Request $request): RedirectResponse
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_entity_relation_attach', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        $meta = $this->entities->get($type);
        $back = new RedirectResponse($this->router->generate('xplaya_entity_detail', ['type' => $type, 'id' => $id]));

        $relation = $meta->relation($relationName);
        $isForeignKeyHasMany = $relation !== null && $relation->type === RelationType::HasMany && $relation->viaTable === null;
        $isManagedManyToMany = $relation !== null && $relation->type === RelationType::ManyToMany && $relation->viaTable !== null && $relation->isManaged;

        if (!$isForeignKeyHasMany && !$isManagedManyToMany) {
            throw new NotFoundHttpException(sprintf('"%s" has no attachable relation "%s".', $type, $relationName));
        }

        // Reading the source record is required before writing anything
        // through it - same reasoning as DataAccess::relate() itself:
        // otherwise this endpoint becomes a way to confirm a
        // record exists and probe what relation names it declares.
        if ($this->dataAccess->find($type, $id, $actor) === null) {
            $request->getSession()->getFlashBag()->add('error', sprintf('%s#%s no encontrado.', $type, $id));

            return $back;
        }

        // Solo hace falta para el caso FK - resolveManyToManyRelation()
        // (adentro de attachManyToMany()) no necesita, ni podría resolver,
        // un BelongsTo recíproco: una relación ManyToMany no tiene ese lado.
        $fkField = $isForeignKeyHasMany ? $this->reciprocalFkField($this->entities->get($relation->targetEntity), $type) : null;

        $ids = array_values(array_unique(array_map('strval', $request->request->all('ids'))));
        $attached = 0;
        $failed = 0;

        foreach ($ids as $targetId) {
            try {
                if ($isManagedManyToMany) {
                    $this->dataAccess->attachManyToMany($type, $id, $relationName, $targetId, $actor);
                } else {
                    $this->dataAccess->update($relation->targetEntity, $targetId, [$fkField => $id], $actor);
                }
                $attached++;
            } catch (AccessException) {
                $failed++;
            }
        }

        if ($attached > 0) {
            $request->getSession()->getFlashBag()->add('success', sprintf('%d registro(s) relacionado(s).', $attached));
        }
        if ($failed > 0) {
            $request->getSession()->getFlashBag()->add('error', sprintf('%d registro(s) no se pudieron relacionar (sin permiso de edición).', $failed));
        }
        if ($ids === []) {
            $request->getSession()->getFlashBag()->add('error', 'No se seleccionó ningún registro.');
        }

        return $back;
    }

    /**
     * The logical FK field name on $targetMeta for its BelongsTo relation
     * pointing back at $sourceEntityType - mirrors
     * DataAccess::fkColumnFor() but returns the LOGICAL name (update()'s
     * payload is logical-name-keyed; RowMapper does the column translation
     * internally), so there is no need to go through EntityMeta::columnFor()
     * here at all.
     */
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
