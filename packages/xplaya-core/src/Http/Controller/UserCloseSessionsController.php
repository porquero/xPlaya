<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Contract\HumanUserGatewayInterface;
use Xplaya\Core\Http\Labels;

/**
 * POST /admin/users/{id}/close-sessions - an administrator ends every session of
 * one person, on all their devices. They have to log in again.
 */
#[AsController]
final class UserCloseSessionsController
{
    public function __construct(
        private readonly HumanUserGatewayInterface $users,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly Labels $labels,
    ) {
    }

    #[Route(path: '/admin/users/{id}/close-sessions', name: 'xplaya_user_close_sessions', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $id, Request $request): RedirectResponse
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_user_close_sessions', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        if (!$this->users->closeSessions($id)) {
            throw new NotFoundHttpException('No such user.');
        }

        $request->getSession()->getFlashBag()->add('success', $this->labels->resolve('Ui.sesionesCerradas', 'Sesiones cerradas. La persona tendrá que iniciar sesión otra vez.'));

        return new RedirectResponse($this->router->generate('xplaya_entity_detail', ['type' => 'User', 'id' => $id]));
    }
}
