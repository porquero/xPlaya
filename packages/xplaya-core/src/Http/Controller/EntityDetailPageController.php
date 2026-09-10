<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET /entities/{type}/{id} - the human-facing twin of FindEntityController.
 * Same non-distinction DataAccess itself makes: a row
 * that does not exist and one that exists but is out of this actor's reach
 * both 404 here, revealing nothing about which case it was.
 *
 * Also gathers the "related records" table for every
 * HasMany relation with no junction table - a relation kind whose own
 * picker/panel is left for later.
 */
#[AsController]
final class EntityDetailPageController
{
    private const RELATED_LIMIT = 50;

    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/entities/{type}/{id}', name: 'xplaya_entity_detail', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(string $type, string $id): Response
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        $meta = $this->entities->get($type);
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        $row = $this->dataAccess->find($type, $id, $actor);
        if ($row === null) {
            throw new NotFoundHttpException(sprintf('%s#%s not found.', $type, $id));
        }

        return new Response($this->twig->render('@XplayaCore/entity/detail.html.twig', [
            'type' => $type,
            'id' => $id,
            'layoutRows' => $meta->detailLayout->rows,
            'row' => $row,
            'relatedSections' => $this->relatedSections($meta, $type, $id, $actor),
        ]));
    }

    /**
     * One entry per HasMany relation with no junction table - the only
     * kind this round's attach/detach controllers know
     * how to write to (ManyToMany stays out). A relation
     * this actor cannot read at all (no access to the target entity) is
     * silently omitted rather than shown empty or erroring the whole page -
     * same "reveal nothing extra" instinct as find()'s 404 above.
     *
     * @return array<int, array{name: string, targetEntity: string, rows: array<int, array{id: string, label: string}>, total: int}>
     */
    private function relatedSections(EntityMeta $meta, string $type, string $id, UserContext $actor): array
    {
        $sections = [];

        foreach ($meta->relations as $relation) {
            if ($relation->type !== RelationType::HasMany || $relation->viaTable !== null) {
                continue;
            }

            try {
                $result = $this->dataAccess->relate($type, $id, $relation->name, new QueryCriteria(limit: self::RELATED_LIMIT), $actor);
            } catch (AccessException) {
                // Incluye UnknownEntityException (subclase de AccessException) -
                // el lado destino de esta relación fue borrado
                // (SchemaSynchronizer::deleteEntity()) sin cascada a propósito.
                continue;
            } catch (\InvalidArgumentException) {
                // EntityMeta::columnFor() sobre el campo FK que la relación
                // necesita - lo tira cuando ese campo fue borrado directamente
                // (SchemaSynchronizer::deleteField()) sin borrar la
                // relación en sí, la misma decisión "sin cascada". Omitir la
                // sección en vez de romper toda la página, mismo criterio que
                // el caso de arriba.
                continue;
            }

            $targetMeta = $this->entities->get($relation->targetEntity);
            $labelField = $targetMeta->layout->listFields[0] ?? null;

            $rows = array_map(
                static fn (array $targetRow): array => [
                    'id' => (string) $targetRow['id'],
                    'label' => $labelField !== null && isset($targetRow[$labelField]) ? (string) $targetRow[$labelField] : (string) $targetRow['id'],
                ],
                $result->rows,
            );

            $sections[] = [
                'name' => $relation->name,
                'targetEntity' => $relation->targetEntity,
                'rows' => $rows,
                'total' => $result->total,
            ];
        }

        return $sections;
    }
}
