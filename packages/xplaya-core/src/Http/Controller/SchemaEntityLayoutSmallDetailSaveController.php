<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Csrf\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * POST /admin/schema/entities/{entity}/layout/small-detail - copia
 * deliberada de SchemaEntityLayoutDetailSaveController, apuntando a
 * SchemaSynchronizer::setSmallDetailLayout() en vez de setDetailLayout().
 */
#[AsController]
final class SchemaEntityLayoutSmallDetailSaveController
{
    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/layout/small-detail', name: 'xplaya_admin_schema_entity_layout_small_detail_save', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $entity, Request $request): JsonResponse
    {
        if (!$this->entities->has($entity)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $entity));
        }

        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload) || !isset($payload['rows']) || !is_array($payload['rows'])) {
            return new JsonResponse(['error' => 'Payload inválido.'], 400);
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_entity_layout_small_detail', (string) ($payload['_csrf_token'] ?? '')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        try {
            $this->synchronizer->setSmallDetailLayout($entity, $payload['rows']);
        } catch (\LogicException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 422);
        }

        return new JsonResponse(['ok' => true]);
    }
}
