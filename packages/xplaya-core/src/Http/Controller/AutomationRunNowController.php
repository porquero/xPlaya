<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Xplaya\Core\Access\Automation\ScheduledRuleRunner;

/**
 * POST /admin/automations/{id}/run-now - runs a scheduled rule right away,
 * whatever its timetable says, and reports what it did.
 */
#[AsController]
final class AutomationRunNowController
{
    public function __construct(
        private readonly ScheduledRuleRunner $runner,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/automations/{id}/run-now', name: 'xplaya_admin_automation_run_now', methods: ['POST'])]
    #[IsGranted('xplaya.automationManage')]
    public function __invoke(string $id, Request $request): Response
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_automation_run_now', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        try {
            $report = $this->runner->runNow($id, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        $request->getSession()->getFlashBag()->add($report['failed'] > 0 ? 'error' : 'success', sprintf(
            '%d registros revisados: %d ejecutados, %d omitidos, %d con error.%s',
            $report['scanned'],
            $report['done'],
            $report['skipped'],
            $report['failed'],
            $report['truncated'] ? ' Se cortó en el máximo de registros por ejecución.' : '',
        ));

        return new RedirectResponse($this->router->generate('xplaya_admin_automations'));
    }
}
