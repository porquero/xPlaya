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
 * POST /admin/schema/entities/{entity}/layout/detail - lo que dispara el
 * botón "Guardar" de entity_layout_detail.html.twig al leer el estado de
 * GridStack (grid.save()). JSON en vez de form+redirect, mismo motivo que
 * MenuAdminReorderController: perder el estado del editor visual en cada
 * guardado no tendría sentido.
 *
 * Toda la validación real (anchos, nombres de campo conocidos, suma por
 * fila) vive en SchemaSynchronizer::setDetailLayout() - este controlador
 * solo decodifica el payload y traduce su LogicException a un 422.
 */
#[AsController]
final class SchemaEntityLayoutDetailSaveController
{
    public function __construct(
        private readonly SchemaSynchronizer $synchronizer,
        private readonly EntityMetaProviderInterface $entities,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/schema/entities/{entity}/layout/detail', name: 'xplaya_admin_schema_entity_layout_detail_save', methods: ['POST'])]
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

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_schema_entity_layout_detail', (string) ($payload['_csrf_token'] ?? '')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        try {
            $this->synchronizer->setDetailLayout($entity, $payload['rows']);
        } catch (\LogicException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 422);
        }

        return new JsonResponse(['ok' => true]);
    }
}
