<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Security\UserContextFactory;

/** DELETE /api/entities/{type}/{id} - soft delete, per docs/03/CLAUDE.md rule 9: never a real DELETE. */
#[AsController]
final class DeleteEntityController
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    #[Route(path: '/api/entities/{type}/{id}', name: 'xplaya_api_delete_entity', methods: ['DELETE'])]
    public function __invoke(string $type, string $id): Response
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        $this->dataAccess->delete($type, $id, $actor);

        return new JsonResponse(null, JsonResponse::HTTP_NO_CONTENT);
    }
}
