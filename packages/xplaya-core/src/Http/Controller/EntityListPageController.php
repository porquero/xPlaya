<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET /entities/{type} - the human-facing twin of ListEntitiesController,
 * rendered as an HTML table instead of JSON. Same
 * entity-agnostic shape: one controller, every registered entity, {type}
 * checked against EntityMetaProviderInterface before DataAccess is ever
 * touched.
 *
 * Rows that this actor cannot reach are already gone by the time they get
 * here - DataAccess::list() drops them, it never returns a row with fields
 * masked out for display; the table only ever shows what came back.
 */
#[AsController]
final class EntityListPageController
{
    private const MAX_LIMIT = 200;
    private const DEFAULT_LIMIT = 25;

    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/entities/{type}', name: 'xplaya_entity_list', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(string $type, Request $request): Response
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        $meta = $this->entities->get($type);
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        $limit = min(self::MAX_LIMIT, max(1, $request->query->getInt('limit', self::DEFAULT_LIMIT)));
        $offset = max(0, $request->query->getInt('offset', 0));

        // Cuadro de busqueda (debajo del page-title en list.html.twig): 'q'
        // ausente o en blanco es "sin busqueda", nunca "buscar la cadena
        // vacia" - trim() para que un espacio suelto tampoco cuente como
        // termino real.
        $search = trim((string) $request->query->get('q', ''));
        $search = $search === '' ? null : $search;

        $result = $this->dataAccess->list($type, new QueryCriteria(limit: $limit, offset: $offset, search: $search), $actor);

        return new Response($this->twig->render('@XplayaCore/entity/list.html.twig', [
            'type' => $type,
            'columns' => $meta->layout->listFields,
            'rows' => $result->rows,
            'total' => $result->total,
            'limit' => $limit,
            'offset' => $offset,
            'search' => $search,
            // B003: "Nuevo"/"Editar" ya no se muestran siempre - antes el
            // actor recien se enteraba de que no tenia el permiso al
            // enviar. canCreate es preciso (entidad completa, sin fila de
            // por medio, igual que creatableFieldNames()); canEditAny es
            // a proposito solo a nivel de entidad, no fila por fila - ver
            // el docblock de DataAccessInterface::canEditAny().
            'canCreate' => $this->dataAccess->creatableFieldNames($type, $actor) !== [],
            'canEditAny' => $this->dataAccess->canEditAny($type, $actor),
        ]));
    }
}
