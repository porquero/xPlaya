<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;
use Xplaya\Core\Access\Contract\AutomationRunGatewayInterface;

/**
 * GET /admin/automations/runs - what the rules have done, newest first, with
 * the ones that failed one click away (?status=failed) and the retry button
 * on each failed eventual run.
 */
#[AsController]
final class AutomationRunsPageController
{
    private const STATUSES = ['running', 'done', 'failed'];

    public function __construct(
        private readonly AutomationRunGatewayInterface $runs,
        private readonly Environment $twig,
    ) {
    }

    #[Route(path: '/admin/automations/runs', name: 'xplaya_admin_automation_runs', methods: ['GET'])]
    #[IsGranted('xplaya.automationManage')]
    public function __invoke(Request $request): Response
    {
        $status = (string) $request->query->get('status', '');
        $status = in_array($status, self::STATUSES, true) ? $status : null;

        return new Response($this->twig->render('@XplayaCore/admin/automations/runs.html.twig', [
            'runs' => $this->runs->findRecent(100, $status),
            'status' => $status,
            'statuses' => self::STATUSES,
        ]));
    }
}
