<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\NotificationGatewayInterface;
use Xplaya\Core\Security\UserContextFactory;

/** GET /notifications - the signed-in person's own notices, unread first by default. */
#[AsController]
final class NotificationsPageController
{
    private const PAGE_SIZE = 25;

    public function __construct(
        private readonly NotificationGatewayInterface $notices,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/notifications', name: 'xplaya_notifications', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        $userId = $this->userContexts->fromToken($this->tokenStorage->getToken())->userId;
        $onlyUnread = $request->query->get('all') !== '1';
        $page = max(1, $request->query->getInt('page', 1));

        return new Response($this->twig->render('@XplayaCore/notifications/list.html.twig', [
            'rows' => $this->notices->forUser($userId, $onlyUnread, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE),
            'total' => $this->notices->countForUser($userId, $onlyUnread),
            'unread' => $this->notices->countForUser($userId, true),
            'onlyUnread' => $onlyUnread,
            'page' => $page,
            'pageSize' => self::PAGE_SIZE,
        ]));
    }
}
