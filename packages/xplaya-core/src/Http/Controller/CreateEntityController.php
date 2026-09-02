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
use Xplaya\Core\Security\UserContextFactory;

/**
 * POST /api/entities/{type}. The request body is passed to
 * DataAccess::create() exactly as decoded - logical (camelCase) field
 * names in, same names the payload was built from. Field-level rejection
 * (an unknown, System or Internal field, or one this actor cannot edit)
 * is FieldNotAllowedException, mapped by ApiExceptionListener - the
 * controller does not pre-validate the shape of the body at all.
 */
#[AsController]
final class CreateEntityController
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    #[Route(path: '/api/entities/{type}', name: 'xplaya_api_create_entity', methods: ['POST'])]
    public function __invoke(string $type, Request $request): JsonResponse
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        $data = $request->toArray();

        $id = $this->dataAccess->create($type, $data, $actor);

        return new JsonResponse(
            ['id' => $id],
            JsonResponse::HTTP_CREATED,
            ['Location' => sprintf('/api/entities/%s/%s', $type, $id)],
        );
    }
}
