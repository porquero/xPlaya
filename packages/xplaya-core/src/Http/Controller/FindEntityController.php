<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET /api/entities/{type}/{id}. find() returning null and the entity type
 * not existing are both a 404 - deliberately not distinguished from one
 * another, on the same logic DataAccess itself already applies to a row
 * that does not exist vs. one that is simply out of the actor's reach
 * (docs/12 section 4): a 404 here reveals nothing about which case it was.
 */
#[AsController]
final class FindEntityController
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    #[Route(path: '/api/entities/{type}/{id}', name: 'xplaya_api_find_entity', methods: ['GET'])]
    public function __invoke(string $type, string $id): JsonResponse
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        $row = $this->dataAccess->find($type, $id, $actor);
        if ($row === null) {
            throw new NotFoundHttpException(sprintf('%s#%s not found.', $type, $id));
        }

        return new JsonResponse($row);
    }
}
