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
use Xplaya\Core\Security\UserContextFactory;

/**
 * GET /entities/{type}/{id} - the human-facing twin of FindEntityController
 * (docs/12 section 4). Same non-distinction DataAccess itself makes: a row
 * that does not exist and one that exists but is out of this actor's reach
 * both 404 here, revealing nothing about which case it was (docs/03).
 */
#[AsController]
final class EntityDetailPageController
{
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
            'fields' => $meta->layout->detailFields,
            'row' => $row,
        ]));
    }
}
