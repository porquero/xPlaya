<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Admin\AutomationAdministrator;

/**
 * GET /admin/automations - the automation rules, grouped by entity, with the
 * switches to turn them on and off. Creating and editing go through
 * AutomationFormPageController; what they have done, through
 * AutomationRunsPageController.
 */
#[AsController]
final class AutomationListPageController
{
    public function __construct(
        private readonly AutomationAdministrator $automations,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/admin/automations', name: 'xplaya_admin_automations', methods: ['GET'])]
    #[IsGranted('xplaya.automationManage')]
    public function __invoke(): Response
    {
        return new Response($this->twig->render('@XplayaCore/admin/automations/list.html.twig', [
            'rules' => $this->automations->all(),
        ]));
    }
}
