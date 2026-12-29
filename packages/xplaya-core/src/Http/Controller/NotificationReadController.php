<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Contract\NotificationGatewayInterface;
use Xplaya\Core\Security\UserContextFactory;

/**
 * POST /notifications/read - marks the person's own notices as read: one
 * (`id`), or every unread one (`all=1`). With `open=1` it then goes to the
 * record the notice is about; whether the person may see that record is up to
 * the record's own permissions.
 */
#[AsController]
final class NotificationReadController
{
    public function __construct(
        private readonly NotificationGatewayInterface $notices,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/notifications/read', name: 'xplaya_notifications_read', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): RedirectResponse
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_notifications_read', (string) $request->request->get('_csrf_token')))) {
            throw new BadRequestHttpException('Token de seguridad inválido.');
        }

        $userId = $this->userContexts->fromToken($this->tokenStorage->getToken())->userId;
        $id = (string) $request->request->get('id', '');
        $this->notices->markRead($userId, $request->request->get('all') === '1' ? null : ($id === '' ? [] : [$id]));

        $entity = (string) $request->request->get('entity', '');
        $record = (string) $request->request->get('record', '');
        if ($request->request->get('open') === '1' && $entity !== '' && $record !== '') {
            return new RedirectResponse($this->router->generate('xplaya_entity_detail', ['type' => $entity, 'id' => $record]));
        }

        return new RedirectResponse($this->router->generate('xplaya_notifications'));
    }
}
