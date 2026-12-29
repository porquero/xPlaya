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
use Xplaya\Core\Http\RecordLockAccess;
use Xplaya\Core\Security\UserContextFactory;

/**
 * POST /entities/{type}/{id}/lock/{mode} - lets an administrator lock or unlock
 * one record by hand, with the same effect as the automation actions: the
 * record stops accepting edits and deletes until it is unlocked.
 *
 * Needs administrator rights or the global `lockRecord` permission, so it can
 * be given to a role without making it an administrator;
 * DataAccess::setLocked() still requires the actor to be allowed to edit that
 * very row.
 */
#[AsController]
final class EntityLockController
{
    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly EntityMetaProviderInterface $entities,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly RecordLockAccess $lockAccess,
    ) {
    }

    #[Route(path: '/entities/{type}/{id}/lock/{mode}', name: 'xplaya_entity_lock', requirements: ['mode' => 'lock|unlock'], methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $type, string $id, string $mode, Request $request): RedirectResponse
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_entity_lock', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $this->lockAccess->assertCanLock();
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        $lock = $mode === 'lock';

        try {
            $this->dataAccess->setLocked($type, $id, $lock, $actor);
            $request->getSession()->getFlashBag()->add('success', $lock ? 'Registro bloqueado.' : 'Registro desbloqueado.');
        } catch (AccessException $e) {
            $request->getSession()->getFlashBag()->add('error', $e->getMessage());
        }

        return new RedirectResponse($this->router->generate('xplaya_entity_detail', ['type' => $type, 'id' => $id]));
    }
}
