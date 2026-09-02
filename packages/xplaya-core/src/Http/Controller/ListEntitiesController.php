<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET /api/entities/{type} - one controller, every registered entity
 * (docs/12 section 4). {type} is resolved against EntityMetaProviderInterface
 * before anything else runs, so an unknown entity 404s before DataAccess is
 * ever touched.
 *
 * Filters and sort are deliberately NOT implemented here - docs/12 section 6
 * flags a generic querystring filter language as its own non-trivial design,
 * not something to improvise inline. limit/offset are simple enough to be
 * safe to wire now; QueryCriteria already has both.
 */
#[AsController]
final class ListEntitiesController
{
    private const MAX_LIMIT = 200;

    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    #[Route(path: '/api/entities/{type}', name: 'xplaya_api_list_entities', methods: ['GET'])]
    public function __invoke(string $type, Request $request): JsonResponse
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        $limit = min(self::MAX_LIMIT, max(1, $request->query->getInt('limit', 50)));
        $offset = max(0, $request->query->getInt('offset', 0));

        $result = $this->dataAccess->list($type, new QueryCriteria(limit: $limit, offset: $offset), $actor);

        return new JsonResponse(['data' => $result->rows, 'total' => $result->total]);
    }
}
