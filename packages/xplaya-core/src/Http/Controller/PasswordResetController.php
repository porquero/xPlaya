<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;
use Xplaya\Core\Access\Password\PasswordRecovery;

/** The page behind a recovery link: set the new password. */
#[AsController]
final class PasswordResetController
{
    public function __construct(
        private readonly PasswordRecovery $recovery,
        private readonly Environment $twig,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {
    }

    #[Route(path: '/password/reset/{token}', name: 'xplaya_password_reset', methods: ['GET', 'POST'], requirements: ['token' => '[a-f0-9]{64}'])]
    public function __invoke(string $token, Request $request): Response
    {
        $state = $this->recovery->isValid($token) ? 'form' : 'expired';
        $error = null;

        if ($state === 'form' && $request->isMethod('POST')
            && $this->csrf->isTokenValid(new CsrfToken('password_reset', (string) $request->request->get('_csrf_token')))
        ) {
            $password = (string) $request->request->get('password');
            if ($password !== (string) $request->request->get('confirmation')) {
                $error = 'mismatch';
            } else {
                $result = $this->recovery->reset($token, $password);
                if ($result === 'password_length') {
                    $error = 'length';
                } else {
                    $state = $result;
                }
            }
        }

        $response = new Response($this->twig->render('@XplayaCore/security/password_reset.html.twig', [
            'state' => $state,
            'error' => $error,
        ]));
        // The address carries the token.
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
