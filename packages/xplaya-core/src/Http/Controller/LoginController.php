<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Twig\Environment;

/**
 * login_path and check_path are the SAME route on purpose (docs/13), but
 * the route itself must accept both GET and POST - restricting it to GET
 * makes the router itself throw MethodNotAllowedHttpException on POST,
 * before the `main` firewall's form_login authenticator ever runs
 * (RouterListener has a higher kernel.request priority than the security
 * firewall listener, so routing happens first). The real split between
 * "show the form" and "authenticate" is the authenticator's own
 * supports() check, which only matches POST - this controller only ever
 * actually executes for GET, but the route has to let POST through to it
 * for the firewall to get a chance to intercept first.
 */
#[AsController]
final class LoginController
{
    public function __construct(
        private readonly Environment $twig,
        private readonly AuthenticationUtils $authenticationUtils,
    ) {
    }

    #[Route(path: '/login', name: 'xplaya_login', methods: ['GET', 'POST'])]
    public function __invoke(): Response
    {
        return new Response($this->twig->render('@XplayaCore/security/login.html.twig', [
            'last_username' => $this->authenticationUtils->getLastUsername(),
            'error' => $this->authenticationUtils->getLastAuthenticationError(),
        ]));
    }
}
