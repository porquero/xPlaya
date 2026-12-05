<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Security\Human\XplayaUser;

/**
 * The welcome page behind login - deliberately empty of business
 * data. Reads the display name directly off the concrete XplayaUser rather
 * than through DataAccess, on purpose: this stays inside the "just login"
 * scope; the first real screen that goes through UserContext -> DataAccess
 * -> Twig end to end is a separate, later piece of work.
 */
#[AsController]
final class DashboardController
{
    public function __construct(
        private readonly Environment $twig,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    #[Route(path: '/', name: 'xplaya_dashboard', methods: ['GET'], defaults: ['_help_context' => 'Dashboard.home'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(): Response
    {
        $user = $this->tokenStorage->getToken()?->getUser();

        return new Response($this->twig->render('@XplayaCore/dashboard/index.html.twig', [
            'name' => $user instanceof XplayaUser ? $user->getName() : null,
        ]));
    }
}
