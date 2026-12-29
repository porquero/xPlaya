<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\ActivityLog;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Security\UserContextFactory;

/**
 * POST /entities/{type}/{id}/comments/{commentId}/delete - borra un comentario
 * propio. Solo su autor puede hacerlo; el borrado es lógico.
 */
#[AsController]
final class EntityCommentDeleteController
{
    public function __construct(
        private readonly EntityMetaProviderInterface $entities,
        private readonly ActivityLog $activityLog,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/entities/{type}/{id}/comments/{commentId}/delete', name: 'xplaya_entity_comment_delete', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $type, string $id, string $commentId, Request $request): RedirectResponse
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_entity_comment_delete', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        $deleted = $this->activityLog->deleteOwnComment($type, $id, $commentId, $actor);

        $request->getSession()->getFlashBag()->add(
            $deleted ? 'success' : 'error',
            $deleted ? 'Comentario eliminado.' : 'No puedes eliminar ese comentario.',
        );

        return new RedirectResponse($this->router->generate($this->entities->get($type)->editableByDefault ? 'xplaya_entity_edit' : 'xplaya_entity_detail', ['type' => $type, 'id' => $id]));
    }
}
