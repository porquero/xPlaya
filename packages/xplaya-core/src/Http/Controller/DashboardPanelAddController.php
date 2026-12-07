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
use Xplaya\Core\Access\Dashboard\DashboardPanel;
use Xplaya\Core\Access\Dashboard\InvalidReportingConfigException;
use Xplaya\Core\Admin\DashboardAdministrator;

/**
 * POST /admin/dashboards/{id}/panels - adds a panel at the end. The screen only
 * knows how to build the configuration of the kinds it offers a form for; the
 * kind itself decides whether what it was given is valid.
 */
#[AsController]
final class DashboardPanelAddController
{
    public function __construct(
        private readonly DashboardAdministrator $dashboards,
        private readonly UrlGeneratorInterface $router,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route(path: '/admin/dashboards/{id}/panels', name: 'xplaya_admin_dashboard_panel_add', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(string $id, Request $request): Response
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('xplaya_admin_dashboard_panel_add', (string) $request->request->get('_csrf_token')))) {
            throw new InvalidCsrfTokenException('Invalid CSRF token.');
        }

        $kind = (string) $request->request->get('kind', '');
        $config = match ($kind) {
            'report' => [
                'reportId' => (string) $request->request->get('reportId', ''),
                'drillDown' => $request->request->getBoolean('drillDown'),
            ],
            default => [],
        };

        $flash = $request->getSession()->getFlashBag();
        try {
            $this->dashboards->addPanel($id, $kind, $config, DashboardPanel::DEFAULT_WIDTH, DashboardPanel::DEFAULT_HEIGHT);
            $flash->add('success', 'Panel agregado.');
        } catch (InvalidReportingConfigException $e) {
            $flash->add('error', 'El panel no se agregó: ' . implode(' ', $e->issues));
        } catch (\LogicException $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        return new RedirectResponse($this->router->generate('xplaya_admin_dashboard_edit', ['id' => $id]));
    }
}
