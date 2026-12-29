<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Admin\HelpAdministrator;
use Xplaya\Core\Http\HelpAccess;

/** GET /admin/help - the help entries with where each came from. Editing goes through HelpFormPageController. */
#[AsController]
final class HelpListPageController
{
    public function __construct(
        private readonly HelpAdministrator $help,
        private readonly HelpAccess $access,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/admin/help', name: 'xplaya_admin_help', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(): Response
    {
        $this->access->assertCanManage();

        return new Response($this->twig->render('@XplayaCore/admin/help/list.html.twig', [
            'entries' => $this->help->all(),
        ]));
    }
}
