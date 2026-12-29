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
 * POST /entities/{type}/bulk-lock/{mode} - bulk action of the list: lock or
 * unlock every selected record. Same batch criterion as the other bulk
 * actions: each id goes through DataAccess::setLocked() on its own, and one
 * that is out of reach or gone counts as a failure without stopping the rest.
 * Needs administrator rights or the global `lockRecord` permission.
 */
#[AsController]
final class EntityBulkLockPageController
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

    #[Route(path: '/entities/{type}/bulk-lock/{mode}', name: 'xplaya_entity_bulk_lock', requirements: ['mode' => 'lock|unlock'], methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $type, string $mode, Request $request): RedirectResponse
    {
        if (!$this->entities->has($type)) {
            throw new NotFoundHttpException(sprintf('Unknown entity "%s".', $type));
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_entity_bulk_lock', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $redirectParams = ['type' => $type];
        $limit = $request->request->get('limit');
        if ($limit !== null && $limit !== '') {
            $redirectParams['limit'] = $limit;
        }
        $offset = $request->request->get('offset');
        if ($offset !== null && $offset !== '') {
            $redirectParams['offset'] = $offset;
        }
        $search = trim((string) $request->request->get('q', ''));
        if ($search !== '') {
            $redirectParams['q'] = $search;
        }

        /** @var array<int, string> $ids */
        $ids = array_values(array_filter(array_map(
            static fn (mixed $id): string => trim((string) $id),
            $request->request->all('ids'),
        ), static fn (string $id): bool => $id !== ''));

        $flash = $request->getSession()->getFlashBag();
        if ($ids === []) {
            $flash->add('error', 'No se seleccionó ningún registro.');

            return new RedirectResponse($this->router->generate('xplaya_entity_list', $redirectParams));
        }

        $this->lockAccess->assertCanLock();
        $actor = $this->userContexts->fromToken($this->tokenStorage->getToken());
        $lock = $mode === 'lock';

        $done = 0;
        $failed = 0;
        foreach ($ids as $id) {
            try {
                $this->dataAccess->setLocked($type, $id, $lock, $actor);
                ++$done;
            } catch (AccessException) {
                ++$failed;
            }
        }

        if ($done > 0) {
            $flash->add('success', sprintf(
                '%d registro%s %s.',
                $done,
                $done === 1 ? '' : 's',
                $lock ? ($done === 1 ? 'bloqueado' : 'bloqueados') : ($done === 1 ? 'desbloqueado' : 'desbloqueados'),
            ));
        }
        if ($failed > 0) {
            $flash->add('error', sprintf(
                '%d registro%s no se pudo%s %s (sin permiso de edición o ya no existe%s).',
                $failed,
                $failed === 1 ? '' : 's',
                $failed === 1 ? '' : 'n',
                $lock ? 'bloquear' : 'desbloquear',
                $failed === 1 ? '' : 'n',
            ));
        }

        return new RedirectResponse($this->router->generate('xplaya_entity_list', $redirectParams));
    }
}
