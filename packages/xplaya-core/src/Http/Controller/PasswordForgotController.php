<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;
use Xplaya\Core\Access\Password\PasswordRecovery;
use Xplaya\Core\Http\Labels;

/** "Forgot my password": asks for the address and answers the same for any. */
#[AsController]
final class PasswordForgotController
{
    public function __construct(
        private readonly PasswordRecovery $recovery,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $urls,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly Labels $labels,
        private readonly string $appUrl = '',
    ) {
    }

    #[Route(path: '/password/forgot', name: 'xplaya_password_forgot', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        $sent = false;
        if ($request->isMethod('POST')
            && $this->csrf->isTokenValid(new CsrfToken('password_forgot', (string) $request->request->get('_csrf_token')))
        ) {
            $sent = true;
            try {
                $this->recovery->request(
                    (string) $request->request->get('email'),
                    $this->linkFor(...),
                    $this->labels->resolve('Ui.recuperarContrasenaAsunto', 'Cambia tu contraseña'),
                    $this->labels->resolve('Ui.recuperarContrasenaTexto', 'Para elegir una contraseña nueva abre este enlace. Vale por una hora. Si no lo pediste, ignora este correo.'),
                );
            } catch (\RuntimeException) {
                // The answer is the same, so a mail failure does not reveal which addresses exist.
            }
        }

        return new Response($this->twig->render('@XplayaCore/security/password_forgot.html.twig', ['sent' => $sent]));
    }

    /** The configured address first: the Host header of a request can be forged. */
    private function linkFor(string $token): string
    {
        $path = $this->urls->generate('xplaya_password_reset', ['token' => $token]);

        return $this->appUrl !== ''
            ? rtrim($this->appUrl, '/') . $path
            : $this->urls->generate('xplaya_password_reset', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
