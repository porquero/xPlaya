<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET /entities/{type}/picker?q=... - the JSON search this actor's own
 * relation pickers call (docs/21): a modal to choose one record for a
 * BelongsTo field, or several for a HasMany table. One endpoint for both,
 * since a "pick a record of {type}" search is the same operation either
 * way - what differs is only what the client does with the id afterwards.
 *
 * Thin wrapper over DataAccess::searchLabel() - same ACL as every other
 * read here (docs/03), nothing new. {id, label} pairs only: the label
 * field is resolved server-side (Layout::listFields[0], same convention
 * searchLabel() itself uses) so the client never has to know an entity's
 * shape.
 *
 * Priority 10, same reason as EntityCreatePageController's /new and
 * SchemaCreateEntityPageController's /entities/new: without it, "picker"
 * would compete with EntityDetailPageController's {id} for this path
 * segment.
 */
#[AsController]
final class EntityPickerSearchController
{
    private const LIMIT = 20;

    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    #[Route(path: '/entities/{type}/picker', name: 'xplaya_entity_picker_search', methods: ['GET'], priority: 10)]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(string $type, Request $request): JsonResponse
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        $meta = $this->entities->get($type);
        $labelField = $meta->layout->listFields[0] ?? null;
        $term = (string) $request->query->get('q', '');

        // docs/25: el modal de "Seleccionar registros relacionados" pasa su
        // propio tipo/id (la entidad desde la que se abrió) para que la
        // búsqueda no vuelva a ofrecer lo que la tabla de arriba ya lista.
        // Ausentes en el picker de selección única (BelongsTo) - ahí no
        // aplica, cualquier registro del tipo destino es una opción válida.
        $excludeType = $request->query->get('excludeRelatedToType');
        $excludeId = $request->query->get('excludeRelatedToId');

        // docs/26: el switch "Solo disponibles" del mismo modal, activado
        // por defecto - más estricto que lo de arriba, deja afuera CUALQUIER
        // fila ya asignada a otro registro de la misma relación, no solo la
        // que apunta a este.
        $onlyUnassigned = $request->query->getBoolean('onlyUnassigned', false);

        try {
            $result = $this->dataAccess->searchLabel(
                $type,
                $term,
                $actor,
                self::LIMIT,
                is_string($excludeType) && $excludeType !== '' ? $excludeType : null,
                is_string($excludeId) && $excludeId !== '' ? $excludeId : null,
                $onlyUnassigned,
            );
        } catch (AccessException) {
            // No read access to $type at all - an empty result, not an
            // error: the modal that called this already knows it is
            // searching $type, so this tells it nothing it did not know.
            return new JsonResponse(['data' => [], 'total' => 0]);
        }

        $data = array_map(
            static fn (array $row): array => [
                'id' => (string) $row['id'],
                'label' => $labelField !== null && isset($row[$labelField]) ? (string) $row[$labelField] : (string) $row['id'],
            ],
            $result->rows,
        );

        return new JsonResponse(['data' => $data, 'total' => $result->total]);
    }
}
