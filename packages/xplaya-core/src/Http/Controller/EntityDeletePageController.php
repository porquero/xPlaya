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
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Security\UserContextFactory;

/**
 * POST /entities/{type}/{id}/delete - the human-facing twin of
 * DeleteEntityController. Soft delete only
 * (CLAUDE.md rule 9, DataAccess::delete() -> EntityGateway::softDelete()) -
 * there is no physical DELETE anywhere in this engine.
 *
 * No confirmation dialog in this first pass (out of scope for
 * this round); the button posts straight to this route. Failure (the
 * record moved out of reach between page load and click, or a role with
 * no delete permission at all) redirects back to the record with a flash
 * message rather than a raw 403/404, since there is no form here to
 * re-render with the error.
 */
#[AsController]
final class EntityDeletePageController
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/entities/{type}/{id}/delete', name: 'xplaya_entity_delete', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $type, string $id, Request $request): RedirectResponse
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_entity_delete', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());

        try {
            $this->dataAccess->delete($type, $id, $actor);
        } catch (AccessException $e) {
            $request->getSession()->getFlashBag()->add('error', $e->getMessage());

            return new RedirectResponse($this->router->generate('xplaya_entity_detail', ['type' => $type, 'id' => $id]));
        }

        $request->getSession()->getFlashBag()->add('success', sprintf('%s#%s eliminado.', $type, $id));

        // Eliminado desde el panel de registros relacionados de otro
        // registro: se vuelve a ese registro, no al listado del hijo.
        $backType = (string) $request->request->get('backType', '');
        $backId = (string) $request->request->get('backId', '');
        if ($backType !== '' && $backId !== '' && $this->entities->has($backType)) {
            return new RedirectResponse($this->router->generate('xplaya_entity_detail', ['type' => $backType, 'id' => $backId]));
        }

        return new RedirectResponse($this->router->generate('xplaya_entity_list', ['type' => $type]));
    }
}
