<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Security\UserContextFactory;

/**
 * PATCH /api/entities/{type}/{id}. DataAccess::update() throws
 * AccessDeniedException identically whether the row does not exist or
 * exists outside the actor's reach (docs/03) - this controller does not
 * attempt to tell those apart either, and ApiExceptionListener maps both
 * to the same 403 documented in docs/12 section 4.
 */
#[AsController]
final class UpdateEntityController
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    #[Route(path: '/api/entities/{type}/{id}', name: 'xplaya_api_update_entity', methods: ['PATCH'])]
    public function __invoke(string $type, string $id, Request $request): Response
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        $changes = $request->toArray();

        $this->dataAccess->update($type, $id, $changes, $actor);

        return new JsonResponse(null, JsonResponse::HTTP_NO_CONTENT);
    }
}
